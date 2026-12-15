<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Report;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Inventory\Msi;

class CatalogQuality implements RoleScopedToolInterface
{
    private const CHECKS = [
        'no_image' => 'Enabled, visible products without a base image.',
        'no_description' => 'Enabled, visible products with an empty description.',
        'no_price' => 'Enabled simple/virtual/downloadable products with no price above 0 at the default level nor in any store/website (with store_id: in that store).',
        'disabled_in_stock' => 'Disabled products that still have stock (quantity > 0 and in stock): stock nobody can buy.',
        'missing_meta' => 'Enabled, visible products with an empty meta title or meta description.',
    ];
    private const PRICED_TYPES = ['simple', 'virtual', 'downloadable'];

    public function __construct(
        private readonly CollectionFactory $collectionFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly Msi $msi,
        private readonly MetadataPool $metadataPool,
        private readonly EavConfig $eavConfig,
        private readonly AdminScope $adminScope
    ) {
    }

    public function toolName(): string
    {
        return 'report_catalog_quality';
    }

    public function toolTitle(): string
    {
        return 'Products needing updates (catalog quality)';
    }

    public function aiGuidance(): string
    {
        return 'Catalog quality check in groups, each with a total count and a few example products: no image, no description, '
            . 'no price, disabled but in stock, missing meta title/description. "Visible" means visible in catalog and/or search '
            . '(child simples of configurables are skipped for image, description and meta). Values are the admin (default) values '
            . 'unless store_id is given. Fix with catalog_product_update or catalog_product_bulk_update.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'only' => ['type' => 'string', 'enum' => array_keys(self::CHECKS), 'description' => 'Run just this check.'],
                'store_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Check the values of this store view (falls back to the default value).'],
                'type_id' => ['type' => 'string', 'maxLength' => 32, 'description' => 'Only this product type.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Example products per group. Default 10.'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Catalog::products';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $storeId = 0;
        if (isset($arguments['store_id'])) {
            try {
                $storeId = (int)$this->storeManager->getStore((int)$arguments['store_id'])->getId();
            } catch (NoSuchEntityException) {
                throw new LocalizedException(__('No store view with id %1.', $arguments['store_id']));
            }
        }
        $scope = $this->adminScope->current();
        if ($storeId && !$scope->hasStore($storeId)) {
            throw new LocalizedException(__('Store view %1 is outside the store views your admin role may access (role scopes).', $storeId));
        }
        $limit = (int)($arguments['limit'] ?? 10);
        $groups = [];
        foreach (self::CHECKS as $check => $meaning) {
            if (isset($arguments['only']) && $arguments['only'] !== $check) {
                continue;
            }
            $collection = $this->collectionFactory->create()->setStoreId($storeId)->addAttributeToSelect('name');
            if ($storeId) {
                $collection->addStoreFilter($storeId);
            } elseif ($scope->isRestricted()) {
                $collection->addWebsiteFilter($scope->websiteFilter());
            }
            if (!empty($arguments['type_id'])) {
                $collection->addFieldToFilter('type_id', $arguments['type_id']);
            }
            $this->filter($collection, $check, $storeId);
            $total = (int)$collection->getSize();
            $collection->setOrder('entity_id', 'ASC')->setPageSize($limit)->setCurPage(1);
            $items = [];
            foreach ($collection as $product) {
                $items[] = [
                    'id' => (int)$product->getId(),
                    'sku' => $product->getSku(),
                    'name' => $product->getName(),
                    'type_id' => $product->getTypeId(),
                ];
            }
            $groups[$check] = ['meaning' => $meaning, 'total_count' => $total, 'examples' => $items, 'has_more' => $total > count($items)];
        }
        return ToolOutcome::ok([
            'store_id' => $storeId,
            'groups' => $groups,
            'note' => $this->msi->isEnabled()
                ? 'disabled_in_stock uses Multi-Source Inventory source quantities (any enabled source).'
                : 'disabled_in_stock uses the classic stock item.',
        ]);
    }

    private function filter(Collection $collection, string $check, int $storeId): void
    {
        $empty = fn(string $attribute) => [['attribute' => $attribute, 'null' => true], ['attribute' => $attribute, 'eq' => '']];
        if ($check !== 'disabled_in_stock') {
            $collection->addAttributeToFilter('status', Status::STATUS_ENABLED);
        }
        if (in_array($check, ['no_image', 'no_description', 'missing_meta'], true)) {
            $collection->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);
        }
        switch ($check) {
            case 'no_image':
                $collection->addAttributeToFilter('image', [['null' => true], ['eq' => ''], ['eq' => 'no_selection']], 'left');
                break;
            case 'no_description':
                $collection->addAttributeToFilter($empty('description'), null, 'left');
                break;
            case 'missing_meta':
                $collection->addAttributeToFilter(array_merge($empty('meta_title'), $empty('meta_description')), null, 'left');
                break;
            case 'no_price':
                // Price scope can be website: the admin value is often empty while every website has its own price.
                $link = $this->metadataPool->getMetadata(ProductInterface::class)->getLinkField();
                $priceId = (int)$this->eavConfig->getAttribute(Product::ENTITY, 'price')->getId();
                $collection->addFieldToFilter('type_id', ['in' => self::PRICED_TYPES]);
                $collection->getSelect()->where('NOT EXISTS (SELECT 1 FROM ' . $collection->getTable('catalog_product_entity_decimal')
                    . " AS pd WHERE pd.$link = e.$link AND pd.attribute_id = $priceId AND pd.value > 0"
                    . ($storeId ? ' AND pd.store_id IN (0, ' . $storeId . ')' : '') . ')');
                break;
            case 'disabled_in_stock':
                $collection->addAttributeToFilter('status', Status::STATUS_DISABLED);
                if ($this->msi->isEnabled()) {
                    $collection->getSelect()->where('EXISTS (SELECT 1 FROM ' . $collection->getTable('inventory_source_item') . ' AS si'
                        . ' JOIN ' . $collection->getTable('inventory_source') . ' AS src ON src.source_code = si.source_code AND src.enabled = 1'
                        . ' WHERE si.sku = e.sku AND si.status = 1 AND si.quantity > 0)');
                } else {
                    $collection->getSelect()->where('EXISTS (SELECT 1 FROM ' . $collection->getTable('cataloginventory_stock_item') . ' AS csi'
                        . ' WHERE csi.product_id = e.entity_id AND csi.website_id = 0 AND csi.is_in_stock = 1 AND csi.qty > 0)');
                }
                break;
        }
    }
}
