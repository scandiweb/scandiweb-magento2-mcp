<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Promo;

use Scandiweb\Mcp\Api\Data\Requirement;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RequirementsAwareToolInterface;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\Target\CartRuleCreateTarget;
use Scandiweb\Mcp\Model\Compat\Environment;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Promo\Promo;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;

class CartRuleCreate implements RoleScopedToolInterface, RequirementsAwareToolInterface
{
    public function __construct(
        private readonly CartRuleCreateTarget $target,
        private readonly ChangeService $changes,
        private readonly McpTokenUserContext $userContext,
        private readonly Config $config,
        private readonly Promo $promo
    ) {
    }

    public function toolName(): string
    {
        return 'promo_cart_rule_create';
    }

    public function toolTitle(): string
    {
        return 'Propose a new cart price rule';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a new cart price rule: percent / fixed per item / fixed per cart / buy X get Y; no coupon, one specific code, '
            . 'or generated codes (coupon_type "auto", then promo_coupon_generate); websites; customer groups; simple conditions '
            . '(subtotal at least X, total quantity at least N, cart contains one of these SKUs) and which items get the discount (apply_to_skus). '
            . 'Nothing is created until a human approves. Revert deletes the rule again while nobody changed or used it. '
            . 'Check promo_cart_rule_search first so you do not create a duplicate.'
            . ($this->promo->cartStaging() ? ' ' . $this->promo->stagingDatesNote() . ' So no from_date / to_date here.' : '');
    }

    public function argumentsSchema(): array
    {
        $ids = ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => ['description' => 'Code (string) or id (integer).']];
        $skus = ['type' => 'array', 'maxItems' => 200, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64]];
        $properties = [
            'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
            'description' => ['type' => 'string', 'maxLength' => 5000],
            'label' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Label the customer sees next to the discount in the cart.'],
            'is_active' => ['type' => 'boolean', 'description' => 'Switched on right after approval?'],
            'simple_action' => ['type' => 'string', 'enum' => array_keys(Promo::CART_ACTIONS),
                'description' => 'by_percent: % off each matching item; by_fixed: amount off each matching item; cart_fixed: amount off the whole cart; buy_x_get_y: buy discount_step, get discount_amount free.'],
            'discount_amount' => ['type' => 'number', 'exclusiveMinimum' => 0],
            'discount_qty' => ['type' => 'number', 'minimum' => 0, 'description' => 'At most this many items discounted; 0 or omitted = no limit.'],
            'discount_step' => ['type' => 'integer', 'minimum' => 0, 'description' => 'buy_x_get_y: X, the number to buy.'],
            'apply_to_shipping' => ['type' => 'boolean'],
            'coupon_type' => ['type' => 'string', 'enum' => ['none', 'specific', 'auto']],
            'coupon_code' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'description' => 'For coupon_type "specific".'],
            'uses_per_coupon' => ['type' => 'integer', 'minimum' => 0, 'description' => '0 = unlimited.'],
            'uses_per_customer' => ['type' => 'integer', 'minimum' => 0, 'description' => '0 = unlimited.'],
            'websites' => $ids + ['description' => 'Website codes or ids, or ["all"].'],
            'customer_groups' => $ids + ['description' => 'Customer group codes or ids, or ["all"] (includes NOT LOGGED IN).'],
            'sort_order' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Priority; lower runs first.'],
            'stop_rules_processing' => ['type' => 'boolean', 'description' => 'Do not apply rules with lower priority after this one. Default false.'],
            'conditions' => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                'min_subtotal' => ['type' => 'number', 'minimum' => 0],
                'min_total_qty' => ['type' => 'number', 'minimum' => 0],
                'skus_in_cart' => $skus + ['description' => 'The cart contains at least one of these SKUs.'],
            ]],
            'apply_to_skus' => $skus + ['description' => 'Discount only these SKUs; omit for all items.'],
            'reason' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why, in one sentence. Shown to the approving admin.'],
        ];
        if (!$this->promo->cartStaging()) {
            $properties['from_date'] = ['type' => 'string', 'maxLength' => 10, 'format' => 'date', 'description' => 'YYYY-MM-DD'];
            $properties['to_date'] = ['type' => 'string', 'maxLength' => 10, 'format' => 'date', 'description' => 'YYYY-MM-DD'];
        }
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => ['name', 'is_active', 'simple_action', 'discount_amount', 'coupon_type', 'websites', 'customer_groups'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return Promo::CART_ACL;
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function requirements(): array
    {
        return [Requirement::feature(Environment::CART_RULES)];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $prepared = $this->target->prepare($arguments);
        $change = $this->changes->proposeAction(
            (array)$this->userContext->getIdentity(),
            $this->toolName(),
            CartRuleCreateTarget::TYPE,
            $prepared['ref'],
            $prepared['label'],
            $prepared['payload'],
            $arguments['reason'] ?? null
        );
        $result = [
            'applied' => false,
            'what_happens' => $prepared['payload']['what_happens'],
            'undo' => 'Can be reverted from the review page: Revert ' . $prepared['payload']['undo'] . '.',
            'next_step' => self::nextStep($this->config),
        ];
        if ($prepared['warnings']) {
            $result['warnings'] = $prepared['warnings'];
        }
        return ToolOutcome::ok($result + $change);
    }

    public static function nextStep(Config $config): string
    {
        return $config->isChatApprovalEnabled()
            ? 'Show the user what_happens. If the user explicitly confirms, call change_apply with this change_id; or the user can approve via review_url in Magento admin.'
            : 'Show the user what_happens and the review_url. An admin must open it and click Approve in Magento admin; you cannot apply it yourself.';
    }
}
