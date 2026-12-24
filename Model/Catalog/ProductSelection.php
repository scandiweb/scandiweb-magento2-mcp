<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Model\Catalog;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable as ConfigurableResource;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Change\Target\ProductTarget;

/**
 * Finds products by conditions (category, attribute values, price …) in one store scope.
 */
class ProductSelection
{
    private const OWN = ['status' => 1, 'price_from' => 1, 'price_to' => 1, 'has_special_price' => 1];

    public function __construct(
        private readonly CollectionFactory $collectionFactory,
        private readonly ConfigurableResource $configurable,
        private readonly EavConfig $eavConfig,
        private readonly AdminScope $adminScope
    ) {
    }

    public static function schema(): array
    {
        return [
            'type' => 'object',
            'description' => 'Which products; all conditions must match. At least one is needed.',
            'properties' => [
                'category_id' => ['type' => 'integer', 'minimum' => 1],
                'include_subcategories' => ['type' => 'boolean', 'description' => 'Default true'],
                'skus' => ['type' => 'array', 'maxItems' => 500, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64]],
                'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'Part of the SKU'],
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'description' => 'Part of the name'],
                'type_id' => ['type' => 'string', 'enum' => ['simple', 'configurable', 'virtual', 'bundle', 'grouped', 'downloadable', 'giftcard']],
                'status' => ['type' => 'string', 'enum' => ['enabled', 'disabled']],
                'visibility' => ['type' => 'string', 'enum' => array_keys(ProductTarget::VISIBILITY)],
                'price_from' => ['type' => 'number', 'minimum' => 0],
                'price_to' => ['type' => 'number', 'minimum' => 0],
                'has_special_price' => ['type' => 'boolean'],
                'attributes' => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'number', 'boolean']],
                    'description' => 'Attribute code => value; dropdowns by option label, e.g. {"manufacturer":"Nike","color":"Black"}'],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return int[] ascending ids
     * @throws LocalizedException
     */
    public function ids(array $where, int $storeId): array
    {
        $collection = $this->collection($storeId);
        $scope = $this->adminScope->current();
        if ($scope->isRestricted()) {
            $collection->addWebsiteFilter($scope->websiteFilter());
        }
        if (isset($where['category_id'])) {
            $this->filterCategory($collection, (int)$where['category_id'], (bool)($where['include_subcategories'] ?? true));
        }
        if (isset($where['skus'])) {
            $collection->addFieldToFilter('sku', ['in' => $where['skus'] ?: ['']]);
        }
        if (isset($where['sku'])) {
            $collection->addFieldToFilter('sku', ['like' => self::like($where['sku'])]);
        }
        if (isset($where['name'])) {
            $collection->addAttributeToFilter('name', ['like' => self::like($where['name'])]);
        }
        if (isset($where['type_id'])) {
            $collection->addFieldToFilter('type_id', $where['type_id']);
        }
        if (isset($where['status'])) {
            $collection->addAttributeToFilter('status', $where['status'] === 'enabled' ? Status::STATUS_ENABLED : Status::STATUS_DISABLED);
        }
        if (isset($where['visibility'])) {
            $collection->addAttributeToFilter('visibility', ProductTarget::VISIBILITY[$where['visibility']]);
        }
        foreach (['price_from' => 'gteq', 'price_to' => 'lteq'] as $key => $condition) {
            if (isset($where[$key])) {
                $collection->addAttributeToFilter('price', [$condition => $where[$key]]);
            }
        }
        if (isset($where['has_special_price'])) {
            $collection->addAttributeToFilter('special_price', [$where['has_special_price'] ? 'notnull' : 'null' => true], 'left');
        }
        foreach ((array)($where['attributes'] ?? []) as $code => $value) {
            $this->filterAttribute($collection, (string)$code, $value);
        }
        $ids = array_values(array_unique(array_map('intval', $collection->getAllIds())));
        sort($ids);
        return $ids;
    }

    /**
     * Products whose own price a rule changes. A configurable product has none: its variants carry it. The category,
     * name or brand is often only on the configurable, the colour and price only on the variant, so a variant
     * matches a condition by its own data or by its configurable's; price and status count only on the variant.
     *
     * @return array{0: int[], 1: int} ids, how many configurable products they come from
     */
    public function pricedIds(array $where, int $storeId): array
    {
        $own = array_intersect_key($where, self::OWN);
        $sets = [];
        foreach (array_diff_key($where, self::OWN, ['include_subcategories' => 1, 'attributes' => 1]) as $key => $value) {
            $sets[] = [$key => $value] + array_intersect_key($where, ['include_subcategories' => 1]);
        }
        foreach ((array)($where['attributes'] ?? []) as $code => $value) {
            $sets[] = ['attributes' => [$code => $value]];
        }
        $configurable = array_fill_keys($this->ids(['type_id' => 'configurable'], 0), true);
        $found = $own || !$sets || $this->adminScope->current()->isRestricted() ? array_fill_keys($this->ids($own, $storeId), true) : null;
        $parents = $configurable;
        foreach ($sets as $condition) {
            $ids = array_fill_keys($this->ids($condition, $storeId), true);
            $parents = array_intersect_key($parents, $ids);
            $ids += $this->variants(array_keys(array_intersect_key($configurable, $ids)));
            $found = $found === null ? $ids : array_intersect_key($found, $ids);
        }
        $found = array_keys(array_diff_key($found, $configurable));
        sort($found);
        return [$found, $sets ? count($parents) : 0];
    }

    /** @return array<int, true> */
    private function variants(array $parentIds): array
    {
        $children = [];
        foreach (array_chunk($parentIds, 1000) as $chunk) {
            $children += array_fill_keys(array_map('intval', array_values($this->configurable->getChildrenIds($chunk)[0])), true);
        }
        return $children;
    }

    /**
     * @param int[] $ids
     * @return array<int, array{sku: string, type_id: string, price: ?float, special_price: ?float}>
     */
    public function prices(array $ids, int $storeId): array
    {
        if (!$ids) {
            return [];
        }
        $collection = $this->collection($storeId);
        $collection->addIdFilter($ids)->addAttributeToSelect(['price', 'special_price']);
        $rows = [];
        foreach ($collection as $product) {
            $number = static fn(mixed $v): ?float => $v === null || $v === '' ? null : (float)$v;
            $rows[(int)$product->getId()] = [
                'sku' => (string)$product->getSku(),
                'type_id' => (string)$product->getTypeId(),
                'price' => $number($product->getData('price')),
                'special_price' => $number($product->getData('special_price')),
            ];
        }
        ksort($rows);
        return $rows;
    }

    private function collection(int $storeId): Collection
    {
        // Disabled and out of stock products count too, as in the admin grid.
        return $this->collectionFactory->create()->setStoreId($storeId)->setFlag('has_stock_status_filter', true);
    }

    private function filterCategory(Collection $collection, int $categoryId, bool $deep): void
    {
        $connection = $collection->getConnection();
        $path = $connection->fetchOne($connection->select()->from($collection->getTable('catalog_category_entity'), ['path'])->where('entity_id = ?', $categoryId)->limit(1));
        if (!$path) {
            throw new LocalizedException(__('No category with id %1.', $categoryId));
        }
        $products = $connection->select()->from(['cp' => $collection->getTable('catalog_category_product')], ['product_id']);
        if ($deep) {
            $products->join(['c' => $collection->getTable('catalog_category_entity')], 'c.entity_id = cp.category_id', [])
                ->where('c.path = ' . $connection->quote($path) . ' OR c.path LIKE ' . $connection->quote($path . '/%'));
        } else {
            $products->where('cp.category_id = ?', $categoryId);
        }
        $collection->getSelect()->where('e.entity_id IN (?)', new \Zend_Db_Expr((string)$products));
    }

    private function filterAttribute(Collection $collection, string $code, mixed $value): void
    {
        $attribute = $this->eavConfig->getAttribute('catalog_product', $code);
        if (!$attribute || !$attribute->getId()) {
            throw new LocalizedException(__('There is no product attribute "%1".', $code));
        }
        $value = is_bool($value) ? (string)(int)$value : (string)$value;
        if ($attribute->usesSource()) {
            $options = [];
            foreach ($attribute->getSource()->getAllOptions(false) as $option) {
                if (is_scalar($option['value'] ?? null)) {
                    $options[(string)$option['value']] = trim((string)($option['label'] ?? ''));
                }
            }
            $id = array_search(mb_strtolower(trim($value)), array_map('mb_strtolower', $options), true);
            if ($id === false && !isset($options[$value])) {
                throw new LocalizedException(__('"%1" is not an option of %2. Options: %3', $value, $code, implode(', ', array_slice($options, 0, 40))));
            }
            $value = $id === false ? $value : (string)$id;
        }
        $collection->addAttributeToFilter($code, $attribute->getFrontendInput() === 'multiselect' ? ['finset' => $value] : ['eq' => $value]);
    }

    private static function like(string $text): string
    {
        return '%' . addcslashes($text, '%_\\') . '%';
    }
}
