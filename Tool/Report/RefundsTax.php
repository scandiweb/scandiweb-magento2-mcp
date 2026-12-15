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
use Magento\Framework\DB\Sql\Expression;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Report\SalesReport;

class RefundsTax implements RoleScopedToolInterface
{
    public function __construct(
        private readonly SalesReport $report,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    public function toolName(): string
    {
        return 'report_refunds_tax';
    }

    public function toolTitle(): string
    {
        return 'Refunds and tax totals';
    }

    public function aiGuidance(): string
    {
        return 'Refunds (credit memos created in the period: count, amount, tax and shipping refunded) and tax on orders placed in the period '
            . '(tax charged, invoiced, refunded, and per tax rate), per currency, optionally split by day, month or store. '
            . 'The tax part needs the Reports > Tax permission and is left out without it.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'period' => SalesReport::periodSchema('Default last_30_days.'),
                'group_by' => ['type' => 'string', 'enum' => ['total', 'day', 'month', 'store'], 'description' => 'Default total.'],
            ] + SalesReport::scopeSchema(),
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return SalesReport::REFUNDS_ACL;
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $storeIds = $this->report->storeIds($arguments);
        $period = $this->report->period($arguments['period'] ?? null, 'last_30_days', $storeIds);
        $groupBy = ($arguments['group_by'] ?? 'total') === 'total' ? null : $arguments['group_by'];
        $out = [
            'scope' => $this->report->scopeLabel($storeIds),
            'period' => $period,
            'refunds' => $this->report->refunds($period, $storeIds, $groupBy) ?: ($groupBy ? [] : new \stdClass()),
        ];
        if ($this->authorization->isAllowed(SalesReport::TAX_ACL)) {
            $out['tax'] = $this->tax($period, $storeIds, $groupBy);
            $out['tax_by_rate'] = $this->taxByRate($period, $storeIds);
        } else {
            $out['not_shown_no_access'] = ['tax (' . SalesReport::TAX_ACL . ')'];
        }
        $out['note'] = SalesReport::NOTE . ' Refunds are dated by the credit memo; tax by the order date. '
            . 'Dates in day/month groups are UTC days.';
        return ToolOutcome::ok($out);
    }

    private function tax(array $period, ?array $storeIds, ?string $groupBy): array|\stdClass
    {
        $key = match ($groupBy) {
            'day' => 'DATE(so.created_at)',
            'month' => "DATE_FORMAT(so.created_at, '%Y-%m')",
            'store' => 'so.store_id',
            default => "'total'",
        };
        $select = $this->report->orders($period, $storeIds, [
            'group_key' => new Expression($key),
            'currency' => 'so.base_currency_code',
            'orders' => new Expression('COUNT(*)'),
            'tax' => new Expression('SUM(IFNULL(so.base_tax_amount, 0))'),
            'tax_invoiced' => new Expression('SUM(IFNULL(so.base_tax_invoiced, 0))'),
            'tax_refunded' => new Expression('SUM(IFNULL(so.base_tax_refunded, 0))'),
            'shipping_tax' => new Expression('SUM(IFNULL(so.base_shipping_tax_amount, 0))'),
        ])->group(['group_key', 'currency'])->order(['group_key ASC', 'currency ASC']);
        $out = [];
        foreach ($this->report->connection()->fetchAll($select) as $r) {
            $row = [
                'orders' => (int)$r['orders'],
                'tax' => round((float)$r['tax'], 2),
                'tax_invoiced' => round((float)$r['tax_invoiced'], 2),
                'tax_refunded' => round((float)$r['tax_refunded'], 2),
                'shipping_tax' => round((float)$r['shipping_tax'], 2),
            ];
            if ($groupBy === null) {
                $out[$r['currency']] = $row;
            } else {
                $out[] = [$groupBy => $groupBy === 'store' ? (int)$r['group_key'] : $r['group_key'], 'base_currency' => $r['currency']] + $row;
            }
        }
        return $out ?: ($groupBy ? [] : new \stdClass());
    }

    private function taxByRate(array $period, ?array $storeIds): array
    {
        $select = $this->report->orders($period, $storeIds, ['currency' => 'so.base_currency_code'])
            ->join(['t' => $this->report->table('sales_order_tax')], 't.order_id = so.entity_id', [
                'code' => 't.code',
                'percent' => new Expression('MAX(t.percent)'),
                'orders' => new Expression('COUNT(DISTINCT so.entity_id)'),
                'tax' => new Expression('SUM(t.base_amount)'),
            ])->group(['currency', 't.code'])->order(['currency ASC', 'tax DESC'])->limit(100);
        return array_map(fn($r) => [
            'code' => $r['code'],
            'percent' => (float)$r['percent'],
            'base_currency' => $r['currency'],
            'orders' => (int)$r['orders'],
            'tax' => round((float)$r['tax'], 2),
        ], $this->report->connection()->fetchAll($select));
    }
}
