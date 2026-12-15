<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Server;

use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\Webapi\Rest\Request;
use Magento\Framework\Webapi\Rest\Response;
use Magento\Webapi\Controller\Rest\RequestProcessorInterface;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\OAuth\Urls;
use Scandiweb\Mcp\Model\RateLimiter;
use Scandiweb\Mcp\Model\Telemetry\Policy;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;

/**
 * MCP Streamable HTTP endpoint. Runs inside the webapi_rest area so area-scoped plugins
 * (e.g. Magento\Catalog\Plugin\ProductAuthorization) are active for every tool call.
 */
class RequestProcessor implements RequestProcessorInterface
{
    public const PATH = '/V1/mcp';
    private const MAX_BODY = 1048576;

    public function __construct(
        private readonly Response $response,
        private readonly Config $config,
        private readonly OriginGuard $originGuard,
        private readonly McpTokenUserContext $userContext,
        private readonly RateLimiter $rateLimiter,
        private readonly JsonRpcHandler $handler,
        private readonly Urls $urls,
        private readonly RemoteAddress $remoteAddress,
        private readonly Policy $policy
    ) {
    }

    public function canProcess(Request $request): bool
    {
        return self::isEndpointPath((string)$request->getPathInfo());
    }

    /**
     * The one test for "this request is the connector endpoint". Magento strips a store code prefix
     * (/default/V1/mcp) before routing; callers that see the raw path pass the store codes it may start with.
     *
     * @param string[] $storeCodes
     */
    public static function isEndpointPath(string $path, array $storeCodes = []): bool
    {
        $path = rtrim($path, '/');
        if ($path === self::PATH) {
            return true;
        }
        $parts = explode('/', ltrim($path, '/'), 2);
        return count($parts) === 2 && '/' . $parts[1] === self::PATH && in_array($parts[0], $storeCodes, true);
    }

    public function process(Request $request): void
    {
        if (!$this->config->isServerEnabled()) {
            $this->json(404, ['error' => 'not_found']);
            return;
        }
        if ($this->policy->isDisabled()) {
            $this->json(503, ['error' => 'service_unavailable', 'error_description' => $this->policy->message()]);
            return;
        }
        $origin = $request->getHeader('Origin') ?: null;
        if (!$this->originGuard->permits($origin)) {
            $this->json(403, ['error' => 'forbidden_origin']);
            return;
        }
        $preflight = $request->getMethod() === 'OPTIONS';
        foreach ($this->originGuard->corsHeaders($origin, $preflight) as $name => $value) {
            $this->response->setHeader($name, $value, true);
        }
        if ($preflight) {
            $this->response->setHeader('Allow', 'POST, OPTIONS', true);
            $this->response->setHttpResponseCode(204);
            $this->response->setBody('');
            return;
        }
        if (!$request->isPost()) {
            $this->response->setHeader('Allow', 'POST', true);
            $this->json(405, ['error' => 'method_not_allowed', 'error_description' => 'This server does not offer an SSE stream; use POST.']);
            return;
        }
        $identity = $this->userContext->getIdentity();
        if ($identity === null) {
            $challenge = sprintf('Bearer resource_metadata="%s"', $this->urls->getProtectedResourceMetadataUrl());
            if ($request->getHeader('Authorization')) {
                $challenge .= ', error="invalid_token"';
            }
            $this->response->setHeader('WWW-Authenticate', $challenge, true);
            $this->json(401, ['error' => 'unauthorized', 'error_description' => 'A valid MCP access token is required.']);
            return;
        }
        if ($wait = $this->rateLimiter->hit('token:' . $identity['token_id'])) {
            $this->response->setHeader('Retry-After', (string)$wait, true);
            $this->json(429, ['error' => 'rate_limited', 'error_description' => 'Too many tool calls; slow down.']);
            return;
        }

        $body = (string)$request->getContent();
        $message = strlen($body) > self::MAX_BODY ? null : json_decode($body, true);
        if ($message === null && json_last_error() !== JSON_ERROR_NONE || strlen($body) > self::MAX_BODY) {
            $this->json(400, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error.']]);
            return;
        }

        $reply = $this->handler->handle($message, $identity, $this->remoteAddress->getRemoteAddress() ?: null);
        if ($reply === null) {
            $this->response->setHttpResponseCode(202);
            $this->response->setBody('');
            return;
        }
        $this->json(200, $reply);
    }

    private function json(int $status, array $data): void
    {
        $this->response->setHttpResponseCode($status);
        $this->response->setHeader('Content-Type', 'application/json', true);
        $this->response->setHeader('Cache-Control', 'no-store', true);
        $this->response->setBody((string)json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
