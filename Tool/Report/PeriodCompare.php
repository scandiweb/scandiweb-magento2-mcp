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
use Scandiweb\Mcp\Model\Report\SalesReport;

class PeriodCompare implements RoleScopedToolInterface
{
    private const METRICS = ['revenue', 'orders', 'aov', 'units', 'customers', 'discount', 'refunded'];

    public function __construct(
        private readonly SalesReport $report,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    public function toolName(): string
    {
        return 'report_period_compare';
    }

    public function toolTitle(): string
    {
        return 'Compare two periods';
    }

    public function aiGuidance(): string
    {
        return 'Two periods side by side with absolute and % change, per currency: revenue, orders, AOV, units, buying customers, '
            . 'discount and refunds (credit memos created in the period), plus new customer accounts. Default: last 7 days against the 7 days before. '
            . 'Use for week-over-week, month-over-month or year-over-year reviews.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'period_a' => SalesReport::periodSchema('The current period. Default last_7_days.'),
                'period_b' => SalesReport::periodSchema('The period to compare with. Default: the same number of days right before period_a.'),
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
        $a = $this->report->period($arguments['period_a'] ?? null, 'last_7_days', $storeIds);
        if (!empty($arguments['period_b'])) {
            $b = $this->report->period($arguments['period_b'], 'last_30_days', $storeIds);
        } else {
            $days = (int)(new \DateTimeImmutable($a['from']))->diff(new \DateTimeImmutable($a['to']))->days + 1;
            $bTo = (new \DateTimeImmutable($a['from']))->modify('-1 day');
            $b = $this->report->period(['from' => $bTo->modify('-' . ($days - 1) . ' days')->format('Y-m-d'), 'to' => $bTo->format('Y-m-d')], 'last_30_days', $storeIds);
        }
        $canRefunds = $this->authorization->isAllowed(SalesReport::REFUNDS_ACL);
        $sideA = $this->side($a, $storeIds, $canRefunds);
        $sideB = $this->side($b, $storeIds, $canRefunds);

        $byCurrency = [];
        foreach (array_unique(array_merge(array_keys($sideA), array_keys($sideB))) as $currency) {
            foreach (self::METRICS as $metric) {
                if ($metric === 'refunded' && !$canRefunds) {
                    continue;
                }
                $va = $sideA[$currency][$metric] ?? 0;
                $vb = $sideB[$currency][$metric] ?? 0;
                $byCurrency[$currency][$metric] = $this->delta($va, $vb);
            }
        }
        ksort($byCurrency);
        $out = [
            'scope' => $this->report->scopeLabel($storeIds),
            'period_a' => $a,
            'period_b' => $b,
            'by_currency' => $byCurrency ?: new \stdClass(),
            'new_customer_accounts' => $this->delta($this->report->newCustomers($a, $storeIds), $this->report->newCustomers($b, $storeIds)),
        ];
        if (!$canRefunds) {
            $out['not_shown_no_access'] = ['refunded (' . SalesReport::REFUNDS_ACL . ')'];
        }
        $out['note'] = SalesReport::NOTE . ' change = a - b; change_pct is null when b is 0. '
            . 'Refunded = credit memos created in the period, whatever the order date.';
        return ToolOutcome::ok($out);
    }

    private function side(array $period, ?array $storeIds, bool $withRefunds): array
    {
        $totals = $this->report->totals($period, $storeIds);
        if ($withRefunds) {
            foreach ($this->report->refunds($period, $storeIds) as $currency => $r) {
                $totals[$currency]['refunded'] = $r['refunded'];
            }
        }
        return $totals;
    }

    private function delta(int|float $a, int|float $b): array
    {
        return [
            'a' => $a,
            'b' => $b,
            'change' => round($a - $b, 2),
            'change_pct' => $b != 0 ? round(($a - $b) / abs($b) * 100, 1) : null,
        ];
    }
}
