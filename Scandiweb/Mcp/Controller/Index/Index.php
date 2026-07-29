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
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Scandiweb\Mcp\Service\Authenticator;
use Scandiweb\Mcp\Service\McpServer;
use Scandiweb\Mcp\Service\RequestLogger;

/**
 * MCP endpoint. POST /mcp — JSON-RPC 2.0 over the MCP Streamable HTTP transport.
 */
class Index extends Action implements CsrfAwareActionInterface
{
    private const XML_ENABLED = 'scandiweb_mcp/general/enabled';

    public function __construct(
        Context $context,
        private JsonFactory $jsonFactory,
        private RawFactory $rawFactory,
        private McpServer $mcpServer,
        private Authenticator $authenticator,
        private RemoteAddress $remoteAddress,
        private \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig,
        private RequestLogger $requestLogger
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

        if (!$this->scopeConfig->isSetFlag(self::XML_ENABLED)) {
            return $result->setHttpResponseCode(503)->setData($this->rpcError(-32000, 'MCP Server is disabled.'));
        }

        if (!$this->authenticator->isIpAllowed($this->remoteAddress->getRemoteAddress())) {
            return $result->setHttpResponseCode(403)->setData($this->rpcError(-32002, 'Access denied: IP not allowed.'));
        }

        $ip   = $this->remoteAddress->getRemoteAddress();
        $auth = $this->authenticator->authenticate($this->getRequest());

        if (!$auth['success']) {
            $this->requestLogger->logAuth(false, null, $auth['error'], $ip);
            // Point OAuth-capable clients at the discovery document.
            $this->getResponse()->setHeader(
                'WWW-Authenticate',
                sprintf('Bearer resource_metadata="%s"', $this->getBaseUrl() . '.well-known/oauth-protected-resource'),
                true
            );

            return $result->setHttpResponseCode(401)->setData($this->rpcError(-32001, $auth['error']));
        }

        $this->requestLogger->logAuth(true, $this->authenticator->getAdminUserId(), null, $ip);

        $this->getResponse()->setHeader('Mcp-Session-Id', bin2hex(random_bytes(16)), true);

        $payload = json_decode((string)$this->getRequest()->getContent(), true);

        if (!is_array($payload)) {
            return $result->setHttpResponseCode(400)->setData($this->rpcError(-32700, 'Parse error: invalid JSON.'));
        }

        $this->mcpServer->setAuthenticator($this->authenticator);
        $response = $this->mcpServer->process($payload);

        // Notifications produce no response body.
        if ($response === null) {
            return $this->raw(202);
        }

        return $result->setData($response);
    }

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

    private function getBaseUrl(): string
    {
        return rtrim((string)$this->scopeConfig->getValue('web/secure/base_url')
            ?: (string)$this->scopeConfig->getValue('web/unsecure/base_url'), '/') . '/';
    }

    private function rpcError(int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => $code, 'message' => $message]];
    }
}
