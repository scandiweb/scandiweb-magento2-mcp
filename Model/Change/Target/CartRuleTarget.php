<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Change\CheckingTargetInterface;
use Scandiweb\Mcp\Model\Change\ValidatingTargetInterface;
use Scandiweb\Mcp\Model\Promo\Promo;

/**
 * Simple fields of one cart price rule (ref = rule id). Read through RuleRepositoryInterface; written with the @api
 * Rule model like the admin Save, because the repository cannot clear a field (see Promo::cartRuleModel).
 * With Content Staging the dates belong to scheduled updates and are not offered.
 */
class CartRuleTarget implements ValidatingTargetInterface, CheckingTargetInterface
{
    public const TYPE = 'cart_rule';
    private const INTS = ['sort_order', 'uses_per_customer', 'uses_per_coupon', 'discount_step'];

    /** Rule data of the last load(), for check() (it only receives field values). */
    private array $context = [];

    public function __construct(private readonly Promo $promo)
    {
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
        $fields = [
            'is_active' => 'bool',
            'name' => 'string',
            'description' => 'text',
            'from_date' => 'date',
            'to_date' => 'date',
            'discount_amount' => 'number',
            'discount_qty' => 'number',
            'discount_step' => 'number',
            'sort_order' => 'number',
            'stop_rules_processing' => 'bool',
            'uses_per_customer' => 'number',
            'uses_per_coupon' => 'number',
            'apply_to_shipping' => 'bool',
        ];
        if ($this->promo->cartStaging()) {
            unset($fields['from_date'], $fields['to_date']);
        }
        return $fields;
    }

    public function validateValue(string $field, mixed $value): mixed
    {
        if (in_array($field, self::INTS, true) || $field === 'discount_amount' || $field === 'discount_qty') {
            if ($field === 'discount_qty' && ($value === null || (is_numeric($value) && (float)$value == 0))) {
                return null;
            }
            if (!is_numeric($value) || (float)$value < 0) {
                throw new LocalizedException(__('%1 must be a number >= 0.', $field));
            }
            if (in_array($field, self::INTS, true) && (float)$value != (int)$value) {
                throw new LocalizedException(__('%1 must be a whole number.', $field));
            }
        }
        if ($field === 'name' && is_string($value) && mb_strlen($value) > 255) {
            throw new LocalizedException(__('name is longer than 255 characters.'));
        }
        return $value;
    }

    public function check(array $resulting, array $changed): array
    {
        $warnings = [];
        $action = (string)($this->context['simple_action'] ?? '');
        if ($action === 'by_percent' && ($resulting['discount_amount'] ?? 0) > 100) {
            throw new LocalizedException(__('A percent discount cannot be more than 100.'));
        }
        $from = $resulting['from_date'] ?? null;
        $to = $resulting['to_date'] ?? null;
        if ($from && $to && $to < $from) {
            throw new LocalizedException(__('to_date (%1) is before from_date (%2).', $to, $from));
        }
        $active = (bool)($resulting['is_active'] ?? false);
        if ($active && isset($changed['is_active'])) {
            if ($to && $to < gmdate('Y-m-d')) {
                $warnings[] = sprintf('The rule ends on %s, which has passed: switching it on has no effect until to_date is moved.', $to);
            }
            if (($this->context['coupon_type'] ?? '') === 'NO_COUPON' && ($this->context['conditions'] ?? 0) === 0) {
                $warnings[] = sprintf('No coupon and no conditions: once on, every cart of the customer groups %s on websites %s gets this discount.',
                    implode(', ', $this->context['groups'] ?? []), implode(', ', $this->context['websites'] ?? []));
            }
        }
        if (isset($changed['uses_per_coupon']) && ($this->context['coupon_type'] ?? '') === 'NO_COUPON') {
            $warnings[] = 'uses_per_coupon has no effect: this rule has no coupon.';
        }
        if ($action === 'buy_x_get_y' && isset($changed['discount_step']) && (int)$resulting['discount_step'] < 1) {
            throw new LocalizedException(__('A buy X get Y rule needs discount_step (X) of at least 1.'));
        }
        return $warnings;
    }

    public function load(string $ref, ?int $storeId): array
    {
        $rule = $this->promo->cartRuleArray($this->promo->cartRule($this->id($ref)));
        $values = [];
        foreach ($this->getFields() as $field => $kind) {
            $value = $rule[$field] ?? null;
            $values[$field] = match (true) {
                $value === null || $value === '' => null,
                $kind === 'bool' => (bool)$value,
                $kind === 'number' => (float)$value,
                $kind === 'date' => substr((string)$value, 0, 10),
                default => (string)$value,
            };
        }
        // Magento stores "no limit" for discount_qty as 0 or NULL; treat both the same.
        if (($values['discount_qty'] ?? null) === 0.0) {
            $values['discount_qty'] = null;
        }
        $this->context = [
            'simple_action' => $rule['simple_action'] ?? null,
            'coupon_type' => (string)($rule['coupon_type'] ?? ''),
            'conditions' => \Scandiweb\Mcp\Model\Promo\ConditionText::count($rule['condition'] ?? null),
            'websites' => $this->promo->websiteNames((array)($rule['website_ids'] ?? [])),
            'groups' => $this->promo->groupNames((array)($rule['customer_group_ids'] ?? [])),
        ];
        return ['label' => sprintf('Cart price rule #%d "%s"', $rule['rule_id'], $rule['name'] ?? ''), 'values' => $values];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $model = $this->promo->cartRuleModel($this->id($ref));
        foreach ($values as $field => $value) {
            $model->setData($field, match (true) {
                $value === null => null,
                is_bool($value) => $value ? 1 : 0,
                in_array($field, self::INTS, true) => (int)$value,
                default => $value,
            });
        }
        $model->save();
    }

    private function id(string $ref): int
    {
        if (!ctype_digit($ref) || (int)$ref < 1) {
            throw new LocalizedException(__('A cart price rule id is a positive number, got "%1".', $ref));
        }
        return (int)$ref;
    }
}
