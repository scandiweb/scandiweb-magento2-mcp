<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\Index;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\Result\RawFactory;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Service\Authenticator;
use Scandiweb\Mcp\Service\EndpointGuard;
use Scandiweb\Mcp\Service\McpServer;
use Scandiweb\Mcp\Service\RateLimiter;
use Scandiweb\Mcp\Service\RequestLogger;

/**
 * MCP endpoint. POST /mcp — JSON-RPC 2.0 over the MCP Streamable HTTP transport.
 */
class Index extends Action implements CsrfAwareActionInterface
{
    /** Failed authentications logged per client address per window; the rest are dropped. */
    private const FAILED_AUTH_LOG_LIMIT = 20;

    private const FAILED_AUTH_LOG_WINDOW = 600;

    public function __construct(
        Context $context,
        private JsonFactory $jsonFactory,
        private RawFactory $rawFactory,
        private McpServer $mcpServer,
        private Authenticator $authenticator,
        private EndpointGuard $guard,
        private Config $config,
        private RequestLogger $requestLogger,
        private RateLimiter $rateLimiter
    ) {
        parent::__construct($context);
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    public function execute()
    {
        // Master switch first: a disabled server answers 404 to every method.
        if (!$this->config->isEnabled()) {
            return $this->jsonFactory->create()
                ->setHttpResponseCode(EndpointGuard::STATUS_DISABLED)
                ->setData($this->rpcError(-32000, 'Not found.'));
        }

        $this->setCorsHeaders();
        $method = $this->getRequest()->getMethod();

        if ($method === 'OPTIONS') {
            return $this->raw(204);
        }
        // Streamable HTTP: GET would open an SSE stream (unused — no server push); DELETE ends a session.
        if ($method === 'GET') {
            return $this->raw(405);
        }
        if ($method === 'DELETE') {
            return $this->raw(200);
        }

        $result = $this->jsonFactory->create();

        if ($this->guard->check(false) === EndpointGuard::STATUS_IP_BLOCKED) {
            return $result->setHttpResponseCode(403)->setData($this->rpcError(-32002, 'Access denied: IP not allowed.'));
        }

        $ip   = $this->guard->getClientIp();
        $auth = $this->authenticator->authenticate($this->getRequest());

        if (!$auth['success']) {
            // Anyone can send unauthenticated requests: keep them from filling the log.
            if ($this->rateLimiter->attempt('auth_failure_log', (string)$ip, self::FAILED_AUTH_LOG_LIMIT, self::FAILED_AUTH_LOG_WINDOW)) {
                $this->requestLogger->logAuth(false, null, $auth['error'], $ip);
            }
            // Point OAuth-capable clients at the discovery document (only when OAuth is on).
            $challenge = $this->config->isOauthEnabled()
                ? sprintf('Bearer resource_metadata="%s"', $this->config->getBaseUrl() . '.well-known/oauth-protected-resource')
                : 'Bearer';
            $this->getResponse()->setHeader('WWW-Authenticate', $challenge, true);

            return $result->setHttpResponseCode(401)->setData($this->rpcError(-32001, $auth['error']));
        }

        $this->requestLogger->logAuth(
            true,
            $this->authenticator->getAdminUserId(),
            null,
            $ip,
            $this->authenticator->getClientId()
        );

        $this->getResponse()->setHeader('Mcp-Session-Id', bin2hex(random_bytes(16)), true);

        $payload = json_decode((string)$this->getRequest()->getContent(), true);

        if (!is_array($payload)) {
            return $result->setHttpResponseCode(400)->setData($this->rpcError(-32700, 'Parse error: invalid JSON.'));
        }

        $this->mcpServer->setAuthenticator($this->authenticator);
        $this->mcpServer->setClientIp($ip);
        $response = $this->mcpServer->process($payload);

        // Notifications produce no response body.
        if ($response === null) {
            return $this->raw(202);
        }

        return $result->setData($response);
    }

    /**
     * A wildcard origin is safe here only because authentication is a Bearer
     * header that a browser never attaches on its own. If this endpoint ever
     * accepts cookies or tokens in the URL, this header must go.
     */
    private function setCorsHeaders(): void
    {
        $r = $this->getResponse();
        $r->setHeader('Access-Control-Allow-Origin', '*', true);
        $r->setHeader('Access-Control-Allow-Methods', 'POST, GET, DELETE, OPTIONS', true);
        $r->setHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization, Mcp-Session-Id', true);
        $r->setHeader('Access-Control-Expose-Headers', 'Mcp-Session-Id', true);
    }

    private function raw(int $code)
    {
        return $this->rawFactory->create()->setHttpResponseCode($code);
    }

    private function rpcError(int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => $code, 'message' => $message]];
    }
}
