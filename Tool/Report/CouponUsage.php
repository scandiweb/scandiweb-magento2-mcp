<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Report;

use Magento\Framework\DB\Sql\Expression;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Promo\Promo;
use Scandiweb\Mcp\Model\Report\SalesReport;

class CouponUsage implements RoleScopedToolInterface
{
    private const MAX_ROWS = 200;

    public function __construct(
        private readonly SalesReport $report,
        private readonly Promo $promo
    ) {
    }

    public function toolName(): string
    {
        return 'report_coupon_usage';
    }

    public function toolTitle(): string
    {
        return 'Coupon and promotion usage';
    }

    public function aiGuidance(): string
    {
        return 'Promotion performance for a period, per currency: per coupon code (orders, discount given, revenue) and per cart price rule '
            . '(all orders the rule applied to, with or without a coupon). Use promo_cart_rule_get for a rule\'s settings.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'period' => SalesReport::periodSchema('Default last_30_days.'),
                'by' => ['type' => 'string', 'enum' => ['both', 'coupon', 'rule'], 'description' => 'Default both.'],
                'code' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Only this coupon code.'],
                'rule_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only this cart price rule.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_ROWS, 'description' => 'Rows per list. Default 50.'],
            ] + SalesReport::scopeSchema(),
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return SalesReport::COUPONS_ACL;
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
        $limit = (int)($arguments['limit'] ?? 50);
        $c = $this->report->connection();
        $money = [
            'currency' => 'so.base_currency_code',
            'orders' => new Expression('COUNT(*)'),
            'discount' => new Expression('SUM(ABS(so.base_discount_amount))'),
            'revenue' => new Expression('SUM(so.base_grand_total)'),
        ];
        $out = ['scope' => $this->report->scopeLabel($storeIds), 'period' => $period];
        $ruleIds = [];

        if ($by !== 'rule') {
            $select = $this->report->orders($period, $storeIds, ['code' => 'so.coupon_code', 'rule_name' => new Expression('MAX(so.coupon_rule_name)')] + $money)
                ->where("so.coupon_code IS NOT NULL AND so.coupon_code <> ''")
                ->group(['so.coupon_code', 'currency'])->order(['orders DESC', 'code ASC'])->limit($limit + 1);
            if (isset($arguments['code'])) {
                $select->where('so.coupon_code = ?', $arguments['code']);
            }
            if (isset($arguments['rule_id'])) {
                $select->where('so.coupon_code IN ?', $this->promo->hasCartRules()
                    ? $c->select()->from($this->report->table('salesrule_coupon'), ['code'])->where('rule_id = ?', (int)$arguments['rule_id'])
                    : new Expression('(NULL)'));
            }
            $rows = $c->fetchAll($select);
            $owners = [];
            if ($rows && $this->promo->hasCartRules()) {
                $owners = $c->fetchPairs($c->select()->from($this->report->table('salesrule_coupon'), ['code', 'rule_id'])
                    ->where('code IN (?)', array_column($rows, 'code')));
            }
            $coupons = [];
            foreach (array_slice($rows, 0, $limit) as $r) {
                $ruleId = isset($owners[$r['code']]) ? (int)$owners[$r['code']] : null;
                $ruleIds[] = $ruleId;
                $coupons[] = ['code' => $r['code'], 'rule_id' => $ruleId, 'rule_name' => $r['rule_name']] + $this->money($r);
            }
            $out['coupons'] = $coupons;
            $out['coupons_truncated'] = count($rows) > $limit;
        }

        if ($by !== 'coupon') {
            $select = $this->report->orders($period, $storeIds, ['rules' => 'so.applied_rule_ids'] + $money)
                ->where("so.applied_rule_ids IS NOT NULL AND so.applied_rule_ids <> ''")
                ->group(['so.applied_rule_ids', 'currency']);
            $agg = [];
            foreach ($c->fetchAll($select) as $r) {
                $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$r['rules'])))));
                foreach ($ids as $id) {
                    if (isset($arguments['rule_id']) && $id !== (int)$arguments['rule_id']) {
                        continue;
                    }
                    $row = &$agg[$id . '|' . $r['currency']];
                    $row ??= ['rule_id' => $id, 'currency' => $r['currency'], 'orders' => 0, 'discount' => 0.0, 'revenue' => 0.0, 'shared' => 0];
                    $row['orders'] += (int)$r['orders'];
                    $row['discount'] += (float)$r['discount'];
                    $row['revenue'] += (float)$r['revenue'];
                    $row['shared'] += count($ids) > 1 ? (int)$r['orders'] : 0;
                    unset($row);
                }
            }
            usort($agg, fn($x, $y) => [$y['orders'], $x['rule_id']] <=> [$x['orders'], $y['rule_id']]);
            $agg = array_slice($agg, 0, $limit);
            $ruleIds = array_merge($ruleIds, array_column($agg, 'rule_id'));
            $names = $this->ruleNames($ruleIds);
            $out['rules'] = array_map(fn($r) => [
                'rule_id' => $r['rule_id'],
                'rule_name' => $names[$r['rule_id']] ?? null,
            ] + $this->money($r) + ['orders_with_other_rules_too' => $r['shared']], $agg);
        }
        $out['note'] = SalesReport::NOTE . ' discount = the whole order discount. When several rules applied to one order, '
            . 'that order\'s discount and revenue count fully under each rule (see orders_with_other_rules_too), so rule rows do not add up.';
        return ToolOutcome::ok($out);
    }

    private function money(array $r): array
    {
        $orders = (int)$r['orders'];
        return [
            'base_currency' => $r['currency'],
            'orders' => $orders,
            'discount' => round((float)$r['discount'], 2),
            'revenue' => round((float)$r['revenue'], 2),
            'aov' => $orders ? round((float)$r['revenue'] / $orders, 2) : 0.0,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function ruleNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if (!$ids || !$this->promo->hasCartRules()) {
            return [];
        }
        $names = [];
        foreach ($this->promo->cartRuleCollection()->addFieldToFilter('rule_id', ['in' => $ids]) as $rule) {
            $names[(int)$rule->getRuleId()] = (string)$rule->getName();
        }
        return $names;
    }
}
