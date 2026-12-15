<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Promo;

/**
 * The shape the tools return for a cart or catalog price rule.
 */
class RulePresenter
{
    public function __construct(private readonly Promo $promo)
    {
    }

    /**
     * @param array $r RuleRepository data as an array (Promo::cartRuleArray)
     */
    public function cartRule(array $r, ?string $primaryCode, bool $full = false): array
    {
        $couponType = match ((string)($r['coupon_type'] ?? '')) {
            'NO_COUPON', '1' => 'none',
            'SPECIFIC_COUPON', '2' => 'specific',
            'AUTO', '3' => 'auto',
            default => (string)($r['coupon_type'] ?? ''),
        };
        $action = (string)($r['simple_action'] ?? '');
        $out = [
            'rule_id' => (int)$r['rule_id'],
            'name' => $r['name'] ?? null,
            'is_active' => (bool)($r['is_active'] ?? false),
            'coupon_type' => $couponType,
            'coupon_code' => $couponType === 'specific' && empty($r['use_auto_generation']) ? $primaryCode : null,
            'generated_codes' => $couponType === 'auto' || !empty($r['use_auto_generation']),
            'discount' => $this->discountText($action, (float)($r['discount_amount'] ?? 0), (float)($r['discount_qty'] ?? 0), (int)($r['discount_step'] ?? 0)),
            'simple_action' => $action,
            'discount_amount' => (float)($r['discount_amount'] ?? 0),
            'dates' => $this->promo->cartStaging() ? 'Content Staging' : ['from' => $r['from_date'] ?? null, 'to' => $r['to_date'] ?? null],
            'websites' => $this->promo->websiteNames((array)($r['website_ids'] ?? [])),
            'customer_groups' => $this->promo->groupNames((array)($r['customer_group_ids'] ?? [])),
            'priority' => (int)($r['sort_order'] ?? 0),
            'stop_rules_processing' => (bool)($r['stop_rules_processing'] ?? false),
            'times_used' => (int)($r['times_used'] ?? 0),
            'uses_per_customer' => (int)($r['uses_per_customer'] ?? 0),
            'uses_per_coupon' => (int)($r['uses_per_coupon'] ?? 0),
            'conditions' => ConditionText::render($r['condition'] ?? null),
            'applies_to_items' => ConditionText::render($r['action_condition'] ?? null, 'all items'),
        ];
        if ($full) {
            $out += [
                'description' => $r['description'] ?? null,
                'discount_qty' => isset($r['discount_qty']) ? (float)$r['discount_qty'] : null,
                'discount_step' => (int)($r['discount_step'] ?? 0),
                'apply_to_shipping' => (bool)($r['apply_to_shipping'] ?? false),
                'free_shipping' => $r['simple_free_shipping'] ?? null,
                'website_ids' => array_map('intval', (array)($r['website_ids'] ?? [])),
                'customer_group_ids' => array_map('intval', (array)($r['customer_group_ids'] ?? [])),
                'labels' => array_map(fn($l) => ['store_id' => (int)($l['store_id'] ?? 0), 'label' => $l['store_label'] ?? null], (array)($r['store_labels'] ?? [])),
                'conditions_tree' => $r['condition'] ?? null,
                'actions_tree' => $r['action_condition'] ?? null,
                'extension_attributes' => $r['extension_attributes'] ?? null,
            ];
            if ($this->promo->cartStaging()) {
                $out['dates_note'] = $this->promo->stagingDatesNote();
            }
        }
        return $out;
    }

    /**
     * @param \Magento\CatalogRule\Model\Rule $rule
     */
    public function catalogRule(object $rule, bool $full = false): array
    {
        $action = (string)$rule->getSimpleAction();
        $amount = (float)$rule->getDiscountAmount();
        try {
            $conditions = $rule->getConditions()->asArray();
        } catch (\Throwable) {
            $conditions = null;
        }
        $out = [
            'rule_id' => (int)$rule->getRuleId(),
            'name' => $rule->getName(),
            'is_active' => (bool)$rule->getIsActive(),
            'discount' => match ($action) {
                'by_percent' => sprintf('%s%% off the price', $this->num($amount)),
                'by_fixed' => sprintf('%s off the price', $this->num($amount)),
                'to_percent' => sprintf('price set to %s%% of the original', $this->num($amount)),
                'to_fixed' => sprintf('price set to %s', $this->num($amount)),
                default => $action . ' ' . $this->num($amount),
            },
            'simple_action' => $action,
            'discount_amount' => $amount,
            'dates' => $this->promo->catalogStaging() ? 'Content Staging' : ['from' => $this->date($rule->getData('from_date')), 'to' => $this->date($rule->getData('to_date'))],
            'websites' => $this->promo->websiteNames((array)$rule->getWebsiteIds()),
            'customer_groups' => $this->promo->groupNames((array)$rule->getCustomerGroupIds()),
            'priority' => (int)$rule->getSortOrder(),
            'stop_rules_processing' => (bool)$rule->getStopRulesProcessing(),
            'conditions' => ConditionText::render($conditions, 'none (applies to every product)'),
        ];
        if ($full) {
            $out += [
                'description' => $rule->getDescription(),
                'website_ids' => array_map('intval', (array)$rule->getWebsiteIds()),
                'customer_group_ids' => array_map('intval', (array)$rule->getCustomerGroupIds()),
                'conditions_tree' => $conditions,
            ];
            if ($this->promo->catalogStaging()) {
                $out['dates_note'] = $this->promo->stagingDatesNote();
            }
        }
        return $out;
    }

    private function discountText(string $action, float $amount, float $maxQty, int $step): string
    {
        $text = match ($action) {
            'by_percent' => sprintf('%s%% off matching items', $this->num($amount)),
            'by_fixed' => sprintf('%s off each matching item', $this->num($amount)),
            'cart_fixed' => sprintf('%s off the whole cart', $this->num($amount)),
            'buy_x_get_y' => sprintf('buy %d, get %s free', max(1, $step), $this->num($amount)),
            default => $action . ' ' . $this->num($amount),
        };
        if ($maxQty > 0) {
            $text .= sprintf(' (at most %s items discounted)', $this->num($maxQty));
        }
        if ($step > 0 && $action !== 'buy_x_get_y') {
            $text .= sprintf(' (per %d items)', $step);
        }
        return $text;
    }

    private function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    }

    private function date(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        return $value ? substr((string)$value, 0, 10) : null;
    }
}
