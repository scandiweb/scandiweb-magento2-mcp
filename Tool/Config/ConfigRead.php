<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Config;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Acl\ChangeScope;
use Scandiweb\Mcp\Model\StoreConfig\FieldResolver;
use Scandiweb\Mcp\Model\StoreConfig\ScopeResolver;

class ConfigRead implements RoleScopedToolInterface
{
    private const MAX_FIELDS = 150;

    public function __construct(
        private readonly FieldResolver $fields,
        private readonly ScopeResolver $scopes,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly AuthorizationInterface $authorization,
        private readonly AdminScope $adminScope
    ) {
    }

    public function toolName(): string
    {
        return 'config_get';
    }

    public function toolTitle(): string
    {
        return 'Read store configuration';
    }

    public function aiGuidance(): string
    {
        return 'Reads Stores → Configuration values: one setting by its path (section/group/field, e.g. "catalog/frontend/grid_per_page") '
            . 'or every setting of a section or group (e.g. "sales_email/order"). Shows the effective value for the scope, label, '
            . 'whether it can be changed through config_update, and options for dropdowns. Secret settings are never shown.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'path' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 200, 'description' => 'A full path, or a section / section/group prefix.'],
                'scope' => ['type' => 'string', 'enum' => ['default', 'websites', 'stores']],
                'scope_code' => ['type' => 'string', 'maxLength' => 64, 'description' => 'Website or store view code (see store_info).'],
            ],
            'required' => ['path'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Config::config';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $s = $this->scopes->resolve($arguments['scope'] ?? 'default', $arguments['scope_code'] ?? null);
        $roleScope = $this->adminScope->current();
        if (!$roleScope->hasConfigScope($s['scope'], $s['scope_id'])) {
            return ToolOutcome::fail(ChangeScope::configMessage($roleScope));
        }
        $path = trim($arguments['path'], '/');
        $paths = substr_count($path, '/') === 2 ? [$path] : $this->fields->pathsUnder($path);
        if (!$paths) {
            return ToolOutcome::fail(sprintf('No settings under "%s".', $path));
        }
        $items = [];
        $hidden = 0;
        foreach (array_slice($paths, 0, self::MAX_FIELDS) as $p) {
            $f = $this->fields->resolve($p);
            if ($f === null) {
                continue;
            }
            if ($f['resource'] && !$this->authorization->isAllowed($f['resource'])) {
                $hidden++;
                continue;
            }
            $locked = $this->fields->lockedReason($p, $s['scope'], $s['scope_id']);
            $value = $f['sensitive'] ? null : $this->scopeConfig->getValue($p, $s['scope'] === 'default' ? 'default' : $s['scope'], $s['scope_code']);
            $items[] = array_filter([
                'path' => $p,
                'label' => $f['label'],
                'value' => $f['sensitive'] ? '[secret: not shown]' : $value,
                'value_label' => isset($f['options'][(string)$value]) ? $f['options'][(string)$value] : null,
                'writable' => $f['writable'] && $locked === null,
                'why_not' => $f['why_not'] ?? $locked,
                'locked' => $locked !== null ? true : null,
                'options' => $f['writable'] && $f['options'] ? array_slice($f['options'], 0, 40, true) : null,
                'scopes' => $f['scopes'],
            ], fn($v, $k) => $v !== null || $k === 'value', ARRAY_FILTER_USE_BOTH);
        }
        return ToolOutcome::ok([
            'scope' => $s['scope'] . ($s['scope_code'] ? ':' . $s['scope_code'] : ''),
            'count' => count($items),
            'truncated' => count($paths) > self::MAX_FIELDS,
            'hidden_by_role' => $hidden,
            'settings' => $items,
        ]);
    }
}
