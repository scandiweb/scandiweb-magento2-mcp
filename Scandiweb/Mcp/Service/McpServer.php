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

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Scandiweb\Mcp\Exception\ProtocolException;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\ToolPool;

/**
 * MCP JSON-RPC 2.0 dispatcher: initialize / tools/list / tools/call (+ ping).
 * Transport-agnostic — the controller handles HTTP; this handles the protocol.
 */
class McpServer
{
    private const PROTOCOL_VERSION = '2025-06-18';

    private ?Authenticator $auth = null;

    private ?string $clientIp = null;

    public function __construct(
        private ToolPool $toolPool,
        private Config $config,
        private RequestLogger $requestLogger,
        private State $appState
    ) {
    }

    public function setAuthenticator(Authenticator $auth): void
    {
        $this->auth = $auth;
    }

    public function setClientIp(?string $ip): void
    {
        $this->clientIp = $ip;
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
        $method = is_string($rpc['method'] ?? null) ? $rpc['method'] : '';
        $params = is_array($rpc['params'] ?? null) ? $rpc['params'] : [];

        // Notifications (e.g. notifications/initialized) carry no id → no response.
        if ($id === null && str_starts_with($method, 'notifications/')) {
            return null;
        }

        try {
            $result = match ($method) {
                'initialize'  => $this->initialize(),
                'ping'        => (object)[],
                'tools/list'  => $this->toolsList(),
                'tools/call'  => $this->toolsCall($params),
                default       => throw new ProtocolException('Method not found.', -32601),
            };
        } catch (ProtocolException $e) {
            // Raised only by this class, with messages written for the client.
            return $this->rpcError($id, (int)($e->getCode() ?: -32602), $e->getMessage());
        } catch (\Throwable $e) {
            // Anything else may carry SQL or file paths: keep the detail in the log.
            $reference = $this->requestLogger->logException('MCP ' . ($method !== '' ? $method : 'request'), $e);

            return $this->rpcError($id, -32603, sprintf('Internal error (ref %s). Details are in the server log.', $reference));
        }

        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private function initialize(): array
    {
        return [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities'    => ['tools' => ['listChanged' => false]],
            'serverInfo'      => [
                'name'    => $this->config->getServerName(),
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
        $name      = is_string($params['name'] ?? null) ? $params['name'] : '';
        $arguments = $params['arguments'] ?? [];

        $tool = $this->toolPool->getTool($name);
        if ($tool === null) {
            throw new ProtocolException('Tool not found.');
        }
        if ($this->auth !== null && !$this->auth->canUseTool($name)) {
            throw new ProtocolException("Access denied for tool: {$name}");
        }
        if ($this->auth !== null && method_exists($tool, 'setAuthContext')) {
            $tool->setAuthContext($this->auth);
        }

        $args     = is_array($arguments) ? $arguments : [];
        $identity = [
            'admin_id'  => $this->auth?->getAdminUserId(),
            'client_id' => $this->auth?->getClientId(),
            'auth'      => $this->auth?->getAuthMethod(),
            'ip'        => $this->clientIp,
        ];

        try {
            // Tools act for an admin user, so they run with the adminhtml area code
            // and code that asks "is this an admin save?" answers yes. See the README
            // ("How tool calls execute") for what this does and does not cover.
            $result = $this->appState->emulateAreaCode(Area::AREA_ADMINHTML, static fn() => $tool->execute($args));
        } catch (\Throwable $e) {
            $this->requestLogger->logToolCall($name, true, 'Unhandled exception: ' . get_class($e), $args, [], $identity);
            throw $e;
        }

        $errorMessage = $this->extractError($result);
        $this->requestLogger->logToolCall($name, $errorMessage !== null, $errorMessage, $args, $result, $identity);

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
