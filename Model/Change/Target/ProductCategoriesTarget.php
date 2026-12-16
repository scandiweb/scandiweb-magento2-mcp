<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Catalog\Api\CategoryLinkManagementInterface;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Acl\RoleScope;
use Scandiweb\Mcp\Model\Acl\ScopeRules;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Catalog\ProductIndex;
use Scandiweb\Mcp\Model\Catalog\ProductPageCache;
use Scandiweb\Mcp\Model\Change\AdvisingTargetInterface;
use Scandiweb\Mcp\Model\Change\CheckingTargetInterface;
use Scandiweb\Mcp\Model\Change\RoleScopedTargetInterface;

/**
 * The categories a product is in, as one sorted id list ("3,15,22"), so Revert restores the exact set.
 * Links are added and removed one by one (CategoryLinkManagement) in store 0: the link repository saves the category,
 * which in the REST area's default store view would write store-view values.
 */
class ProductCategoriesTarget implements CheckingTargetInterface, AdvisingTargetInterface, RoleScopedTargetInterface
{
    public const TYPE = 'product_categories';

    public function __construct(
        private readonly ProductResource $productResource,
        private readonly CategoryLinkManagementInterface $links,
        private readonly CategoryCollectionFactory $categoryCollectionFactory,
        private readonly CatalogScope $scope,
        private readonly ScopeRules $rules,
        private readonly ProductIndex $productIndex,
        private readonly ProductPageCache $pageCache
    ) {
    }

    public static function join(array $ids): string
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        sort($ids);
        return implode(',', $ids);
    }

    /** @return int[] */
    public static function split(?string $value): array
    {
        return $value === null || $value === '' ? [] : array_map('intval', explode(',', $value));
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return 'Magento_Catalog::products';
    }

    public function getFields(): array
    {
        return ['category_ids' => 'text'];
    }

    public function load(string $ref, ?int $storeId): array
    {
        $connection = $this->productResource->getConnection();
        $ids = $connection->fetchCol($connection->select()
            ->from($this->productResource->getTable('catalog_category_product'), ['category_id'])
            ->where('product_id = ?', $this->productId($ref)));
        return ['label' => sprintf('Categories of SKU %s', $ref), 'values' => ['category_ids' => self::join($ids)]];
    }

    public function check(array $resulting, array $changed): array
    {
        $ids = self::split($resulting['category_ids'] ?? null);
        $found = $this->names($ids);
        if ($missing = array_diff($ids, array_keys($found))) {
            throw new LocalizedException(__('No category with id %1.', implode(', ', $missing)));
        }
        return $ids ? [] : ['The product will be in no category, so it shows in no category page (search can still find it).'];
    }

    public function advise(string $ref, ?int $storeId, array $before, array $after): array
    {
        $old = self::split($before['category_ids'] ?? null);
        $new = self::split($after['category_ids'] ?? null);
        $names = $this->names(array_merge($old, $new));
        $say = fn(array $ids) => implode(', ', array_map(fn($id) => sprintf('%s (#%d)', $names[$id] ?? '?', $id), $ids));
        $lines = [];
        if ($added = array_diff($new, $old)) {
            $lines[] = 'Adds to: ' . $say($added) . '. New links get position 0 in the category.';
        }
        if ($removed = array_diff($old, $new)) {
            $lines[] = 'Removes from: ' . $say($removed) . '. Revert adds it back at position 0.';
        }
        return $lines;
    }

    public function assertInScope(RoleScope $scope, string $ref, ?int $storeId, array $values): void
    {
        $id = $this->productId($ref);
        $this->rules->assertProductExclusive($scope, $id, 'change the categories of this product');
        $old = self::split($this->load($ref, null)['values']['category_ids']);
        $new = self::split($values['category_ids'] ?? null);
        foreach (array_merge(array_diff($new, $old), array_diff($old, $new)) as $categoryId) {
            $scope->assert($scope->canSeeCategory($this->rules->categoryPath($categoryId)), sprintf('Category #%d is outside your admin role\'s root categories.', $categoryId));
        }
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $id = $this->productId($ref);
        $ids = self::split($values['category_ids'] ?? null);
        $this->scope->run(fn() => $this->links->assignProductToCategories($ref, $ids));
        $this->productIndex->refresh([$id], ProductIndex::CATEGORY_INDEXERS);
        $this->pageCache->clean([$id]);
    }

    /** @return array<int, string> */
    private function names(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $collection = $this->categoryCollectionFactory->create();
        $collection->setStoreId(0)->addAttributeToSelect('name')->addFieldToFilter('entity_id', ['in' => $ids]);
        $names = [];
        foreach ($collection as $category) {
            $names[(int)$category->getId()] = (string)$category->getName();
        }
        return $names;
    }

    private function productId(string $sku): int
    {
        $id = (int)$this->productResource->getIdBySku($sku);
        if (!$id) {
            throw new LocalizedException(__('No product with SKU %1.', $sku));
        }
        return $id;
    }
}
