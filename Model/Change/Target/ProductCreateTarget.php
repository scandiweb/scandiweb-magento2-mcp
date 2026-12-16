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
use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Copier;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\ResourceModel\Entity\Attribute\Set\CollectionFactory as SetCollectionFactory;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderItemRepositoryInterface;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Catalog\ProductIndex;
use Scandiweb\Mcp\Model\Catalog\DuplicateRequest;
use Scandiweb\Mcp\Model\Change\HtmlRisk;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;

/**
 * Creates a simple product (ProductRepositoryInterface) or duplicates a simple/virtual one (the admin "Save & Duplicate"
 * path, Product\Copier, which has no service contract). Revert deletes the new product, but only while it is
 * exactly as created and nobody has ordered it. If a step after the save fails (categories, stock), the new product
 * is deleted again, so a failed change leaves nothing behind (the steps use their own transactions and indexers).
 */
class ProductCreateTarget implements PreparingTargetInterface, RevertibleActionTargetInterface
{
    public const TYPE = 'product_create';
    public const ACL = 'Magento_Catalog::products';
    public const VISIBILITY = [
        'not_visible' => Visibility::VISIBILITY_NOT_VISIBLE,
        'catalog' => Visibility::VISIBILITY_IN_CATALOG,
        'search' => Visibility::VISIBILITY_IN_SEARCH,
        'catalog_search' => Visibility::VISIBILITY_BOTH,
    ];
    private const VOLATILE = ['updated_at', 'created_at', 'store_id'];

    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ProductInterfaceFactory $productFactory,
        private readonly ProductResource $productResource,
        private readonly StockRegistryInterface $stockRegistry,
        private readonly CategoryLinkManagementInterface $categoryLinks,
        private readonly CategoryCollectionFactory $categoryCollectionFactory,
        private readonly ProductCollectionFactory $productCollectionFactory,
        private readonly SetCollectionFactory $setCollectionFactory,
        private readonly EavConfig $eavConfig,
        private readonly OrderItemRepositoryInterface $orderItems,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly CatalogScope $scope,
        private readonly Copier $copier,
        private readonly DuplicateRequest $duplicateRequest,
        private readonly LoggerInterface $logger,
        private readonly ProductIndex $productIndex
    ) {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return self::ACL;
    }

    public function getFields(): array
    {
        return ['action' => 'text', 'params' => 'text', 'what_happens' => 'text', 'undo' => 'text'];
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
        return [self::ACL];
    }

    public function isRevertible(array $payload): bool
    {
        return true;
    }

    public function getRevertAclResourcesFor(array $payload): array
    {
        return [self::ACL];
    }

    public function prepare(array $in): array
    {
        return ($in['action'] ?? 'create') === 'duplicate' ? $this->prepareDuplicate($in) : $this->prepareCreate($in);
    }

    private function prepareCreate(array $in): array
    {
        $warnings = [];
        $sku = $this->freeSku((string)($in['sku'] ?? ''));
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') {
            throw new LocalizedException(__('name is required.'));
        }
        $price = (float)($in['price'] ?? -1);
        if ($price < 0) {
            throw new LocalizedException(__('price must be a number >= 0.'));
        }
        if ($price === 0.0) {
            $warnings[] = 'The price is 0: the product would be free.';
        }
        [$setId, $setName] = $this->attributeSet($in['attribute_set'] ?? null);
        $websites = isset($in['websites']) ? $this->scope->resolveWebsites((array)$in['websites']) : [$this->defaultWebsite()];
        $visibility = (string)($in['visibility'] ?? 'catalog_search');
        if (!isset(self::VISIBILITY[$visibility])) {
            throw new LocalizedException(__('visibility must be one of %1.', implode(', ', array_keys(self::VISIBILITY))));
        }
        $qty = isset($in['qty']) ? (float)$in['qty'] : 0.0;
        if ($qty < 0) {
            throw new LocalizedException(__('qty cannot be negative.'));
        }
        $categories = $this->categories((array)($in['category_ids'] ?? []));
        $params = [
            'sku' => $sku,
            'name' => $name,
            'price' => $price,
            'attribute_set_id' => $setId,
            'website_ids' => $websites,
            'enabled' => (bool)($in['enabled'] ?? false),
            'visibility' => $visibility,
            'qty' => $qty,
            'weight' => isset($in['weight']) ? (float)$in['weight'] : null,
            'url_key' => isset($in['url_key']) && $in['url_key'] !== '' ? strtolower(trim((string)$in['url_key'])) : null,
            'description' => isset($in['description']) && $in['description'] !== '' ? (string)$in['description'] : null,
            'short_description' => isset($in['short_description']) && $in['short_description'] !== '' ? (string)$in['short_description'] : null,
            'category_ids' => array_keys($categories),
        ];
        if ($params['url_key'] !== null && !preg_match('/^[a-z0-9][a-z0-9_-]*$/', $params['url_key'])) {
            throw new LocalizedException(__('url_key may only contain a-z, 0-9, "-" and "_".'));
        }
        if ($params['url_key'] !== null && ($owner = $this->urlKeyOwner($params['url_key'])) !== null) {
            throw new LocalizedException(__('url_key "%1" is already used by product SKU %2.', $params['url_key'], $owner));
        }
        foreach (['description', 'short_description'] as $field) {
            if ($risks = HtmlRisk::scan($params[$field])) {
                $warnings[] = sprintf('%s adds %s. This runs in the browser of everyone who views the product; the approver must check it is intended.', $field, implode(', ', $risks));
            }
        }
        if ($params['weight'] === null) {
            $warnings[] = 'No weight: a simple product without weight is treated as virtual at checkout (no shipping).';
        }
        $lines = [
            sprintf('Creates simple product SKU %s "%s", price %s, attribute set "%s".', $sku, $name, $price, $setName),
            sprintf('%s; visibility: %s; websites: %s.', $params['enabled'] ? 'Enabled' : 'Disabled (switch it on after checking it)', $visibility, $this->scope->names($websites, false)),
            sprintf('Stock: qty %s (default source), %s.', $qty, $qty > 0 ? 'in stock' : 'out of stock'),
            'Categories: ' . ($categories ? implode(', ', array_map(fn($id, $n) => sprintf('%s (#%d)', $n, $id), array_keys($categories), $categories)) : 'none') . '.',
        ];
        $set = array_keys(array_filter(['weight' => $params['weight'], 'url_key' => $params['url_key'], 'description' => $params['description'],
            'short_description' => $params['short_description']], fn($v) => $v !== null));
        if ($set) {
            $lines[] = 'Also sets: ' . implode(', ', $set) . '.';
        }
        $lines[] = 'Revert deletes the product again while it is unchanged and nobody has ordered it.';
        return $this->prepared('create', $params, $lines, $warnings, sprintf('Create product SKU %s', $sku), $sku);
    }

    private function prepareDuplicate(array $in): array
    {
        $source = $this->product(trim((string)($in['source_sku'] ?? '')));
        if (!in_array($source->getTypeId(), ['simple', 'virtual'], true)) {
            throw new LocalizedException(__('SKU %1 is a %2 product. Only simple and virtual products can be duplicated here; use "Save & Duplicate" in admin for others.', $source->getSku(), $source->getTypeId()));
        }
        $sku = $this->freeSku((string)($in['new_sku'] ?? ''));
        $name = isset($in['name']) && trim((string)$in['name']) !== '' ? trim((string)$in['name']) : null;
        $qty = isset($in['qty']) ? (float)$in['qty'] : 0.0;
        if ($qty < 0) {
            throw new LocalizedException(__('qty cannot be negative.'));
        }
        $params = ['source_sku' => $source->getSku(), 'source_id' => (int)$source->getId(), 'sku' => $sku, 'name' => $name, 'qty' => $qty];
        $lines = [
            sprintf('Duplicates SKU %s "%s" as new SKU %s%s, like "Save & Duplicate" in admin.', $source->getSku(), $source->getName(), $sku, $name !== null ? sprintf(' named "%s"', $name) : ''),
            'The copy keeps attributes, prices, websites, categories, images, custom options and related/up-sell/cross-sell links; meta title, keywords and description are cleared.',
            'The copy is DISABLED and gets its own URL key (Magento adds a number); switch it on after checking it.',
            sprintf('Stock of the copy: qty %s (default source), %s.', $qty, $qty > 0 ? 'in stock' : 'out of stock'),
            'Revert deletes the copy again while it is unchanged and nobody has ordered it.',
        ];
        return $this->prepared('duplicate', $params, $lines, [], sprintf('Duplicate SKU %s as %s', $source->getSku(), $sku), $sku);
    }

    private function prepared(string $action, array $params, array $lines, array $warnings, string $label, string $ref): array
    {
        return [
            'ref' => mb_substr($ref, 0, 200),
            'label' => mb_substr($label, 0, 250),
            'payload' => [
                'action' => $action,
                'params' => $params,
                'what_happens' => $lines,
                'warnings' => $warnings,
                'undo' => 'deletes the new product again if it is unchanged and nobody has ordered it',
            ],
            'warnings' => $warnings,
        ];
    }

    public function execute(array $payload): mixed
    {
        $p = (array)$payload['params'];
        $this->freeSku((string)$p['sku']);
        $id = null;
        $savedSku = (string)$p['sku'];
        try {
            if ($payload['action'] === 'duplicate') {
                $copy = $this->scope->run(fn() => $this->duplicate($p));
                [$id, $savedSku] = [(int)$copy->getId(), (string)$copy->getSku()];
                if ($savedSku !== $p['sku']) {
                    throw new LocalizedException(__('The copy was saved as SKU %1 instead of %2', $savedSku, $p['sku']));
                }
            } else {
                $id = $this->scope->run(fn() => $this->create($p));
            }
            if ($payload['action'] !== 'duplicate' && $p['category_ids']) {
                $this->scope->run(fn() => $this->categoryLinks->assignProductToCategories($p['sku'], array_map('intval', $p['category_ids'])));
            }
            $item = $this->stockRegistry->getStockItemBySku($p['sku']);
            $item->setQty((float)$p['qty']);
            $item->setIsInStock((float)$p['qty'] > 0);
            $this->stockRegistry->updateStockItemBySku($p['sku'], $item);
            $this->productIndex->refresh([$id]);
            return ['product_id' => $id, 'sku' => $p['sku'], 'snapshot' => $this->snapshot($id)];
        } catch (\Throwable $e) {
            $reason = $e instanceof LocalizedException ? rtrim((string)$e->getMessage(), '.') : 'Internal error';
            if (!$e instanceof LocalizedException) {
                $this->logger->error('MCP product create failed: ' . $e, ['exception' => $e]);
            }
            if ($id !== null && !$this->discard($id, $savedSku)) {
                throw new LocalizedException(__('%1. Product SKU %2 (#%3) was saved but could not be deleted again; check it in the admin.', $reason, $savedSku, $id), $e);
            }
            if ($id === null && $payload['action'] === 'duplicate' && $this->productResource->getIdBySku((string)$p['sku'])) {
                throw new LocalizedException(__('%1. SKU %2 now exists, so the copy may have been saved only in part; check it in the admin.', $reason, $p['sku']), $e);
            }
            throw new LocalizedException(__('%1. Nothing was created.', $reason), $e);
        }
    }

    /**
     * Deletes the product this change just saved, and only that one.
     */
    private function discard(int $id, string $sku): bool
    {
        try {
            if ((int)$this->productResource->getIdBySku($sku) === $id) {
                $this->scope->run(fn() => $this->productRepository->deleteById($sku));
            }
            return true;
        } catch (\Throwable $e) {
            $this->logger->error('MCP could not delete product ' . $sku . ' after a failed create: ' . $e, ['exception' => $e]);
            return false;
        }
    }

    private function create(array $p): int
    {
        /** @var Product $product */
        $product = $this->productFactory->create();
        $product->setSku($p['sku'])
            ->setName($p['name'])
            ->setTypeId('simple')
            ->setAttributeSetId((int)$p['attribute_set_id'])
            ->setPrice((float)$p['price'])
            ->setStatus($p['enabled'] ? Status::STATUS_ENABLED : Status::STATUS_DISABLED)
            ->setVisibility(self::VISIBILITY[$p['visibility']])
            ->setWebsiteIds(array_map('intval', $p['website_ids']))
            ->setStockData(['qty' => (float)$p['qty'], 'is_in_stock' => (int)((float)$p['qty'] > 0), 'use_config_manage_stock' => 1]);
        if ($p['weight'] !== null) {
            $product->setWeight((float)$p['weight']);
        }
        foreach (['url_key', 'description', 'short_description'] as $field) {
            if ($p[$field] !== null) {
                $product->setCustomAttribute($field, $p[$field]);
            }
        }
        return (int)$this->productRepository->save($product)->getId();
    }

    private function duplicate(array $p): Product
    {
        $source = $this->productRepository->getById((int)$p['source_id'], false, 0, true);
        if ($source->getSku() !== $p['source_sku']) {
            throw new LocalizedException(__('Product #%1 is no longer SKU %2.', $p['source_id'], $p['source_sku']));
        }
        $this->duplicateRequest->set((string)$p['sku'], $p['name']);
        try {
            $copy = $this->copier->copy($source);
        } finally {
            $this->duplicateRequest->clear();
        }
        return $copy;
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        $id = (int)($result['product_id'] ?? 0);
        if ($id < 1) {
            throw new LocalizedException(__('The id of the new product is not recorded; delete it in admin if needed.'));
        }
        try {
            $now = $this->snapshot($id);
        } catch (LocalizedException) {
            return ['note' => sprintf('Product #%d was already deleted.', $id)];
        }
        $then = (array)($result['snapshot'] ?? []);
        $changed = [];
        foreach (array_unique(array_merge(array_keys($then), array_keys($now))) as $key) {
            if (($then[$key] ?? null) !== ($now[$key] ?? null)) {
                $changed[] = $key;
            }
        }
        if ($changed) {
            throw new LocalizedException(__('Product #%1 (SKU %2) was changed after it was created (%3). It is kept; delete it in admin if needed.', $id, $now['sku'], implode(', ', $changed)));
        }
        if (($ordered = $this->orderedCount($id)) > 0) {
            throw new LocalizedException(__('SKU %1 is on %2 order lines. It is kept so the order history stays intact; disable it instead.', $now['sku'], $ordered));
        }
        $this->scope->run(fn() => $this->productRepository->deleteById($now['sku']));
        return ['note' => sprintf('Product #%d (SKU %s) deleted.', $id, $now['sku'])];
    }

    /**
     * What "unchanged since creation" compares: every scalar attribute at store 0, websites and categories; not the
     * timestamps, so an edit that was reverted again counts as unchanged.
     *
     * @return array<string, ?string>
     */
    public function snapshot(int $id): array
    {
        /** @var Product $product */
        $product = $this->productFactory->create();
        $product->setStoreId(0);
        $this->productResource->load($product, $id);
        if (!$product->getId()) {
            throw new LocalizedException(__('No product with id %1.', $id));
        }
        $snap = [];
        foreach ($product->getData() as $key => $value) {
            if ((is_scalar($value) || $value === null) && !in_array($key, self::VOLATILE, true)) {
                $snap[$key] = $value === null ? null : (string)$value;
            }
        }
        $websites = array_map('intval', $product->getWebsiteIds());
        sort($websites);
        $categories = array_map('intval', $product->getCategoryIds());
        sort($categories);
        $snap['websites'] = implode(',', $websites);
        $snap['categories'] = implode(',', $categories);
        ksort($snap);
        return $snap;
    }

    public function orderedCount(int $productId): int
    {
        $criteria = $this->searchCriteriaBuilder->addFilter('product_id', $productId)->setPageSize(1)->create();
        return (int)$this->orderItems->getList($criteria)->getTotalCount();
    }

    private function freeSku(string $sku): string
    {
        $sku = trim($sku);
        if ($sku === '' || mb_strlen($sku) > 64) {
            throw new LocalizedException(__('The SKU must be 1-64 characters.'));
        }
        if ($this->productResource->getIdBySku($sku)) {
            throw new LocalizedException(__('SKU %1 already exists.', $sku));
        }
        return $sku;
    }

    private function product(string $sku): Product
    {
        $id = $sku !== '' ? $this->productResource->getIdBySku($sku) : false;
        if (!$id) {
            throw new LocalizedException(__('No product with SKU "%1".', $sku));
        }
        return $this->productRepository->getById((int)$id, false, 0, true);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function attributeSet(mixed $value): array
    {
        $type = $this->eavConfig->getEntityType(Product::ENTITY);
        $sets = [];
        foreach ($this->setCollectionFactory->create()->setEntityTypeFilter((int)$type->getId()) as $set) {
            $sets[(int)$set->getId()] = (string)$set->getAttributeSetName();
        }
        if ($value === null || $value === '') {
            $id = (int)$type->getDefaultAttributeSetId();
            return [$id, $sets[$id] ?? 'Default'];
        }
        $id = is_numeric($value) ? (int)$value : array_search(mb_strtolower((string)$value), array_map('mb_strtolower', $sets), true);
        if ($id === false || !isset($sets[$id])) {
            throw new LocalizedException(__('Unknown attribute set "%1". Known: %2', (string)$value, implode(', ', array_slice($sets, 0, 60))));
        }
        return [(int)$id, $sets[$id]];
    }

    /**
     * @return array<int, string> id => name
     */
    private function categories(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        if (count($ids) > 50) {
            throw new LocalizedException(__('At most 50 categories.'));
        }
        $found = [];
        $collection = $this->categoryCollectionFactory->create();
        $collection->setStoreId(0)->addAttributeToSelect('name')->addFieldToFilter('entity_id', ['in' => $ids]);
        foreach ($collection as $category) {
            if ((int)$category->getLevel() >= 1) {
                $found[(int)$category->getId()] = (string)$category->getName();
            }
        }
        if ($missing = array_diff($ids, array_keys($found))) {
            throw new LocalizedException(__('No category with id %1.', implode(', ', $missing)));
        }
        return $found;
    }

    private function urlKeyOwner(string $urlKey): ?string
    {
        $collection = $this->productCollectionFactory->create();
        $collection->addStoreFilter(0)->addAttributeToFilter('url_key', $urlKey)->setPageSize(1);
        $item = $collection->getFirstItem();
        return $item->getId() ? (string)$item->getSku() : null;
    }

    private function defaultWebsite(): int
    {
        $websites = $this->scope->websites();
        if (count($websites) === 1) {
            return (int)array_key_first($websites);
        }
        throw new LocalizedException(__('This store has several websites; say which: websites = codes or ids (%1), or ["all"].', implode(', ', $websites)));
    }
}
