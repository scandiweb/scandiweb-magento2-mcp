<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Service;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Scandiweb\Mcp\Model\ToolPool;

/**
 * MCP JSON-RPC 2.0 dispatcher: initialize / tools/list / tools/call (+ ping).
 * Transport-agnostic — the controller handles HTTP; this handles the protocol.
 */
class McpServer
{
    private const PROTOCOL_VERSION = '2025-06-18';
    private const XML_SERVER_NAME   = 'scandiweb_mcp/general/server_name';

    private ?Authenticator $auth = null;

    public function __construct(
        private ToolPool $toolPool,
        private ScopeConfigInterface $scopeConfig,
        private RequestLogger $requestLogger
    ) {
    }

    public function setAuthenticator(Authenticator $auth): void
    {
        $this->auth = $auth;
    }

    /**
     * Process one JSON-RPC message. Returns the response array, or null for
     * notifications (no `id`), which must not produce a response body.
     *
     * @param array<string,mixed> $rpc
     * @return array<string,mixed>|null
     */
    public function process(array $rpc): ?array
    {
        $id     = $rpc['id'] ?? null;
        $method = $rpc['method'] ?? '';
        $params = $rpc['params'] ?? [];

        // Notifications (e.g. notifications/initialized) carry no id → no response.
        if ($id === null && str_starts_with((string)$method, 'notifications/')) {
            return null;
        }

        try {
            $result = match ($method) {
                'initialize'  => $this->initialize(),
                'ping'        => (object)[],
                'tools/list'  => $this->toolsList(),
                'tools/call'  => $this->toolsCall($params),
                default       => throw new \InvalidArgumentException("Method not found: {$method}", -32601),
            };
        } catch (\InvalidArgumentException $e) {
            return $this->rpcError($id, (int)($e->getCode() ?: -32602), $e->getMessage());
        } catch (\Throwable $e) {
            return $this->rpcError($id, -32603, 'Internal error: ' . $e->getMessage());
        }

        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private function initialize(): array
    {
        return [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities'    => ['tools' => ['listChanged' => false]],
            'serverInfo'      => [
                'name'    => (string)($this->scopeConfig->getValue(self::XML_SERVER_NAME) ?: 'Magento MCP Server'),
                'version' => '1.0.0',
            ],
        ];
    }

    private function toolsList(): array
    {
        $tools = [];
        foreach ($this->toolPool->getToolsListForMcp() as $tool) {
            if ($this->auth === null || $this->auth->canUseTool($tool['name'])) {
                $tools[] = $tool;
            }
        }

        return ['tools' => $tools];
    }

    private function toolsCall(array $params): array
    {
        $name      = $params['name'] ?? '';
        $arguments = $params['arguments'] ?? [];

        $tool = $this->toolPool->getTool($name);
        if ($tool === null) {
            throw new \InvalidArgumentException("Tool not found: {$name}");
        }
        if ($this->auth !== null && !$this->auth->canUseTool($name)) {
            throw new \InvalidArgumentException("Access denied for tool: {$name}");
        }
        if ($this->auth !== null && method_exists($tool, 'setAuthContext')) {
            $tool->setAuthContext($this->auth);
        }

        $args         = is_array($arguments) ? $arguments : [];
        $result       = $tool->execute($args);
        $errorMessage = $this->extractError($result);

        $this->requestLogger->logToolCall($name, $errorMessage !== null, $errorMessage, $args);

        return [
            'content'      => [['type' => 'text', 'text' => json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
            'isError'      => $errorMessage !== null,
            'errorMessage' => $errorMessage,
        ];
    }

    private function extractError(array $result): ?string
    {
        if (isset($result['error'])) {
            if (is_array($result['error'])) {
                return (string)($result['error']['message'] ?? 'Error');
            }

            return (string)$result['error'];
        }

        return null;
    }

    private function rpcError($id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
