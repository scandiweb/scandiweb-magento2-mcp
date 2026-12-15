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

/**
 * Cart price rules. Filtered with the rule collection (the repository cannot filter by customer group), each row
 * read through RuleRepositoryInterface.
 */
class CartRuleSearch implements RoleScopedToolInterface, RequirementsAwareToolInterface
{
    private const MAX_PAGE = 50;

    public function __construct(
        private readonly Promo $promo,
        private readonly RulePresenter $presenter,
        private readonly AdminScope $adminScope
    ) {
    }

    public function toolName(): string
    {
        return 'promo_cart_rule_search';
    }

    public function toolTitle(): string
    {
        return 'Search cart price rules';
    }

    public function aiGuidance(): string
    {
        return 'Cart price rules (Marketing > Cart Price Rules): name, on/off, coupon type and code, discount, dates, websites, customer groups, '
            . 'priority, usage (times used, limits) and a one-line summary of the conditions. Filter by name, active flag, coupon type, '
            . 'an exact coupon code (finds the rule that owns it), website or customer group. Use promo_cart_rule_get for one rule in full.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Part of the rule name.'],
                'is_active' => ['type' => 'boolean'],
                'coupon_type' => ['type' => 'string', 'enum' => ['none', 'specific', 'auto']],
                'coupon_code' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Exact coupon code; returns the rule that owns it.'],
                'website' => ['type' => 'string', 'maxLength' => 64, 'description' => 'Website code or id.'],
                'customer_group' => ['type' => 'string', 'maxLength' => 64, 'description' => 'Customer group code or id.'],
                'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100000],
                'page_size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PAGE, 'description' => 'Default 20, max 50.'],
            ],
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
        $page = (int)($arguments['page'] ?? 1);
        $size = min(self::MAX_PAGE, (int)($arguments['page_size'] ?? 20));
        $collection = $this->promo->cartRuleCollection();
        if (!empty($arguments['coupon_code'])) {
            $owner = $this->promo->couponCodeOwner((string)$arguments['coupon_code']);
            if ($owner === null) {
                return ToolOutcome::ok(['items' => [], 'total_count' => 0, 'page' => $page, 'page_size' => $size, 'has_more' => false,
                    'note' => 'No coupon with this exact code.']);
            }
            $collection->addFieldToFilter('main_table.rule_id', $owner);
        }
        if (isset($arguments['name']) && $arguments['name'] !== '') {
            $collection->addFieldToFilter('main_table.name', ['like' => '%' . addcslashes((string)$arguments['name'], '%_\\') . '%']);
        }
        if (isset($arguments['is_active'])) {
            $collection->addFieldToFilter('main_table.is_active', $arguments['is_active'] ? 1 : 0);
        }
        if (isset($arguments['coupon_type'])) {
            $collection->addFieldToFilter('main_table.coupon_type', array_search($arguments['coupon_type'], Promo::COUPON_TYPES, true));
        }
        $scope = $this->adminScope->current();
        $websites = isset($arguments['website']) ? $this->promo->resolveWebsites([$arguments['website']]) : null;
        if ($scope->isRestricted()) {
            // addWebsiteFilter() applies only its first call, so one call with the intersection.
            $websites = array_values(array_intersect($websites ?? $scope->websiteFilter(), $scope->websiteFilter())) ?: [-1];
        }
        if ($websites !== null) {
            $collection->addWebsiteFilter($websites);
        }
        if (isset($arguments['customer_group'])) {
            $collection->addCustomerGroupFilter($this->promo->resolveGroups([$arguments['customer_group']])[0]);
        }
        $collection->setOrder('main_table.rule_id', 'DESC')->setCurPage($page)->setPageSize($size);
        $total = (int)$collection->getSize();
        $ids = [];
        if (($page - 1) * $size < $total) {
            foreach ($collection as $row) {
                $ids[] = (int)$row->getRuleId();
            }
        }
        $codes = [];
        if ($ids) {
            foreach ($this->promo->coupons([['rule_id', $ids, 'in'], ['is_primary', 1, 'eq']], 1, count($ids))['items'] as $coupon) {
                $codes[(int)$coupon->getRuleId()] = (string)$coupon->getCode();
            }
        }
        $items = [];
        foreach ($ids as $id) {
            $items[] = $this->presenter->cartRule($this->promo->cartRuleArray($this->promo->cartRule($id)), $codes[$id] ?? null);
        }
        $result = ['items' => $items, 'total_count' => $total, 'page' => $page, 'page_size' => $size, 'has_more' => $page * $size < $total];
        if ($this->promo->cartStaging()) {
            $result['dates_note'] = $this->promo->stagingDatesNote();
        }
        return ToolOutcome::ok($result);
    }
}
