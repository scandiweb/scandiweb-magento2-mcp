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
 * Catalog price rules. CatalogRuleRepositoryInterface has no getList, so the rule collection filters and each row
 * is read through the repository.
 */
class CatalogRuleSearch implements RoleScopedToolInterface, RequirementsAwareToolInterface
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
        return 'promo_catalog_rule_search';
    }

    public function toolTitle(): string
    {
        return 'Search catalog price rules';
    }

    public function aiGuidance(): string
    {
        return 'Catalog price rules (Marketing > Catalog Price Rule): name, on/off, discount, dates, websites, customer groups, priority '
            . 'and a one-line summary of the product conditions. Also says whether rules are waiting to be applied. '
            . 'Use promo_catalog_rule_get for one rule in full.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Part of the rule name.'],
                'is_active' => ['type' => 'boolean'],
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
        return Promo::CATALOG_ACL;
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function requirements(): array
    {
        return [Requirement::feature(Environment::CATALOG_RULES)];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $page = (int)($arguments['page'] ?? 1);
        $size = min(self::MAX_PAGE, (int)($arguments['page_size'] ?? 20));
        $collection = $this->promo->catalogRuleCollection();
        if (isset($arguments['name']) && $arguments['name'] !== '') {
            $collection->addFieldToFilter('main_table.name', ['like' => '%' . addcslashes((string)$arguments['name'], '%_\\') . '%']);
        }
        if (isset($arguments['is_active'])) {
            $collection->addFieldToFilter('main_table.is_active', $arguments['is_active'] ? 1 : 0);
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
        $items = [];
        if (($page - 1) * $size < $total) {
            foreach ($collection as $row) {
                $items[] = $this->presenter->catalogRule($this->promo->catalogRule((int)$row->getRuleId()));
            }
        }
        $result = ['items' => $items, 'total_count' => $total, 'page' => $page, 'page_size' => $size, 'has_more' => $page * $size < $total,
            'rules_need_applying' => $this->promo->catalogRulesDirty()];
        if ($this->promo->catalogStaging()) {
            $result['dates_note'] = $this->promo->stagingDatesNote();
        }
        return ToolOutcome::ok($result);
    }
}
