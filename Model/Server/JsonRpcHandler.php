<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Server;

use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Compat\CompatReport;
use Scandiweb\Mcp\Model\Compat\ModuleVersion;
use Scandiweb\Mcp\Model\Prompt\PromptLibrary;
use Scandiweb\Mcp\Model\Tool\ToolExecutor;
use Scandiweb\Mcp\Model\Tool\UnknownToolException;

class JsonRpcHandler
{
    public const SUPPORTED_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    public function __construct(
        private readonly ToolExecutor $executor,
        private readonly LoggerInterface $logger,
        private readonly PromptLibrary $prompts,
        private readonly ModuleVersion $moduleVersion,
        private readonly CompatReport $compat
    ) {
    }

    /**
     * @return array|null JSON-RPC response; null for notifications
     */
    public function handle(mixed $message, array $identity, ?string $ip): ?array
    {
        if (!is_array($message) || array_is_list($message) || ($message['jsonrpc'] ?? null) !== '2.0'
            || !is_string($message['method'] ?? null)
        ) {
            return $this->error(null, -32600, 'Invalid Request: send one JSON-RPC 2.0 message per POST.');
        }
        $isNotification = !array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        if (!$isNotification && !is_string($id) && !is_int($id)) {
            return $this->error(null, -32600, 'Invalid Request: id must be a string or integer.');
        }
        $params = $message['params'] ?? [];
        if (!is_array($params)) {
            return $this->error($id, -32602, 'Invalid params.');
        }

        try {
            $result = match ($message['method']) {
                'initialize' => $this->initialize($params),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => $this->executor->listTools($identity)],
                'tools/call' => $this->callTool($params, $identity, $ip),
                'prompts/list' => ['prompts' => $this->prompts->listPrompts($this->toolNames($identity))],
                'prompts/get' => $this->getPrompt($params, $identity),
                default => str_starts_with($message['method'], 'notifications/') ? null : false,
            };
        } catch (UnknownToolException $e) {
            return $this->error($id, -32602, $e->getMessage());
        } catch (\InvalidArgumentException $e) {
            return $this->error($id, -32602, $e->getMessage());
        } catch (\Throwable $e) {
            $ref = bin2hex(random_bytes(4));
            $this->logger->error(sprintf('MCP %s failed (ref %s): %s', $message['method'], $ref, $e), ['exception' => $e]);
            return $isNotification ? null : $this->error($id, -32603, sprintf('Internal error (ref %s).', $ref));
        }

        if ($isNotification) {
            return null;
        }
        if ($result === false) {
            return $this->error($id, -32601, 'Method not found: ' . $message['method']);
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result ?? new \stdClass()];
    }

    private function initialize(array $params): array
    {
        $requested = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : '';
        return [
            'protocolVersion' => in_array($requested, self::SUPPORTED_VERSIONS, true) ? $requested : self::SUPPORTED_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false], 'prompts' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'scandiweb-magento-mcp', 'title' => 'Scandiweb AI Connector for Magento', 'version' => $this->moduleVersion->installed()],
            'instructions' => 'Tools act on a live Magento store as the admin who connected. '
                . 'You can only see and do what that admin role allows. Every call is logged. '
                . 'Prefer search tools with filters over fetching large lists. '
                . 'If a call ends with a network or gateway error (502, 504, timeout), check change_list before proposing or approving again: '
                . 'the proposal or approval may already have gone through, and change_list is the source of truth.'
                . implode('', array_map(fn($n) => ' Note: ' . $n, $this->compat->notices())),
        ];
    }

    private function callTool(array $params, array $identity, ?string $ip): array
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];
        if (!is_string($name) || $name === '') {
            throw new \InvalidArgumentException('params.name is required.');
        }
        if (!is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            throw new \InvalidArgumentException('params.arguments must be an object.');
        }
        return $this->executor->call($name, $arguments, $identity, $ip);
    }

    private function getPrompt(array $params, array $identity): array
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];
        if (!is_string($name) || $name === '') {
            throw new \InvalidArgumentException('params.name is required.');
        }
        if (!is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            throw new \InvalidArgumentException('params.arguments must be an object.');
        }
        return $this->prompts->getPrompt($name, $arguments, $this->toolNames($identity));
    }

    /**
     * @return string[] tools this identity may call; a prompt is hidden when one it needs is missing
     */
    private function toolNames(array $identity): array
    {
        return array_column($this->executor->listTools($identity), 'name');
    }

    private function error(string|int|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
