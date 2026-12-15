<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Report;

use Magento\Framework\AuthorizationInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Report\SalesReport;
use Scandiweb\Mcp\Tool\Health\Overview as HealthOverview;
use Scandiweb\Mcp\Tool\Inventory\LowStock;
use Scandiweb\Mcp\Tool\Sales\OrdersAttention;

class StoreOverview implements RoleScopedToolInterface
{
    private const DEFAULT_PERIODS = ['today', 'yesterday', 'last_7_days'];

    public function __construct(
        private readonly SalesReport $report,
        private readonly AuthorizationInterface $authorization,
        private readonly OrdersAttention $ordersAttention,
        private readonly LowStock $lowStock,
        private readonly HealthOverview $healthOverview,
        private readonly AdminScope $adminScope
    ) {
    }

    public function toolName(): string
    {
        return 'report_store_overview';
    }

    public function toolTitle(): string
    {
        return 'Store overview (daily summary)';
    }

    public function aiGuidance(): string
    {
        return 'One-call business summary: for each period (default today, yesterday, last 7 days) orders, revenue, AOV, units, '
            . 'buying customers and new customer accounts per currency, plus top products; then counts of orders needing attention, '
            . 'low/out-of-stock products and store health problems. Sections the admin role cannot see are left out and listed. '
            . 'Drill down with sales_orders_attention, inventory_low_stock_report, health_overview and report_bestsellers.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'periods' => [
                    'type' => 'array', 'maxItems' => 4,
                    'items' => ['type' => 'string', 'enum' => SalesReport::PRESETS],
                    'description' => 'Preset periods. Default: today, yesterday, last_7_days.',
                ],
                'custom_period' => SalesReport::periodSchema('An extra period added after the presets.'),
                'top_products' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 20, 'description' => 'Top products per period by units. Default 5; 0 to skip.'],
            ] + SalesReport::scopeSchema(),
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return SalesReport::ORDERS_ACL;
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $storeIds = $this->report->storeIds($arguments);
        $specs = array_map(fn($p) => ['preset' => $p], array_values(array_unique($arguments['periods'] ?? self::DEFAULT_PERIODS)));
        if (!empty($arguments['custom_period'])) {
            $specs[] = $arguments['custom_period'];
        }
        $top = (int)($arguments['top_products'] ?? 5);
        $canBestsellers = $top > 0 && $this->authorization->isAllowed(SalesReport::BESTSELLERS_ACL);
        $periods = [];
        foreach ($specs as $spec) {
            $period = $this->report->period($spec, 'last_30_days', $storeIds);
            $row = [
                'period' => $period,
                'sales_by_currency' => $this->report->totals($period, $storeIds) ?: new \stdClass(),
                'new_customer_accounts' => $this->report->newCustomers($period, $storeIds),
            ];
            if ($canBestsellers) {
                $row['top_products_by_units'] = $this->report->bestsellers($period, $storeIds, ['limit' => $top, 'sort_by' => 'qty'])['by_qty'];
            }
            $periods[] = $row;
        }

        $scopeLabel = $this->report->scopeLabel($storeIds);
        $websites = is_array($scopeLabel) ? array_values(array_unique(array_column($scopeLabel, 'website_id'))) : [];
        $stockWebsite = (isset($arguments['website_id']) || isset($arguments['store_id'])) && count($websites) === 1 ? $websites[0] : null;
        $out = ['scope' => $scopeLabel, 'periods' => $periods];
        $denied = [];
        if ($top > 0 && !$canBestsellers) {
            $denied[] = 'top_products (' . SalesReport::BESTSELLERS_ACL . ')';
        }
        $attentionArgs = ['limit' => 1] + ($storeIds !== null ? ['store_ids' => $storeIds] : []);
        if ($this->authorization->isAllowed($this->ordersAttention->requiredPermission())) {
            $groups = $this->ordersAttention->invoke($attentionArgs)->toCallResult()['structuredContent']['groups'] ?? [];
            $out['orders_needing_attention'] = array_map(fn($g) => $g['total_count'], $groups);
        } else {
            $denied[] = 'orders_needing_attention (' . $this->ordersAttention->requiredPermission() . ')';
        }
        if (!$this->lowStock->isOffered()) {
            $out['stock'] = $this->lowStock->notOfferedReason();
        } elseif ($this->authorization->isAllowed($this->lowStock->requiredPermission())) {
            $groups = $this->lowStock->invoke(['limit' => 1] + ($stockWebsite !== null ? ['website_id' => $stockWebsite] : []))->toCallResult()['structuredContent']['groups'] ?? [];
            $out['stock'] = array_map(fn($g) => $g['total_count'], $groups);
        } else {
            $denied[] = 'stock (' . $this->lowStock->requiredPermission() . ')';
        }
        if ($this->adminScope->current()->isRestricted()) {
            $denied[] = 'health (store-wide; not shown to admins limited to some websites)';
        } elseif ($this->authorization->isAllowed($this->healthOverview->requiredPermission())) {
            $problems = $this->healthOverview->invoke([])->toCallResult()['structuredContent']['problems'] ?? [];
            $out['health'] = ['problem_count' => count($problems), 'problems' => $problems];
        } else {
            $denied[] = 'health (' . $this->healthOverview->requiredPermission() . ')';
        }
        if ($denied) {
            $out['not_shown_no_access'] = $denied;
        }
        $out['note'] = SalesReport::NOTE . ' Orders needing attention follow the store filter. ' . match (true) {
            $stockWebsite !== null => sprintf('Stock counts: enabled products of website %d, the sources it sells from and its orders (stock is kept per website, not per store view).', $stockWebsite),
            $this->adminScope->current()->isRestricted() => 'Stock counts: enabled products of your websites.',
            default => 'Stock counts: all enabled products.',
        } . (isset($out['health']) && $storeIds !== null ? ' Health is store-wide.' : '');
        return ToolOutcome::ok($out);
    }
}
