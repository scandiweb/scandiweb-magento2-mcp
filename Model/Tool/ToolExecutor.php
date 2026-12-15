<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Tool;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Api\ConnectorToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Audit\CallJournal;
use Scandiweb\Mcp\Model\Compat\ToolAvailability;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Telemetry\Policy;

/**
 * The only path to a tool. Order is fixed: exists → offered on this store (kill switch, requirements, settings) →
 * role scope → write gate → ACL → schema → invoke → journal entry.
 */
class ToolExecutor
{
    public const CONNECTOR_RESOURCE = 'Scandiweb_Mcp::use';
    public const SCOPE_HIDDEN = 'Not available to admins whose role is limited to some websites (role scopes): this tool cannot be limited to your websites.';

    public function __construct(
        private readonly ToolBox $toolBox,
        private readonly AuthorizationInterface $authorization,
        private readonly Config $config,
        private readonly SchemaValidator $schemaValidator,
        private readonly CallJournal $callJournal,
        private readonly LoggerInterface $logger,
        private readonly AdminScope $adminScope,
        private readonly Policy $policy,
        private readonly ToolAvailability $availability,
        private readonly array $scopeHiddenReasons = []
    ) {
    }

    /**
     * @return array<int, array<string, mixed>> MCP Tool definitions this identity may call
     */
    public function listTools(array $identity): array
    {
        $list = [];
        foreach ($this->toolBox->members() as $tool) {
            if ($this->denialReason($tool, $identity) !== null) {
                continue;
            }
            $list[] = [
                'name' => $tool->toolName(),
                'title' => $tool->toolTitle(),
                'description' => $tool->aiGuidance(),
                'inputSchema' => $tool->argumentsSchema(),
                'annotations' => [
                    'title' => $tool->toolTitle(),
                    'readOnlyHint' => !$tool->isWrite(),
                    'destructiveHint' => $tool->isWrite(),
                    'openWorldHint' => false,
                ],
            ];
        }
        return $list;
    }

    /**
     * @return array MCP CallToolResult
     * @throws UnknownToolException
     */
    public function call(string $name, array $arguments, array $identity, ?string $ip): array
    {
        $tool = $this->toolBox->find($name);
        if ($tool === null) {
            $this->callJournal->record($identity, 'tools/call', $name, 'invalid', 0, $arguments, 'Unknown tool', $ip);
            throw new UnknownToolException('Unknown tool: ' . $name);
        }
        $started = microtime(true);

        if ($reason = $this->denialReason($tool, $identity)) {
            $this->callJournal->record($identity, 'tools/call', $name, 'denied', 0, $arguments, $reason, $ip);
            return ToolOutcome::fail($reason)->toCallResult();
        }
        if ($errors = $this->schemaValidator->validate($arguments, $tool->argumentsSchema())) {
            $message = 'Invalid arguments: ' . implode(' ', $errors);
            $this->callJournal->record($identity, 'tools/call', $name, 'invalid', 0, $arguments, $message, $ip);
            return ToolOutcome::fail($message)->toCallResult();
        }

        try {
            $result = $tool->invoke($arguments);
            $status = $result->failed() ? 'error' : 'ok';
            $error = $result->failureText();
        } catch (LocalizedException $e) {
            $result = ToolOutcome::fail($e->getMessage());
            $status = 'error';
            $error = $e->getMessage();
        } catch (\Throwable $e) {
            $ref = bin2hex(random_bytes(4));
            $this->logger->error(sprintf('MCP tool %s failed (ref %s): %s', $name, $ref, $e), ['exception' => $e]);
            $result = ToolOutcome::fail(sprintf('Internal error (ref %s). Details are in the store log.', $ref));
            $status = 'error';
            $error = get_class($e) . ' (ref ' . $ref . ')';
        }
        $this->callJournal->record(
            $identity, 'tools/call', $name, $status, (int)round((microtime(true) - $started) * 1000), $arguments, $error, $ip
        );
        return $result->toCallResult();
    }

    private function denialReason(ConnectorToolInterface $tool, array $identity): ?string
    {
        $scope = $this->adminScope->forAdmin((int)$identity['admin_user_id']);
        if ($scope->isDenied()) {
            return AdminScope::DENIED_MESSAGE;
        }
        if ($reason = $this->availability->reason($tool)) {
            return $reason;
        }
        if ($scope->isRestricted() && !$tool instanceof RoleScopedToolInterface) {
            return $this->scopeHiddenReasons[$tool->toolName()] ?? self::SCOPE_HIDDEN;
        }
        $scopes = explode(' ', (string)$identity['scope']);
        if ($tool->isWrite()) {
            if (!in_array('mcp:write', $scopes, true)) {
                return 'This connection is read-only (no mcp:write scope).';
            }
            if (!$this->config->isWritingAllowed()) {
                return 'Write tools are switched off on this store.';
            }
            if ($this->policy->isReadOnly()) {
                return $this->policy->readOnlyReason();
            }
        }
        if (!$this->authorization->isAllowed(self::CONNECTOR_RESOURCE)) {
            return 'Your admin role is not allowed to use the AI connector.';
        }
        if (!$this->authorization->isAllowed($tool->requiredPermission())) {
            return sprintf('Your admin role does not have access to %s.', $tool->requiredPermission());
        }
        return null;
    }
}
