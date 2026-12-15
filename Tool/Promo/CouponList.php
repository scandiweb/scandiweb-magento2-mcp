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

class CouponList implements RoleScopedToolInterface, RequirementsAwareToolInterface
{
    private const MAX_PAGE = 200;

    public function __construct(
        private readonly Promo $promo,
        private readonly AdminScope $adminScope
    ) {
    }

    public function toolName(): string
    {
        return 'promo_coupon_list';
    }

    public function toolTitle(): string
    {
        return 'List coupons of a cart price rule';
    }

    public function aiGuidance(): string
    {
        return 'Coupon codes of one cart price rule with their usage: times used, usage limit, per-customer limit, expiry, '
            . 'generated or manual. Filter to used or unused codes. Totals for the whole rule are always included.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'rule_id' => ['type' => 'integer', 'minimum' => 1],
                'used' => ['type' => 'boolean', 'description' => 'true: only codes used at least once; false: only unused codes.'],
                'code' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Part of the code.'],
                'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100000],
                'page_size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PAGE, 'description' => 'Default 50, max 200.'],
            ],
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
        $rule = $this->promo->cartRule($id);
        if (!$this->adminScope->current()->hasAnyWebsite((array)$rule->getWebsiteIds())) {
            return ToolOutcome::fail(sprintf('No cart price rule with id %d in the websites your admin role may access.', $id));
        }
        $page = (int)($arguments['page'] ?? 1);
        $size = min(self::MAX_PAGE, (int)($arguments['page_size'] ?? 50));
        $filters = [['rule_id', $id, 'eq']];
        if (isset($arguments['used'])) {
            $filters[] = ['times_used', 0, $arguments['used'] ? 'gt' : 'eq'];
        }
        if (isset($arguments['code']) && $arguments['code'] !== '') {
            $filters[] = ['code', '%' . addcslashes((string)$arguments['code'], '%_\\') . '%', 'like'];
        }
        $result = $this->promo->coupons($filters, $page, $size);
        $items = [];
        foreach ($result['items'] as $c) {
            $items[] = [
                'coupon_id' => (int)$c->getCouponId(),
                'code' => $c->getCode(),
                'type' => (int)$c->getType() === 1 ? 'generated' : 'manual',
                'is_primary' => (bool)$c->getIsPrimary(),
                'times_used' => (int)$c->getTimesUsed(),
                'usage_limit' => $c->getUsageLimit() !== null ? (int)$c->getUsageLimit() : null,
                'usage_per_customer' => $c->getUsagePerCustomer() !== null ? (int)$c->getUsagePerCustomer() : null,
                'expiration_date' => $c->getExpirationDate(),
                'created_at' => $c->getCreatedAt(),
            ];
        }
        return ToolOutcome::ok([
            'rule_id' => $id,
            'rule_name' => $rule->getName(),
            'rule_totals' => $this->promo->couponStats($id),
            'items' => $items,
            'total_count' => $result['total'],
            'page' => $page,
            'page_size' => $size,
            'has_more' => $page * $size < $result['total'],
        ]);
    }
}
