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
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Compat\Environment;
use Scandiweb\Mcp\Model\Promo\Promo;
use Scandiweb\Mcp\Model\Promo\RulePresenter;

class CartRuleGet implements RoleScopedToolInterface, RequirementsAwareToolInterface
{
    public function __construct(
        private readonly Promo $promo,
        private readonly RulePresenter $presenter,
        private readonly AdminScope $adminScope
    ) {
    }

    public function toolName(): string
    {
        return 'promo_cart_rule_get';
    }

    public function toolTitle(): string
    {
        return 'Get a cart price rule';
    }

    public function aiGuidance(): string
    {
        return 'One cart price rule in full: everything promo_cart_rule_search returns plus description, labels, the condition trees, '
            . 'and coupon totals (how many coupons, how many used). List the coupons with promo_coupon_list.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['rule_id' => ['type' => 'integer', 'minimum' => 1]],
            'required' => ['rule_id'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return Promo::CART_ACL;
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function requirements(): array
    {
        return [Requirement::feature(Environment::CART_RULES)];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $id = (int)$arguments['rule_id'];
        $model = $this->promo->cartRule($id);
        if (!$this->adminScope->current()->hasAnyWebsite((array)$model->getWebsiteIds())) {
            return ToolOutcome::fail(sprintf('No cart price rule with id %d in the websites your admin role may access.', $id));
        }
        $rule = $this->promo->cartRuleArray($model);
        $primary = $this->promo->coupons([['rule_id', $id, 'eq'], ['is_primary', 1, 'eq']], 1, 1)['items'];
        $out = $this->presenter->cartRule($rule, $primary ? (string)reset($primary)->getCode() : null, true);
        $out['coupons'] = $this->promo->couponStats($id);
        return ToolOutcome::ok($out);
    }
}
