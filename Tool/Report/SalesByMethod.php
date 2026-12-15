<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Report;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DB\Sql\Expression;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Report\SalesReport;

class SalesByMethod implements RoleScopedToolInterface
{
    public function __construct(
        private readonly SalesReport $report,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function toolName(): string
    {
        return 'report_sales_by_method';
    }

    public function toolTitle(): string
    {
        return 'Sales by payment and shipping method';
    }

    public function aiGuidance(): string
    {
        return 'Orders, revenue and share of orders per payment method and per shipping method for a period, per currency. '
            . 'Use to see which payment or delivery options customers use, or to spot a method that stopped getting orders.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'period' => SalesReport::periodSchema('Default last_30_days.'),
                'by' => ['type' => 'string', 'enum' => ['both', 'payment', 'shipping'], 'description' => 'Default both.'],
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
        $period = $this->report->period($arguments['period'] ?? null, 'last_30_days', $storeIds);
        $by = $arguments['by'] ?? 'both';
        $out = ['scope' => $this->report->scopeLabel($storeIds), 'period' => $period];
        if ($by !== 'shipping') {
            $select = $this->report->orders($period, $storeIds)
                ->joinLeft(['sop' => $this->report->table('sales_order_payment')], 'sop.parent_id = so.entity_id', [])
                ->columns(['method' => new Expression("IFNULL(sop.method, '(none)')")]);
            $out['payment'] = $this->rows($select, fn($code) => $this->title('payment/' . $code . '/title'));
        }
        if ($by !== 'payment') {
            $select = $this->report->orders($period, $storeIds)
                ->columns(['method' => new Expression("IFNULL(so.shipping_method, '(none: virtual or not set)')"), 'title' => new Expression('MAX(so.shipping_description)')]);
            $out['shipping'] = $this->rows($select, null);
        }
        $out['note'] = SalesReport::NOTE . ' share_pct is the share of orders within the same currency.';
        return ToolOutcome::ok($out);
    }

    private function rows(\Magento\Framework\DB\Select $select, ?callable $title): array
    {
        $select->columns([
            'currency' => 'so.base_currency_code',
            'orders' => new Expression('COUNT(*)'),
            'revenue' => new Expression('SUM(so.base_grand_total)'),
        ])->group(['currency', 'method'])->order(['currency ASC', 'orders DESC']);
        $rows = $this->report->connection()->fetchAll($select);
        $perCurrency = [];
        foreach ($rows as $r) {
            $perCurrency[$r['currency']] = ($perCurrency[$r['currency']] ?? 0) + (int)$r['orders'];
        }
        $out = [];
        foreach ($rows as $r) {
            $orders = (int)$r['orders'];
            $out[] = [
                'method' => $r['method'],
                'title' => $title ? $title($r['method']) : ($r['title'] ?? null),
                'base_currency' => $r['currency'],
                'orders' => $orders,
                'revenue' => round((float)$r['revenue'], 2),
                'aov' => $orders ? round((float)$r['revenue'] / $orders, 2) : 0.0,
                'share_pct' => round($orders / max(1, $perCurrency[$r['currency']]) * 100, 1),
            ];
        }
        return $out;
    }

    private function title(string $path): ?string
    {
        $value = $this->scopeConfig->getValue($path);
        return is_string($value) && $value !== '' ? $value : null;
    }
}
