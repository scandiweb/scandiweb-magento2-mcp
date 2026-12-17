<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\ResourceModel\Product\Relation;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;

/**
 * Deletes a product (ProductRepositoryInterface::deleteById, REST DELETE /V1/products/:sku, ACL Magento_Catalog::products).
 * One-way: there is no revert. A snapshot of the main data is kept with the change for the record only; it is not
 * enough to rebuild the product (store-view values, images, options and links are gone).
 */
class ProductDeleteTarget implements PreparingTargetInterface
{
    public const TYPE = 'product_delete';
    private const SNAPSHOT = ['name', 'price', 'status', 'visibility', 'attribute_set_id', 'url_key', 'weight', 'created_at', 'updated_at'];

    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ProductResource $productResource,
        private readonly Relation $relation,
        private readonly StockRegistryInterface $stockRegistry,
        private readonly ProductCreateTarget $createTarget,
        private readonly CatalogScope $scope
    ) {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return ProductCreateTarget::ACL;
    }

    public function getFields(): array
    {
        return ['action' => 'text', 'params' => 'text', 'what_happens' => 'text'];
    }

    public function load(string $ref, ?int $storeId): array
    {
        return ['label' => $ref, 'values' => []];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $this->execute($values);
    }

    public function requiredPermissionsFor(array $payload): array
    {
        return [ProductCreateTarget::ACL];
    }

    public function prepare(array $in): array
    {
        $sku = trim((string)($in['sku'] ?? ''));
        $product = $this->product($sku);
        $snapshot = $this->snapshot($product);
        $warnings = [];
        $lines = [
            sprintf('Deletes product SKU %s "%s" (#%d, %s) from the whole store: every store view and website.', $product->getSku(), $product->getName(), $product->getId(), $product->getTypeId()),
            'Its images, custom options, stock, category assignments, URL rewrites and related-product links are deleted with it.',
        ];
        if ($ordered = $this->createTarget->orderedCount((int)$product->getId())) {
            $warnings[] = sprintf('It is on %d order lines. Orders keep their copy of name, SKU and price, but reorder and product links from those orders stop working.', $ordered);
        }
        if ($parents = $this->relation->getRelationsByChildren([(int)$product->getId()])[(int)$product->getId()] ?? []) {
            $warnings[] = sprintf('It is a child of %d other product(s) (configurable, bundle or grouped, ids %s); they lose this option.', count(array_unique($parents)), implode(', ', array_unique($parents)));
        }
        if ($product->getTypeId() === 'configurable') {
            $children = (array)$product->getTypeInstance()->getChildrenIds((int)$product->getId());
            $count = count(array_unique(array_merge([], ...array_values($children))));
            $warnings[] = sprintf('It is a configurable product with %d variants. The variants are NOT deleted with it: they stay as separate, not visible products. Delete them separately if they should go too.', $count);
        }
        if ((int)$product->getStatus() === 1) {
            $warnings[] = 'It is enabled, so customers can buy it now. Disabling it (catalog_product_update enabled=false) is reversible; deleting is not.';
        }
        $lines[] = 'This cannot be undone. A snapshot of the main fields is kept with the change for the record, but the product cannot be restored from it.';
        return [
            'ref' => (string)$product->getSku(),
            'label' => sprintf('Delete product SKU %s', $product->getSku()),
            'payload' => [
                'action' => 'delete',
                'params' => ['sku' => (string)$product->getSku(), 'product_id' => (int)$product->getId(), 'updated_at' => $snapshot['updated_at']],
                'snapshot' => $snapshot,
                'what_happens' => $lines,
                'warnings' => $warnings,
            ],
            'warnings' => $warnings,
        ];
    }

    public function execute(array $payload): mixed
    {
        $p = (array)$payload['params'];
        $product = $this->product((string)$p['sku']);
        if ((int)$product->getId() !== (int)$p['product_id']) {
            throw new LocalizedException(__('SKU %1 is now a different product (#%2); nothing was deleted.', $p['sku'], $product->getId()));
        }
        if ((string)$product->getData('updated_at') !== (string)$p['updated_at']) {
            throw new LocalizedException(__('SKU %1 was changed after the deletion was proposed; nothing was deleted. Propose it again if it should still go.', $p['sku']));
        }
        $this->scope->run(fn() => $this->productRepository->deleteById((string)$p['sku']));
        return ['deleted' => (string)$p['sku'], 'product_id' => (int)$p['product_id']];
    }

    /**
     * The main data at proposal time, for the record.
     */
    private function snapshot(Product $product): array
    {
        $snap = ['sku' => (string)$product->getSku(), 'product_id' => (int)$product->getId(), 'type_id' => $product->getTypeId()];
        foreach (self::SNAPSHOT as $key) {
            $snap[$key] = $product->getData($key);
        }
        $snap['website_ids'] = array_map('intval', $product->getWebsiteIds());
        $snap['category_ids'] = array_map('intval', $product->getCategoryIds());
        $item = $this->stockRegistry->getStockItem((int)$product->getId());
        $snap['qty'] = $item->getQty() !== null ? (float)$item->getQty() : null;
        $snap['images'] = array_values(array_map(fn($e) => $e->getFile(), (array)$product->getMediaGalleryEntries()));
        return $snap;
    }

    private function product(string $sku): Product
    {
        $id = $sku !== '' ? $this->productResource->getIdBySku($sku) : false;
        if (!$id) {
            throw new LocalizedException(__('No product with SKU "%1".', $sku));
        }
        return $this->productRepository->getById((int)$id, false, 0, true);
    }
}
