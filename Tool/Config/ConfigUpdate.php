<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Config;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Acl\ChangeScope;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\Target\ConfigTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\StoreConfig\FieldResolver;
use Scandiweb\Mcp\Model\StoreConfig\ScopeResolver;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;

/**
 * Proposes configuration changes: one pending change per setting, each with before/after, conflict check and undo.
 */
class ConfigUpdate implements RoleScopedToolInterface
{
    public function __construct(
        private readonly FieldResolver $fields,
        private readonly ScopeResolver $scopes,
        private readonly ChangeService $changes,
        private readonly AuthorizationInterface $authorization,
        private readonly McpTokenUserContext $userContext,
        private readonly Config $config,
        private readonly AdminScope $adminScope
    ) {
    }

    public function toolName(): string
    {
        return 'config_update';
    }

    public function toolTitle(): string
    {
        return 'Propose configuration changes';
    }

    public function aiGuidance(): string
    {
        return 'Proposes changes to Stores → Configuration settings for one scope: {"changes": {"path": "new value", ...}}. '
            . 'Dropdown values may be given as the option value or its label. null removes the override at this scope (inherit again); "" stores an empty value. '
            . 'Each setting becomes a pending change; nothing changes until a human approves. Check config_get first: only "writable" settings are accepted.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'scope' => ['type' => 'string', 'enum' => ['default', 'websites', 'stores']],
                'scope_code' => ['type' => 'string', 'maxLength' => 64],
                'changes' => ['type' => 'object', 'description' => 'config path => new value (string), or null to inherit.'],
                'reason' => ['type' => 'string', 'maxLength' => 2000],
            ],
            'required' => ['changes'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Config::config';
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        if (!$arguments['changes'] || count($arguments['changes']) > 20) {
            return ToolOutcome::fail('Give 1 to 20 settings.');
        }
        $s = $this->scopes->resolve($arguments['scope'] ?? 'default', $arguments['scope_code'] ?? null);
        $roleScope = $this->adminScope->current();
        if (!$roleScope->hasConfigScope($s['scope'], $s['scope_id'])) {
            return ToolOutcome::fail(ChangeScope::configMessage($roleScope));
        }
        $proposed = [];
        $refused = [];
        foreach ($arguments['changes'] as $path => $value) {
            $path = trim((string)$path, '/');
            $f = $this->fields->resolve($path);
            if ($f === null) {
                $refused[$path] = 'Unknown setting.';
                continue;
            }
            if (!$f['writable']) {
                $refused[$path] = $f['why_not'];
                continue;
            }
            if ($f['resource'] && !$this->authorization->isAllowed($f['resource'])) {
                $refused[$path] = 'Your admin role does not have ' . $f['resource'] . '.';
                continue;
            }
            if (!in_array($s['scope'], $f['scopes'], true)) {
                $refused[$path] = 'This setting cannot be set at ' . $s['scope'] . ' scope (allowed: ' . implode(', ', $f['scopes']) . ').';
                continue;
            }
            if ($locked = $this->fields->lockedReason($path, $s['scope'], $s['scope_id'])) {
                $refused[$path] = $locked;
                continue;
            }
            if ($value !== null && !is_scalar($value)) {
                $refused[$path] = 'Value must be text, a number, true/false or null.';
                continue;
            }
            if (is_bool($value)) {
                $value = $value ? '1' : '0';
            }
            if ($value !== null && $f['options']) {
                $value = (string)$value;
                if (!isset($f['options'][$value])) {
                    $id = array_search(mb_strtolower($value), array_map('mb_strtolower', $f['options']), true);
                    if ($id === false) {
                        $refused[$path] = 'Not an option. Options: ' . implode(', ', array_map(fn($k, $v) => "$k=$v", array_keys($f['options']), $f['options']));
                        continue;
                    }
                    $value = (string)$id;
                }
            }
            try {
                $proposed[] = $this->changes->propose(
                    (array)$this->userContext->getIdentity(),
                    $this->toolName(),
                    'config',
                    ConfigTarget::ref($path, $s['scope'], $s['scope_id']),
                    null,
                    ['value' => $value === null ? null : (string)$value],
                    $arguments['reason'] ?? null
                );
            } catch (LocalizedException $e) {
                $refused[$path] = $e->getMessage();
            }
        }
        if (!$proposed) {
            return ToolOutcome::fail('Nothing proposed. ' . json_encode($refused, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        $how = $this->config->isChatApprovalEnabled()
            ? 'Show the user each diff. After explicit confirmation call change_apply for each change_id, or approve them in Magento admin.'
            : 'Show the user the diffs and review_url links. An admin must approve them in Magento admin.';
        return ToolOutcome::ok(['applied' => false, 'next_step' => $how, 'proposed' => $proposed, 'refused' => $refused ?: new \stdClass()]);
    }
}
