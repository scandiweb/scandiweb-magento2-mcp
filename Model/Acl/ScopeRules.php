<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Acl;

use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Cms\Model\ResourceModel\Block as BlockResource;
use Magento\Cms\Model\ResourceModel\Page as PageResource;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Scandiweb\Mcp\Model\Inventory\Msi;

/**
 * Magento_AdminGws's save/delete rules (Model\Models, Model\Controllers) for the entities the connector writes,
 * plus the lookups they need. Each assert*() throws when a restricted role may not do it; unrestricted roles pass.
 */
class ScopeRules
{
    public function __construct(
        private readonly ProductResource $productResource,
        private readonly CategoryResource $categoryResource,
        private readonly PageResource $pageResource,
        private readonly BlockResource $blockResource,
        private readonly StoreManagerInterface $storeManager,
        private readonly Msi $msi
    ) {
    }

    /** @return int[] */
    public function productWebsiteIds(int $productId): array
    {
        $connection = $this->productResource->getConnection();
        return array_map('intval', $connection->fetchCol($connection->select()
            ->from($this->productResource->getTable('catalog_product_website'), ['website_id'])
            ->where('product_id = ?', $productId)));
    }

    public function productIdBySku(string $sku): int
    {
        $id = $this->productResource->getIdBySku($sku);
        if (!$id) {
            throw new LocalizedException(__('No product with SKU "%1".', $sku));
        }
        return (int)$id;
    }

    public function canSeeProduct(RoleScope $scope, int $productId): bool
    {
        return !$scope->isRestricted() || $scope->hasAnyWebsite($this->productWebsiteIds($productId));
    }

    public function assertProductVisible(RoleScope $scope, int $productId): void
    {
        $scope->assert($this->canSeeProduct($scope, $productId), 'This product is not in any website your admin role may access (role scopes).');
    }

    /**
     * Magento's catalogProductLoadAfter/SaveBefore: a product shared with websites outside the role can be changed only
     * in the role's own store views and only in store- or website-scope attributes; global ones stay locked.
     *
     * @param string[] $attributeCodes
     */
    public function assertProductChange(RoleScope $scope, int $productId, ?int $storeId, array $attributeCodes): void
    {
        if (!$scope->isRestricted()) {
            return;
        }
        $websites = $this->productWebsiteIds($productId);
        $this->assertProductVisible($scope, $productId);
        if ($storeId) {
            $scope->assert($scope->hasStore($storeId), sprintf('Store view %d is outside the store views your admin role may access (role scopes).', $storeId));
        }
        if ($scope->hasExclusiveWebsites($websites)) {
            return;
        }
        $scope->assert((bool)$storeId, sprintf(
            'This product is also in websites your admin role cannot access, so it cannot be changed for all store views. Give store_id of one of your store views (%s).',
            implode(', ', $scope->storeIds())
        ));
        foreach ($attributeCodes as $code) {
            $attribute = $this->productResource->getAttribute($code === 'enabled' ? 'status' : $code);
            if (!$attribute) {
                continue;
            }
            $scope->assert(!$attribute->isScopeGlobal(), sprintf('"%s" is a global attribute shared by every website; your admin role covers only some websites of this product.', $code));
            $scope->assert(!$attribute->isScopeWebsite() || $scope->isWebsiteLevel(), sprintf('"%s" is a website-scope attribute; your admin role has no whole website.', $code));
        }
    }

    /** Delete, duplicate, gallery add/remove: only when every website of the product is the role's (AdminGws "exclusive"). */
    public function assertProductExclusive(RoleScope $scope, int $productId, string $what): void
    {
        if (!$scope->isRestricted()) {
            return;
        }
        $this->assertProductVisible($scope, $productId);
        $scope->assert($scope->hasExclusiveWebsites($this->productWebsiteIds($productId)), sprintf(
            'Cannot %s: this product is also in websites your admin role cannot access (role scopes).', $what
        ));
    }

    /** @param int[] $websiteIds */
    public function assertNewProduct(RoleScope $scope, array $websiteIds, array $categoryIds): void
    {
        if (!$scope->isRestricted()) {
            return;
        }
        $scope->assert($scope->isWebsiteLevel(), 'Your admin role has no whole website, so it cannot create products (role scopes).');
        $scope->assert($scope->hasExclusiveWebsites($websiteIds), sprintf(
            'A new product may only be assigned to your websites (ids %s).', implode(', ', $scope->websiteIds())
        ));
        foreach ($categoryIds as $categoryId) {
            $scope->assert($scope->canSeeCategory($this->categoryPath((int)$categoryId)), sprintf('Category #%d is outside your admin role\'s root categories.', $categoryId));
        }
    }

    public function categoryPath(int $categoryId): string
    {
        $connection = $this->categoryResource->getConnection();
        $path = $connection->fetchOne($connection->select()
            ->from($this->categoryResource->getEntityTable(), ['path'])
            ->where('entity_id = ?', $categoryId)
            ->limit(1));
        if ($path === false) {
            throw new LocalizedException(__('No category with id %1.', $categoryId));
        }
        return (string)$path;
    }

    /**
     * Magento's catalogCategorySaveBefore + catalogCategoryLoadAfter.
     *
     * @param string[] $attributeCodes
     */
    public function assertCategoryChange(RoleScope $scope, int $categoryId, ?int $storeId, array $attributeCodes): void
    {
        if (!$scope->isRestricted()) {
            return;
        }
        $path = $this->categoryPath($categoryId);
        $scope->assert($scope->canSaveCategory($path), 'This category is outside the root categories your admin role may change (role scopes).');
        if ($storeId) {
            $scope->assert($scope->hasStore($storeId), sprintf('Store view %d is outside the store views your admin role may access (role scopes).', $storeId));
        }
        if ($scope->hasExclusiveCategory($path)) {
            return;
        }
        $scope->assert((bool)$storeId, sprintf(
            'This category is shared with store views your admin role cannot access, so it cannot be changed for all store views. Give store_id of one of your store views (%s).',
            implode(', ', $scope->storeIds())
        ));
        foreach ($attributeCodes as $code) {
            $attribute = $this->categoryResource->getAttribute($code);
            if (!$attribute) {
                continue;
            }
            $scope->assert(!$attribute->isScopeGlobal(), sprintf('"%s" is a global category attribute; your admin role covers only some store views of this category.', $code));
            $scope->assert(!$attribute->isScopeWebsite() || $scope->isWebsiteLevel(), sprintf('"%s" is a website-scope attribute; your admin role has no whole website.', $code));
        }
    }

    /** Adding subcategories, moving: Magento needs exclusive access to the root category. */
    public function assertCategoryExclusive(RoleScope $scope, int $categoryId, string $what): void
    {
        if (!$scope->isRestricted()) {
            return;
        }
        $path = $this->categoryPath($categoryId);
        $scope->assert($scope->canSeeCategory($path), 'This category is outside the root categories your admin role may access (role scopes).');
        $scope->assert($scope->hasExclusiveCategory($path), sprintf(
            'Cannot %s here: the root category is shared with store groups your admin role cannot access (role scopes).', $what
        ));
    }

    /** @return int[] */
    public function cmsStoreIds(string $type, int $id): array
    {
        $resource = $type === 'page' ? $this->pageResource : $this->blockResource;
        return array_map('intval', (array)$resource->lookupStoreIds($id));
    }

    /** Magento's cmsPageSaveBefore/cmsBlockSaveBefore: every store view of the page/block must be the role's. */
    public function assertCms(RoleScope $scope, string $type, int $id): void
    {
        if (!$scope->isRestricted()) {
            return;
        }
        $stores = $this->cmsStoreIds($type, $id);
        $scope->assert($scope->hasExclusiveStores($stores), sprintf(
            'This CMS %s is shown in store views your admin role cannot access%s, so it cannot be changed (role scopes).',
            $type, in_array(0, $stores, true) ? ' (it is assigned to All Store Views)' : ''
        ));
    }

    /** Reading: content of All Store Views (0) shows in the role's stores too, so it is visible (not changeable). */
    public function canSeeCms(RoleScope $scope, string $type, int $id): bool
    {
        $stores = $scope->isRestricted() ? $this->cmsStoreIds($type, $id) : [];
        return !$scope->isRestricted() || in_array(0, $stores, true) || $scope->hasAnyStore($stores);
    }

    /** @param int[] $storeIds */
    public function assertNewCms(RoleScope $scope, array $storeIds): void
    {
        if (!$scope->isRestricted()) {
            return;
        }
        $scope->assert($scope->hasExclusiveStores($storeIds), sprintf(
            'New CMS content may only be assigned to your store views (ids %s), not to All Store Views.', implode(', ', $scope->storeIds())
        ));
    }

    public function storeWebsiteId(int $storeId): int
    {
        try {
            return (int)$this->storeManager->getStore($storeId)->getWebsiteId();
        } catch (NoSuchEntityException) {
            return -1;
        }
    }

    /** Magento's _salesEntitySaveBefore + validateSalesOrderViewAction. */
    public function assertOrderAction(RoleScope $scope, int $orderStoreId): void
    {
        if (!$scope->isRestricted()) {
            return;
        }
        $scope->assert($scope->hasStore($orderStoreId), 'This order is from a store view your admin role cannot access (role scopes).');
        $scope->assert(
            $scope->isWebsiteLevel() && $scope->hasWebsite($this->storeWebsiteId($orderStoreId), true),
            'Changing orders needs access to the whole website of the order; your admin role has only some of its store groups (role scopes).'
        );
    }

    /**
     * Magento's ruleSaveBefore / validateRuleEntityAction: changing a price rule needs every website of the rule.
     *
     * @param int[] $websiteIds
     */
    public function assertRule(RoleScope $scope, array $websiteIds): void
    {
        if (!$scope->isRestricted()) {
            return;
        }
        $scope->assert($scope->isWebsiteLevel(), 'Your admin role has no whole website, so price rules are read-only for it (role scopes).');
        $scope->assert($scope->hasExclusiveWebsites($websiteIds), sprintf(
            'This rule applies to websites your admin role cannot access (rule websites: %s; yours: %s).',
            implode(', ', $websiteIds) ?: 'none', implode(', ', $scope->websiteIds())
        ));
    }

    /**
     * Sources a role may see (read) or change (write): those of the stocks selling on its websites, plus the default source.
     *
     * @return string[]
     */
    public function allowedSources(RoleScope $scope, bool $write): array
    {
        $websites = $write ? $scope->websiteIds() : $scope->relevantWebsiteIds();
        $codes = [$this->msi->defaultSourceCode()];
        foreach ($websites as $websiteId) {
            try {
                $codes = array_merge($codes, array_keys($this->msi->sourcesForWebsite($websiteId)));
            } catch (\Exception) {
                continue;
            }
        }
        return array_values(array_unique($codes));
    }

    /**
     * Magento's catalogInventorySaveBefore needs website-level access; MSI sources must sell on one of the role's websites.
     *
     * @param string[] $fields stock fields: qty, is_in_stock, manage_stock, "<source>:qty", "<source>:in_stock"
     */
    public function assertStockChange(RoleScope $scope, int $productId, array $fields): void
    {
        if (!$scope->isRestricted()) {
            return;
        }
        $scope->assert($scope->isWebsiteLevel(), 'Your admin role has no whole website, so it cannot change stock (role scopes).');
        $this->assertProductVisible($scope, $productId);
        $allowed = $this->allowedSources($scope, true);
        foreach ($fields as $field) {
            if (str_contains($field, ':')) {
                $code = explode(':', $field, 2)[0];
                $scope->assert(in_array($code, $allowed, true), sprintf('Source "%s" does not sell on your websites (role scopes). Your sources: %s.', $code, implode(', ', $allowed)));
            }
        }
    }
}
