<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use Magento\Catalog\Api\CategoryLinkManagementInterface;
use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Copier;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product\Relation;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Type;
use Magento\Eav\Model\ResourceModel\Entity\Attribute\Set\Collection as SetCollection;
use Magento\Eav\Model\ResourceModel\Entity\Attribute\Set\CollectionFactory as SetCollectionFactory;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\OrderItemSearchResultInterface;
use Magento\Sales\Api\OrderItemRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;
use Scandiweb\Mcp\Model\Change\Target\ProductCreateTarget;
use Scandiweb\Mcp\Model\Change\Target\ProductDeleteTarget;

class ProductCreateDeleteTargetTest extends TestCase
{
    private ?\Scandiweb\Mcp\Model\Catalog\ProductIndex $productIndex = null;
    /** sku => data */
    private array $products = [];
    private int $orderLines = 0;
    private array $deleted = [];
    private ?\Throwable $categoryError = null;
    private array $websites = [2 => 'uk', 3 => 'roi'];

    private function product(array $data): Product
    {
        $p = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->onlyMethods(['getMediaGalleryEntries', 'getSku'])->getMock();
        $p->method('getMediaGalleryEntries')->willReturn([]);
        $p->method('getSku')->willReturnCallback(fn() => $p->getData('sku'));
        $p->setData($data + ['entity_id' => $data['id'] ?? null]);
        return $p;
    }

    private function byId(int $id): ?array
    {
        foreach ($this->products as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }

    private function create(): ProductCreateTarget
    {
        $factory = $this->createMock(ProductInterfaceFactory::class);
        $factory->method('create')->willReturnCallback(fn() => $this->product([]));
        $resource = $this->createMock(ProductResource::class);
        $resource->method('getIdBySku')->willReturnCallback(fn($sku) => $this->products[$sku]['id'] ?? false);
        $resource->method('load')->willReturnCallback(function ($p, $id) use ($resource) {
            $row = $this->byId((int)$id) ?? [];
            $p->setData($row + ['store_id' => 0, 'entity_id' => $row['id'] ?? null]);
            return $resource;
        });
        $repo = $this->createMock(ProductRepositoryInterface::class);
        $repo->method('getById')->willReturnCallback(fn($id) => $this->product($this->byId((int)$id)));
        $repo->method('deleteById')->willReturnCallback(function ($sku) {
            $this->deleted[] = $sku;
            unset($this->products[$sku]);
            return true;
        });
        $repo->method('save')->willReturnCallback(function ($p) {
            $this->products[$p->getSku()] = ['id' => 61, 'sku' => $p->getSku()];
            $p->setId(61);
            return $p;
        });
        $links = $this->createMock(CategoryLinkManagementInterface::class);
        $links->method('assignProductToCategories')->willReturnCallback(fn() => $this->categoryError
            ? throw $this->categoryError : true);
        $orders = $this->createMock(OrderItemRepositoryInterface::class);
        $results = $this->createMock(OrderItemSearchResultInterface::class);
        $results->method('getTotalCount')->willReturnCallback(fn() => $this->orderLines);
        $orders->method('getList')->willReturn($results);
        $builder = $this->createMock(SearchCriteriaBuilder::class);
        $builder->method('addFilter')->willReturnSelf();
        $builder->method('setPageSize')->willReturnSelf();
        $builder->method('create')->willReturn($this->createMock(SearchCriteria::class));
        $type = $this->createMock(Type::class);
        $type->method('getId')->willReturn(4);
        $type->method('getDefaultAttributeSetId')->willReturn(4);
        $eav = $this->createMock(EavConfig::class);
        $eav->method('getEntityType')->willReturn($type);
        $sets = $this->createMock(SetCollection::class);
        $sets->method('setEntityTypeFilter')->willReturn(new \ArrayIterator([
            new DataObject(['id' => 4, 'attribute_set_name' => 'Default']), new DataObject(['id' => 222, 'attribute_set_name' => 'Apron'])]));
        $setFactory = $this->createMock(SetCollectionFactory::class);
        $setFactory->method('create')->willReturn($sets);
        $scope = $this->createMock(CatalogScope::class);
        $scope->method('websites')->willReturnCallback(fn() => $this->websites);
        $scope->method('resolveWebsites')->willReturn([2]);
        $scope->method('names')->willReturn('uk');
        $scope->method('run')->willReturnCallback(fn($fn) => $fn());
        return new ProductCreateTarget($repo, $factory, $resource, $this->createMock(StockRegistryInterface::class),
            $links, $this->createMock(CategoryCollectionFactory::class),
            $this->createMock(ProductCollectionFactory::class), $setFactory, $eav, $orders, $builder, $scope, $this->createMock(Copier::class), new \Scandiweb\Mcp\Model\Catalog\DuplicateRequest(),
            $this->createMock(\Psr\Log\LoggerInterface::class), $this->productIndex ??= $this->createMock(\Scandiweb\Mcp\Model\Catalog\ProductIndex::class));
    }

    public function testCreateValidation(): void
    {
        $this->products['TAKEN'] = ['id' => 5, 'sku' => 'TAKEN'];
        try {
            $this->create()->prepare(['sku' => 'TAKEN', 'name' => 'x', 'price' => 1, 'websites' => ['uk']]);
            $this->fail('existing sku accepted');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('SKU TAKEN already exists', $e->getMessage());
        }
        try {
            $this->create()->prepare(['sku' => 'NEW', 'name' => 'x', 'price' => 1]);
            $this->fail('no website chosen on a multi-website store');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('several websites', $e->getMessage());
        }
        $p = $this->create()->prepare(['sku' => 'NEW', 'name' => 'Apron', 'price' => 0, 'websites' => ['uk'], 'attribute_set' => 'apron',
            'description' => '<iframe src="https://x.test"></iframe>']);
        $this->assertSame(222, $p['payload']['params']['attribute_set_id']);
        $this->assertFalse($p['payload']['params']['enabled'], 'disabled unless asked');
        $text = implode(' ', $p['warnings']);
        $this->assertStringContainsString('price is 0', $text);
        $this->assertStringContainsString('<iframe>', $text);
        $this->assertStringContainsString('No weight', $text);
    }

    public function testFailedCreateLeavesNoProductBehind(): void
    {
        $payload = ['action' => 'create', 'params' => ['sku' => 'NEW', 'name' => 'Apron', 'price' => 9.5, 'attribute_set_id' => 4,
            'website_ids' => [2], 'enabled' => false, 'visibility' => 'catalog_search', 'qty' => 3.0, 'weight' => 1.0,
            'url_key' => null, 'description' => null, 'short_description' => null, 'category_ids' => [10]]];
        $this->categoryError = new LocalizedException(__('Category 10 is locked.'));
        try {
            $this->create()->execute($payload);
            $this->fail('expected failure');
        } catch (LocalizedException $e) {
            $this->assertSame('Category 10 is locked. Nothing was created.', $e->getMessage());
        }
        $this->assertSame(['NEW'], $this->deleted);
        $this->assertArrayNotHasKey('NEW', $this->products, 'the SKU is free to propose again');

        $this->categoryError = new \RuntimeException('SQLSTATE deadlock');
        try {
            $this->create()->execute($payload);
            $this->fail('expected failure');
        } catch (LocalizedException $e) {
            $this->assertSame('Internal error. Nothing was created.', $e->getMessage());
        }
    }

    public function testDuplicateOnlySimpleOrVirtual(): void
    {
        $this->products['CONF'] = ['id' => 8, 'sku' => 'CONF', 'type_id' => 'configurable', 'name' => 'Jacket'];
        $this->expectExceptionMessage('Only simple and virtual products');
        $this->create()->prepare(['action' => 'duplicate', 'source_sku' => 'CONF', 'new_sku' => 'CONF-2']);
    }

    public function testRevertDeletesOnlyAnUnchangedUnsoldProduct(): void
    {
        $this->products['NEW'] = ['id' => 60, 'sku' => 'NEW', 'name' => 'Apron', 'price' => '9.5000', 'status' => '2',
            'updated_at' => '2026-12-14 10:00:00', 'website_ids' => [2], 'category_ids' => []];
        $t = $this->create();
        $result = json_decode((string)json_encode(['product_id' => 60, 'snapshot' => $t->snapshot(60)]), true);

        $this->orderLines = 1;
        try {
            $t->revertAction(['action' => 'create'], $result);
            $this->fail('ordered product deleted');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('on 1 order lines', $e->getMessage());
        }
        $this->orderLines = 0;
        $this->products['NEW']['price'] = '12.0000';
        try {
            $t->revertAction(['action' => 'create'], $result);
            $this->fail('changed product deleted');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('changed after it was created (price)', $e->getMessage());
        }
        $this->products['NEW']['price'] = '9.5000';
        $this->assertStringContainsString('deleted', $t->revertAction(['action' => 'create'], $result)['note']);
        $this->assertSame(['NEW'], $this->deleted);
    }

    public function testDeleteIsOneWayAndRefusesAProductChangedSinceProposal(): void
    {
        $this->products['OLD'] = ['id' => 70, 'sku' => 'OLD', 'name' => 'Old apron', 'status' => '1', 'type_id' => 'simple',
            'updated_at' => '2026-01-01 00:00:00', 'website_ids' => [2], 'category_ids' => [10]];
        $create = $this->create();
        $relation = $this->createMock(Relation::class);
        $relation->method('getRelationsByChildren')->willReturn([70 => [900]]);
        $stock = $this->createMock(StockRegistryInterface::class);
        $stock->method('getStockItem')->willReturn(new class {
            public function getQty() { return 3; }
        });
        $repo = $this->createMock(ProductRepositoryInterface::class);
        $repo->method('getById')->willReturnCallback(fn($id) => $this->product($this->byId((int)$id)));
        $repo->method('deleteById')->willReturnCallback(function ($sku) {
            $this->deleted[] = $sku;
            return true;
        });
        $resource = $this->createMock(ProductResource::class);
        $resource->method('getIdBySku')->willReturnCallback(fn($sku) => $this->products[$sku]['id'] ?? false);
        $scope = $this->createMock(CatalogScope::class);
        $scope->method('run')->willReturnCallback(fn($fn) => $fn());
        $t = new ProductDeleteTarget($repo, $resource, $relation, $stock, $create, $scope);

        $this->assertNotInstanceOf(RevertibleActionTargetInterface::class, $t);
        $this->assertSame(['Magento_Catalog::products'], $t->requiredPermissionsFor([]));
        $p = $t->prepare(['sku' => 'OLD']);
        $this->assertStringContainsString('This cannot be undone', implode(' ', $p['payload']['what_happens']));
        $this->assertStringContainsString('child of 1 other product', implode(' ', $p['warnings']));
        $this->assertStringContainsString('It is enabled', implode(' ', $p['warnings']));
        $this->assertSame(3.0, $p['payload']['snapshot']['qty']);

        $this->products['OLD']['updated_at'] = '2026-12-14 11:00:00';
        try {
            $t->execute($p['payload']);
            $this->fail('changed product deleted');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('changed after the deletion was proposed', $e->getMessage());
        }
        $this->assertSame([], $this->deleted);
        $this->products['OLD']['updated_at'] = '2026-01-01 00:00:00';
        $t->execute($p['payload']);
        $this->assertSame(['OLD'], $this->deleted);
    }
}
