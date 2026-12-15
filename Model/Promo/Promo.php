<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Promo;

use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Reflection\DataObjectProcessor;
use Magento\Store\Model\StoreManagerInterface;
use Scandiweb\Mcp\Model\Compat\Environment;

/**
 * Cart and catalog price rules. Their modules can be removed from a store, so their classes are resolved only after
 * the module check (a constructor dependency would break DI compile there). Reads and creates go through the
 * service contracts; on Adobe Commerce the rule tables are versioned (row_id, Content Staging) and the repositories
 * and models handle that.
 */
class Promo
{
    public const CART_ACL = 'Magento_SalesRule::quote';
    public const CATALOG_ACL = 'Magento_CatalogRule::promo_catalog';
    public const COUPON_TYPES = [1 => 'none', 2 => 'specific', 3 => 'auto'];
    public const CART_ACTIONS = [
        'by_percent' => 'Percent of product price discount',
        'by_fixed' => 'Fixed amount discount per item',
        'cart_fixed' => 'Fixed amount discount for whole cart',
        'buy_x_get_y' => 'Buy X get Y free',
    ];
    public const CATALOG_ACTIONS = [
        'by_percent' => 'Apply as percentage of original',
        'by_fixed' => 'Apply as fixed amount',
        'to_percent' => 'Adjust final price to this percentage',
        'to_fixed' => 'Adjust final price to discount value',
    ];

    private ?array $websites = null;
    private ?array $groups = null;

    public function __construct(
        private readonly Environment $environment,
        private readonly ObjectManagerInterface $objectManager,
        private readonly StoreManagerInterface $storeManager,
        private readonly GroupRepositoryInterface $groupRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly DataObjectProcessor $dataObjectProcessor,
        private readonly ResourceConnection $resource
    ) {
    }

    public function hasCartRules(): bool
    {
        return $this->environment->has(Environment::CART_RULES);
    }

    public function hasCatalogRules(): bool
    {
        return $this->environment->has(Environment::CATALOG_RULES);
    }

    public function cartUnavailableReason(): string
    {
        return $this->environment->missingFeatureReason(Environment::CART_RULES);
    }

    public function catalogUnavailableReason(): string
    {
        return $this->environment->missingFeatureReason(Environment::CATALOG_RULES);
    }

    /** Adobe Commerce Content Staging: rule dates come from scheduled updates, not from from_date / to_date. */
    public function cartStaging(): bool
    {
        return $this->environment->hasModule('Magento_SalesRuleStaging');
    }

    public function catalogStaging(): bool
    {
        return $this->environment->hasModule('Magento_CatalogRuleStaging');
    }

    public function stagingDatesNote(): string
    {
        return 'This store uses Adobe Commerce Content Staging: rule dates are set with scheduled updates '
            . '(Marketing > Cart/Catalog Price Rules > rule > Scheduled Changes), not with from_date / to_date.';
    }

    /** @return \Magento\SalesRule\Api\RuleRepositoryInterface */
    public function ruleRepository(): object
    {
        $this->assertCart();
        return $this->objectManager->get(\Magento\SalesRule\Api\RuleRepositoryInterface::class);
    }

    /** @return \Magento\SalesRule\Api\CouponRepositoryInterface */
    public function couponRepository(): object
    {
        $this->assertCart();
        return $this->objectManager->get(\Magento\SalesRule\Api\CouponRepositoryInterface::class);
    }

    /** @return \Magento\SalesRule\Api\CouponManagementInterface */
    public function couponManagement(): object
    {
        $this->assertCart();
        return $this->objectManager->get(\Magento\SalesRule\Api\CouponManagementInterface::class);
    }

    /** @return \Magento\CatalogRule\Api\CatalogRuleRepositoryInterface */
    public function catalogRepository(): object
    {
        $this->assertCatalog();
        return $this->objectManager->get(\Magento\CatalogRule\Api\CatalogRuleRepositoryInterface::class);
    }

    /**
     * The @api Rule model, loaded. Used for updates: RuleRepository::save cannot clear a field
     * (Converter\ToModel drops null values), the model is what the admin Save uses.
     *
     * @return \Magento\SalesRule\Model\Rule
     */
    public function cartRuleModel(int $ruleId): object
    {
        $this->assertCart();
        $model = $this->objectManager->create(\Magento\SalesRule\Model\Rule::class)->load($ruleId);
        if (!$model->getId()) {
            throw new LocalizedException(__('No cart price rule with id %1.', $ruleId));
        }
        return $model;
    }

    /** @return \Magento\SalesRule\Model\ResourceModel\Rule\Collection */
    public function cartRuleCollection(): object
    {
        $this->assertCart();
        return $this->objectManager->create(\Magento\SalesRule\Model\ResourceModel\Rule\Collection::class);
    }

    /** @return \Magento\CatalogRule\Model\ResourceModel\Rule\Collection */
    public function catalogRuleCollection(): object
    {
        $this->assertCatalog();
        return $this->objectManager->create(\Magento\CatalogRule\Model\ResourceModel\Rule\Collection::class);
    }

    public function createObject(string $class): object
    {
        return $this->objectManager->create($class);
    }

    /**
     * @return \Magento\SalesRule\Api\Data\RuleInterface
     */
    public function cartRule(int $ruleId): object
    {
        try {
            return $this->ruleRepository()->getById($ruleId);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No cart price rule with id %1.', $ruleId));
        }
    }

    /**
     * @return \Magento\CatalogRule\Model\Rule
     */
    public function catalogRule(int $ruleId): object
    {
        try {
            return $this->catalogRepository()->get($ruleId);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No catalog price rule with id %1.', $ruleId));
        }
    }

    public function cartRuleArray(object $rule): array
    {
        return $this->dataObjectProcessor->buildOutputDataArray($rule, \Magento\SalesRule\Api\Data\RuleInterface::class);
    }

    /**
     * Coupons of a rule through the coupon repository.
     *
     * @param array<int, array{0: string, 1: mixed, 2: string}> $filters
     * @return array{items: \Magento\SalesRule\Api\Data\CouponInterface[], total: int}
     */
    public function coupons(array $filters, int $page = 1, int $size = 1000): array
    {
        foreach ($filters as [$field, $value, $condition]) {
            $this->searchCriteriaBuilder->addFilter($field, $value, $condition);
        }
        $result = $this->couponRepository()->getList(
            $this->searchCriteriaBuilder->setCurrentPage($page)->setPageSize($size)->create()
        );
        return ['items' => $result->getItems(), 'total' => (int)$result->getTotalCount()];
    }

    /**
     * Totals over all coupons of a rule. Aggregation (raw read): a rule can have hundreds of thousands of codes.
     * salesrule_coupon.rule_id is the rule id, not the staging row_id.
     *
     * @return array{count: int, used: int, times_used: int}
     */
    public function couponStats(int $ruleId): array
    {
        $this->assertCart();
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow($connection->select()
            ->from($this->resource->getTableName('salesrule_coupon'), [
                'count' => new \Magento\Framework\DB\Sql\Expression('COUNT(*)'),
                'used' => new \Magento\Framework\DB\Sql\Expression('COALESCE(SUM(times_used > 0), 0)'),
                'times_used' => new \Magento\Framework\DB\Sql\Expression('COALESCE(SUM(times_used), 0)'),
            ])
            ->where('rule_id = ?', $ruleId));
        return ['count' => (int)$row['count'], 'used' => (int)$row['used'], 'times_used' => (int)$row['times_used']];
    }

    public function couponCodeOwner(string $code): ?int
    {
        $found = $this->coupons([['code', $code, 'eq']], 1, 1)['items'];
        return $found ? (int)reset($found)->getRuleId() : null;
    }

    /**
     * @return array<int, string> website id => code (admin website excluded)
     */
    public function websites(): array
    {
        if ($this->websites === null) {
            $this->websites = [];
            foreach ($this->storeManager->getWebsites() as $website) {
                $this->websites[(int)$website->getId()] = (string)$website->getCode();
            }
        }
        return $this->websites;
    }

    /**
     * @return array<int, string> customer group id => code
     */
    public function customerGroups(): array
    {
        if ($this->groups === null) {
            $this->groups = [];
            foreach ($this->groupRepository->getList($this->searchCriteriaBuilder->create())->getItems() as $group) {
                $this->groups[(int)$group->getId()] = (string)$group->getCode();
            }
        }
        return $this->groups;
    }

    /**
     * Website codes or ids → ids; "all" = every website.
     *
     * @return int[]
     */
    public function resolveWebsites(array $values): array
    {
        return $this->resolve($values, $this->websites(), 'website');
    }

    /**
     * Customer group codes or ids → ids; "all" = every group.
     *
     * @return int[]
     */
    public function resolveGroups(array $values): array
    {
        return $this->resolve($values, $this->customerGroups(), 'customer group');
    }

    public function websiteNames(array $ids): array
    {
        return array_values(array_map(fn($id) => $this->websites()[(int)$id] ?? ('#' . $id), $ids));
    }

    public function groupNames(array $ids): array
    {
        return array_values(array_map(fn($id) => $this->customerGroups()[(int)$id] ?? ('#' . $id), $ids));
    }

    /**
     * Same as the admin "Save and Apply" (Controller\Adminhtml\Promo\Catalog\ApplyRules): Rule\Job::applyAll() marks the
     * catalogrule_rule indexer invalid, and the "rules need applying" flag is cleared.
     */
    public function applyCatalogRules(): string
    {
        $job = $this->objectManager->get(\Magento\CatalogRule\Model\Rule\Job::class);
        $job->applyAll();
        if ($job->hasError()) {
            throw new LocalizedException(__('Saved, but applying the catalog rules failed: %1', $job->getError()));
        }
        $this->objectManager->create(\Magento\CatalogRule\Model\Flag::class)->loadSelf()->setState(0)->save();
        return $this->catalogIndexNote();
    }

    public function catalogIndexNote(): string
    {
        try {
            $indexer = $this->objectManager->get(\Magento\Framework\Indexer\IndexerRegistry::class)->get('catalogrule_rule');
            $mode = $indexer->isScheduled() ? 'Update by Schedule' : 'Update on Save';
            $status = (string)$indexer->getStatus();
        } catch (\Exception) {
            return 'Applied like the admin "Save and Apply". Storefront prices change after the catalog rule index is rebuilt.';
        }
        return sprintf(
            'Applied like the admin "Save and Apply": the catalog rule index (catalogrule_rule, %s) is now "%s" and is rebuilt '
            . 'by the next cron run (indexer_reindex_all_invalid); storefront prices change after that. Without cron: bin/magento indexer:reindex catalogrule_rule.',
            $mode,
            $status
        );
    }

    /**
     * Whether the admin shows "rules need applying" (CatalogRule\Model\Flag state 1).
     */
    public function catalogRulesDirty(): bool
    {
        try {
            return (int)$this->objectManager->create(\Magento\CatalogRule\Model\Flag::class)->loadSelf()->getState() === 1;
        } catch (\Exception) {
            return false;
        }
    }

    private function resolve(array $values, array $known, string $what): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (!is_scalar($value)) {
                throw new LocalizedException(__('Each %1 must be a code or an id.', $what));
            }
            if (is_string($value) && strtolower($value) === 'all') {
                return array_values(array_filter(array_keys($known), fn($id) => !($what === 'website' && $id === 0)));
            }
            $id = is_numeric($value) ? (int)$value : array_search((string)$value, $known, true);
            if ($id === false || !isset($known[$id]) || ($what === 'website' && $id === 0)) {
                $list = [];
                foreach ($known as $k => $code) {
                    if (!($what === 'website' && $k === 0)) {
                        $list[] = $k . ' ' . $code;
                    }
                }
                throw new LocalizedException(__('Unknown %1 "%2". Known: %3.', $what, (string)$value, implode(', ', $list)));
            }
            $ids[$id] = $id;
        }
        if (!$ids) {
            throw new LocalizedException(__('At least one %1 is required.', $what));
        }
        return array_values($ids);
    }

    private function assertCart(): void
    {
        if (!$this->hasCartRules()) {
            throw new LocalizedException(__($this->cartUnavailableReason()));
        }
    }

    private function assertCatalog(): void
    {
        if (!$this->hasCatalogRules()) {
            throw new LocalizedException(__($this->catalogUnavailableReason()));
        }
    }
}
