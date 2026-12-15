<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;
use Scandiweb\Mcp\Model\Promo\Promo;

/**
 * Creates a cart price rule through RuleRepositoryInterface (and its coupon through CouponRepositoryInterface).
 * Revert deletes the rule, but only while it is exactly as created, and nothing has used it.
 */
class CartRuleCreateTarget implements RevertibleActionTargetInterface
{
    public const TYPE = 'cart_rule_create';
    private const COMBINE = 'Magento\SalesRule\Model\Rule\Condition\Combine';
    private const ADDRESS = 'Magento\SalesRule\Model\Rule\Condition\Address';
    private const FOUND = 'Magento\SalesRule\Model\Rule\Condition\Product\Found';
    private const PRODUCT = 'Magento\SalesRule\Model\Rule\Condition\Product';
    private const PRODUCT_COMBINE = 'Magento\SalesRule\Model\Rule\Condition\Product\Combine';
    private const MAX_SKUS = 200;

    public function __construct(
        private readonly Promo $promo,
        private readonly ProductResource $productResource
    ) {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return Promo::CART_ACL;
    }

    public function getFields(): array
    {
        return ['action' => 'text', 'params' => 'text', 'what_happens' => 'text', 'undo' => 'text'];
    }

    public function load(string $ref, ?int $storeId): array
    {
        return ['label' => $ref, 'values' => []];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $this->execute($values);
    }

    public function requiredPermissionsFor(array $payload): array
    {
        return [Promo::CART_ACL];
    }

    public function isRevertible(array $payload): bool
    {
        return true;
    }

    public function getRevertAclResourcesFor(array $payload): array
    {
        return [Promo::CART_ACL];
    }

    /**
     * Validates the tool input and builds the payload shown to the approver.
     *
     * @return array{ref: string, label: string, payload: array, warnings: string[]}
     */
    public function prepare(array $in): array
    {
        $warnings = [];
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') {
            throw new LocalizedException(__('name is required.'));
        }
        $action = (string)$in['simple_action'];
        if (!isset(Promo::CART_ACTIONS[$action])) {
            throw new LocalizedException(__('simple_action must be one of %1.', implode(', ', array_keys(Promo::CART_ACTIONS))));
        }
        $amount = (float)$in['discount_amount'];
        if ($amount <= 0) {
            throw new LocalizedException(__('discount_amount must be more than 0.'));
        }
        if ($action === 'by_percent' && $amount > 100) {
            throw new LocalizedException(__('A percent discount cannot be more than 100.'));
        }
        $step = (int)($in['discount_step'] ?? 0);
        if ($action === 'buy_x_get_y' && $step < 1) {
            throw new LocalizedException(__('buy_x_get_y needs discount_step = X (how many to buy), at least 1; discount_amount = Y (how many free).'));
        }
        $couponType = (string)($in['coupon_type'] ?? 'none');
        $code = isset($in['coupon_code']) ? trim((string)$in['coupon_code']) : null;
        if ($couponType === 'specific') {
            if ($code === null || $code === '') {
                throw new LocalizedException(__('coupon_type "specific" needs coupon_code.'));
            }
            if (($owner = $this->promo->couponCodeOwner($code)) !== null) {
                throw new LocalizedException(__('Coupon code "%1" is already used by cart price rule #%2.', $code, $owner));
            }
        } elseif ($code !== null && $code !== '') {
            throw new LocalizedException(__('coupon_code is only for coupon_type "specific". For "auto", generate codes with promo_coupon_generate after the rule exists.'));
        }
        $staging = $this->promo->cartStaging();
        if ($staging && (!empty($in['from_date']) || !empty($in['to_date']))) {
            throw new LocalizedException(__($this->promo->stagingDatesNote() . ' Create the rule without dates, then schedule it in admin.'));
        }
        foreach (['from_date', 'to_date'] as $d) {
            if (!empty($in[$d]) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$in[$d])) {
                throw new LocalizedException(__('%1 must be YYYY-MM-DD.', $d));
            }
        }
        if (!empty($in['from_date']) && !empty($in['to_date']) && $in['to_date'] < $in['from_date']) {
            throw new LocalizedException(__('to_date is before from_date.'));
        }
        $websites = $this->promo->resolveWebsites((array)$in['websites']);
        $groups = $this->promo->resolveGroups((array)$in['customer_groups']);
        $cond = (array)($in['conditions'] ?? []);
        $skusInCart = $this->skus((array)($cond['skus_in_cart'] ?? []), 'conditions.skus_in_cart', $warnings);
        $applyTo = $this->skus((array)($in['apply_to_skus'] ?? []), 'apply_to_skus', $warnings);

        $params = [
            'name' => $name,
            'description' => isset($in['description']) ? (string)$in['description'] : null,
            'label' => isset($in['label']) ? (string)$in['label'] : null,
            'is_active' => (bool)$in['is_active'],
            'simple_action' => $action,
            'discount_amount' => $amount,
            'discount_qty' => isset($in['discount_qty']) ? (float)$in['discount_qty'] : null,
            'discount_step' => $step,
            'apply_to_shipping' => !empty($in['apply_to_shipping']),
            'coupon_type' => $couponType,
            'coupon_code' => $couponType === 'specific' ? $code : null,
            'uses_per_coupon' => (int)($in['uses_per_coupon'] ?? 0),
            'uses_per_customer' => (int)($in['uses_per_customer'] ?? 0),
            'website_ids' => $websites,
            'customer_group_ids' => $groups,
            'from_date' => $in['from_date'] ?? null,
            'to_date' => $in['to_date'] ?? null,
            'sort_order' => (int)($in['sort_order'] ?? 0),
            'stop_rules_processing' => !empty($in['stop_rules_processing']),
            'min_subtotal' => isset($cond['min_subtotal']) ? (float)$cond['min_subtotal'] : null,
            'min_total_qty' => isset($cond['min_total_qty']) ? (float)$cond['min_total_qty'] : null,
            'skus_in_cart' => $skusInCart,
            'apply_to_skus' => $applyTo,
        ];

        $lines = [];
        $lines[] = sprintf('Creates cart price rule "%s", %s.', $name, $params['is_active'] ? 'switched ON' : 'switched OFF');
        $lines[] = 'Discount: ' . match ($action) {
            'by_percent' => sprintf('%s%% off each matching item', $amount),
            'by_fixed' => sprintf('%s off each matching item', $amount),
            'cart_fixed' => sprintf('%s off the whole cart', $amount),
            'buy_x_get_y' => sprintf('buy %d, get %s free', $step, $amount),
        } . ($params['discount_qty'] ? sprintf(', at most %s items discounted', $params['discount_qty']) : '')
            . ($params['apply_to_shipping'] ? ', also on shipping' : '') . '.';
        $lines[] = match ($couponType) {
            'none' => 'No coupon: applies automatically to every cart that meets the conditions.',
            'specific' => sprintf('Coupon code: %s.', $code),
            'auto' => 'Coupon codes are generated separately (promo_coupon_generate); none exist until then.',
        };
        $lines[] = sprintf('Websites: %s. Customer groups: %s.', implode(', ', $this->promo->websiteNames($websites)), implode(', ', $this->promo->groupNames($groups)));
        $conds = [];
        if ($params['min_subtotal'] !== null) {
            $conds[] = sprintf('subtotal >= %s', $params['min_subtotal']);
        }
        if ($params['min_total_qty'] !== null) {
            $conds[] = sprintf('total items quantity >= %s', $params['min_total_qty']);
        }
        if ($skusInCart) {
            $conds[] = 'cart contains one of SKUs ' . implode(', ', $skusInCart);
        }
        $lines[] = 'Conditions: ' . ($conds ? implode('; ', $conds) : 'none') . '.';
        $lines[] = 'Discounted items: ' . ($applyTo ? 'only SKUs ' . implode(', ', $applyTo) : 'all items in the cart') . '.';
        $lines[] = sprintf('Uses per customer: %s. Uses per coupon: %s. Priority: %d%s.',
            $params['uses_per_customer'] ?: 'unlimited', $params['uses_per_coupon'] ?: 'unlimited', $params['sort_order'],
            $params['stop_rules_processing'] ? ', later rules are not applied' : '');
        $lines[] = $staging ? 'Dates: none (Content Staging; schedule it in admin if needed).'
            : sprintf('Dates: %s to %s.', $params['from_date'] ?: 'from now', $params['to_date'] ?: 'no end');
        if ($couponType === 'none' && !$conds && !$applyTo && $params['is_active']) {
            $warnings[] = 'No coupon and no conditions: every cart of these customer groups gets this discount as soon as it is approved.';
        }
        $lines[] = 'Revert deletes the rule again, as long as nobody changed it, generated or used its coupons, or placed an order with it.';
        return [
            'ref' => mb_substr($name, 0, 200),
            'label' => sprintf('Create cart price rule "%s"', mb_substr($name, 0, 200)),
            'payload' => [
                'action' => 'create',
                'params' => $params,
                'what_happens' => $lines,
                'undo' => 'deletes the rule again if nobody changed or used it',
            ],
            'warnings' => $warnings,
        ];
    }

    public function execute(array $payload): mixed
    {
        $p = (array)$payload['params'];
        if ($p['coupon_type'] === 'specific' && ($owner = $this->promo->couponCodeOwner((string)$p['coupon_code'])) !== null) {
            throw new LocalizedException(__('Coupon code "%1" was taken by cart price rule #%2 in the meantime.', $p['coupon_code'], $owner));
        }
        $rule = $this->promo->createObject(\Magento\SalesRule\Api\Data\RuleInterface::class);
        $rule->setName($p['name'])
            ->setDescription($p['description'])
            ->setIsActive((bool)$p['is_active'])
            ->setWebsiteIds($p['website_ids'])
            ->setCustomerGroupIds($p['customer_group_ids'])
            ->setSimpleAction($p['simple_action'])
            ->setDiscountAmount($p['discount_amount'])
            ->setDiscountQty($p['discount_qty'])
            ->setDiscountStep($p['discount_step'])
            ->setApplyToShipping((bool)$p['apply_to_shipping'])
            ->setUsesPerCoupon($p['uses_per_coupon'])
            ->setUsesPerCustomer($p['uses_per_customer'])
            ->setSortOrder($p['sort_order'])
            ->setStopRulesProcessing((bool)$p['stop_rules_processing'])
            ->setIsRss(false)
            ->setCouponType(match ($p['coupon_type']) {
                'specific' => \Magento\SalesRule\Api\Data\RuleInterface::COUPON_TYPE_SPECIFIC_COUPON,
                'auto' => \Magento\SalesRule\Api\Data\RuleInterface::COUPON_TYPE_AUTO,
                default => \Magento\SalesRule\Api\Data\RuleInterface::COUPON_TYPE_NO_COUPON,
            })
            // An "auto" rule only accepts generated coupons (type 1), see CouponRepository::save.
            ->setUseAutoGeneration($p['coupon_type'] === 'auto');
        if ($p['from_date']) {
            $rule->setFromDate($p['from_date']);
        }
        if ($p['to_date']) {
            $rule->setToDate($p['to_date']);
        }
        if ($p['label']) {
            $label = $this->promo->createObject(\Magento\SalesRule\Api\Data\RuleLabelInterface::class);
            $label->setStoreId(0)->setStoreLabel($p['label']);
            $rule->setStoreLabels([$label]);
        }
        $rule->setCondition($this->conditions($p));
        $rule->setActionCondition($this->actions($p));
        $saved = $this->promo->ruleRepository()->save($rule);
        $id = (int)$saved->getRuleId();
        if ($p['coupon_type'] === 'specific') {
            try {
                $coupon = $this->promo->createObject(\Magento\SalesRule\Api\Data\CouponInterface::class);
                // Manual (type 0) primary coupon; usage limits are copied from the rule by CouponRepository::save.
                $coupon->setRuleId($id)->setCode($p['coupon_code'])->setType(0)->setIsPrimary(true);
                $this->promo->couponRepository()->save($coupon);
            } catch (\Exception $e) {
                $this->promo->ruleRepository()->deleteById($id);
                throw new LocalizedException(__('The coupon could not be saved, so the rule was not created: %1', $e->getMessage()));
            }
        }
        return ['rule_id' => $id, 'coupon_code' => $p['coupon_code'], 'snapshot' => $this->snapshot($id)];
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        $id = (int)($result['rule_id'] ?? 0);
        if ($id < 1) {
            throw new LocalizedException(__('The id of the created rule is not recorded; delete it in admin if needed.'));
        }
        try {
            $now = $this->snapshot($id);
        } catch (LocalizedException) {
            return ['note' => sprintf('Rule #%d was already deleted.', $id)];
        }
        $then = (array)($result['snapshot'] ?? []);
        $changed = [];
        foreach (array_unique(array_merge(array_keys($then), array_keys($now))) as $key) {
            if (($then[$key] ?? null) != ($now[$key] ?? null)) {
                $changed[] = $key;
            }
        }
        if ($changed) {
            throw new LocalizedException(__('Rule #%1 was changed after it was created (%2). Revert those changes first, or delete the rule in admin.', $id, implode(', ', $changed)));
        }
        $stats = $this->promo->couponStats($id);
        $used = (int)$this->promo->cartRuleArray($this->promo->cartRule($id))['times_used'] + $stats['times_used'];
        if ($used > 0) {
            throw new LocalizedException(__('Rule #%1 has already been used in orders (%2 uses); it is kept so order history stays intact. Switch it off instead.', $id, $used));
        }
        $this->promo->ruleRepository()->deleteById($id);
        return ['note' => sprintf('Rule #%d deleted.', $id)];
    }

    /**
     * What "unchanged since creation" compares: the rule as the repository returns it (without usage counters) and its coupon count.
     */
    private function snapshot(int $id): array
    {
        $data = $this->promo->cartRuleArray($this->promo->cartRule($id));
        unset($data['times_used']);
        ksort($data);
        $snap = [];
        foreach ($data as $key => $value) {
            $snap[$key] = is_array($value) ? (string)json_encode($value) : $value;
        }
        $snap['coupons'] = $this->promo->couponStats($id)['count'];
        return $snap;
    }

    /**
     * @return \Magento\SalesRule\Api\Data\ConditionInterface
     */
    private function conditions(array $p): object
    {
        $children = [];
        if ($p['min_subtotal'] !== null) {
            $children[] = $this->condition(self::ADDRESS, 'base_subtotal', '>=', (string)$p['min_subtotal']);
        }
        if ($p['min_total_qty'] !== null) {
            $children[] = $this->condition(self::ADDRESS, 'total_qty', '>=', (string)$p['min_total_qty']);
        }
        if ($p['skus_in_cart']) {
            $found = $this->condition(self::FOUND, null, null, '1', 'all');
            $found->setConditions([$this->condition(self::PRODUCT, 'sku', '()', implode(', ', $p['skus_in_cart']))]);
            $children[] = $found;
        }
        $root = $this->condition(self::COMBINE, null, null, '1', 'all');
        $root->setConditions($children);
        return $root;
    }

    /**
     * @return \Magento\SalesRule\Api\Data\ConditionInterface
     */
    private function actions(array $p): object
    {
        $root = $this->condition(self::PRODUCT_COMBINE, null, null, '1', 'all');
        $root->setConditions($p['apply_to_skus'] ? [$this->condition(self::PRODUCT, 'sku', '()', implode(', ', $p['apply_to_skus']))] : []);
        return $root;
    }

    private function condition(string $type, ?string $attribute, ?string $operator, string $value, ?string $aggregator = null): object
    {
        $c = $this->promo->createObject(\Magento\SalesRule\Api\Data\ConditionInterface::class);
        $c->setConditionType($type)->setValue($value);
        if ($attribute !== null) {
            $c->setAttributeName($attribute);
        }
        if ($operator !== null) {
            $c->setOperator($operator);
        }
        if ($aggregator !== null) {
            $c->setAggregatorType($aggregator);
        }
        return $c;
    }

    /**
     * @return string[] trimmed, unique; unknown SKUs only warn (the product may be created later)
     */
    private function skus(array $skus, string $field, array &$warnings): array
    {
        $clean = [];
        foreach ($skus as $sku) {
            $sku = trim((string)$sku);
            if ($sku === '') {
                continue;
            }
            if (str_contains($sku, ',')) {
                throw new LocalizedException(__('%1: SKU "%2" contains a comma, which a rule condition cannot match.', $field, $sku));
            }
            $clean[$sku] = $sku;
        }
        if (count($clean) > self::MAX_SKUS) {
            throw new LocalizedException(__('%1: at most %2 SKUs.', $field, self::MAX_SKUS));
        }
        if ($clean) {
            $known = $this->productResource->getProductsIdsBySkus(array_values($clean));
            $knownLower = array_map('strtolower', array_map('strval', array_keys($known)));
            $missing = array_filter($clean, fn($sku) => !in_array(strtolower($sku), $knownLower, true));
            if ($missing) {
                $warnings[] = sprintf('%s: no product with SKU %s (the condition will simply not match them).', $field, implode(', ', $missing));
            }
        }
        return array_values($clean);
    }
}
