<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Grid;

use Magento\Framework\ObjectManagerInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\OptionalToolInterface;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Grid\AdminContext;
use Scandiweb\Mcp\Model\Grid\GridCatalog;
use Scandiweb\Mcp\Model\Grid\GridPolicy;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;

class GridList implements OptionalToolInterface, RoleScopedToolInterface
{
    public function __construct(
        private readonly AdminContext $adminContext,
        private readonly GridPolicy $policy,
        private readonly Config $config,
        private readonly McpTokenUserContext $userContext,
        private readonly AdminScope $adminScope
    ) {
    }

    public function toolName(): string
    {
        return 'admin_grid_list';
    }

    public function toolTitle(): string
    {
        return 'Find Magento admin grids';
    }

    public function aiGuidance(): string
    {
        return 'Lists the admin grids (lists with columns and filters) of this store, including those of installed extensions that have no API. '
            . 'Use it when no dedicated tool and no REST route (api_routes_search) gives the data; then read one with admin_grid_read. '
            . 'Old-style Magento grids are not covered.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Part of the grid name, module or admin menu path, e.g. "amasty", "shipping rules", "seo"'],
                'only_usable' => ['type' => 'boolean', 'description' => 'Default true: hide grids you cannot read.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Scandiweb_Mcp::use';
    }

    public function isOffered(): bool
    {
        return $this->config->isApiBridgeEnabled();
    }

    public function notOfferedReason(): string
    {
        return 'The REST bridge is switched off on this store; it also covers the admin grids.';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $words = preg_split('/[\s_>]+/', mb_strtolower(trim((string)($arguments['query'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $grids = $this->adminContext->run(
            (int)$this->userContext->getIdentity()['admin_user_id'],
            [],
            static fn(ObjectManagerInterface $admin): array => $admin->create(GridCatalog::class)->all()
        );
        $found = [];
        foreach ($grids as $grid) {
            $titles = array_values(array_unique(array_filter(array_column($grid['pages'], 'title'))));
            $subject = mb_strtolower($grid['name'] . ' ' . $grid['provider_module'] . ' ' . implode(' ', $titles));
            if (array_filter($words, static fn(string $word): bool => !str_contains($subject, $word))) {
                continue;
            }
            $reason = $this->policy->denialReason($grid);
            if ($reason !== null && ($arguments['only_usable'] ?? true)) {
                continue;
            }
            $found[] = ['grid' => $grid['name'], 'module' => $grid['provider_module'], 'admin_menu' => $titles, 'usable' => $reason === null]
                + ($reason === null ? [] : ['why_not' => $reason]);
        }
        $shown = array_slice($found, 0, (int)($arguments['limit'] ?? 50));
        return ToolOutcome::ok(['total' => count($found), 'shown' => count($shown), 'grids' => $shown]
            + ($this->adminScope->current()->isRestricted() ? ['websites' => 'Your admin role is limited to some websites: a grid whose rows do not say where they belong is refused when you read it.'] : []));
    }
}
