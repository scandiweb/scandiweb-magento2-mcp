<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Action;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Catalog\ProductPageCache;
use Scandiweb\Mcp\Model\Change\Target\CategoryTarget;
use Scandiweb\Mcp\Model\Change\Target\ProductAttributeRules;
use Scandiweb\Mcp\Model\Change\Target\ProductTarget;
use Scandiweb\Mcp\Model\Config;

class ProductTargetCheckTest extends TestCase
{
    private ?\Scandiweb\Mcp\Model\Catalog\ProductIndex $productIndex = null;
    private ProductRepositoryInterface $repository;
    private Action $action;
    private ProductResource $resource;
    private ProductPageCache $pageCache;
    /** @var Product[] edit-mode products loaded to save a URL key */
    private array $saved = [];
    private array $cleaned = [];
    private array $updates = [];

    private function target(): ProductTarget
    {
        $this->repository = $this->createMock(ProductRepositoryInterface::class);
        $this->repository->method('get')->willReturnCallback(function ($sku, $edit, $store) {
            $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->onlyMethods(['getSku'])->getMock();
            $product->method('getSku')->willReturn($sku);
            $product->setData(['entity_id' => ['A' => 5, 'B' => 6, 'C' => 7][$sku], 'sku' => $sku, 'store_id' => $store, 'edit' => $edit]);
            return $product;
        });
        $this->action = $this->createMock(Action::class);
        $this->action->method('updateAttributes')->willReturnCallback(function ($ids, $data, $store) {
            $this->updates[] = [$ids, $data, $store];
            return $this->action;
        });
        $this->resource = $this->createMock(ProductResource::class);
        $this->resource->method('save')->willReturnCallback(function ($product) {
            $this->saved[] = $product;
            return $this->resource;
        });
        $this->resource->method('getProductsIdsBySkus')->willReturn(['A' => 5, 'B' => 6, 'C' => 7]);
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('isSetFlag')->with(CategoryTarget::SAVE_REWRITES_HISTORY)->willReturn(true);
        $scope = $this->createMock(CatalogScope::class);
        $scope->method('run')->willReturnCallback(fn($fn, $store = 0) => $fn());
        $this->pageCache = $this->createMock(ProductPageCache::class);
        $this->pageCache->method('clean')->willReturnCallback(function ($ids) {
            $this->cleaned[] = $ids;
        });
        return new ProductTarget(
            $this->repository,
            $this->action,
            $this->rules ?? $this->createMock(ProductAttributeRules::class),
            $this->cfg ?? $this->createMock(Config::class),
            $this->resource,
            $config,
            $scope,
            $this->pageCache,
            $this->productIndex ??= $this->createMock(\Scandiweb\Mcp\Model\Catalog\ProductIndex::class),
            $this->attributeCollectionFactory(),
            $this->taxClasses()
        );
    }

    private ?ProductAttributeRules $rules = null;
    private ?Config $cfg = null;

    public function testStoreAttributesAreAcceptedAndTheRestSkippedWithAReason(): void
    {
        $this->storeAttributeCodes = ['gender', 'hero_layout'];
        $this->rules = $this->createMock(ProductAttributeRules::class);
        $this->rules->method('resolve')->willReturnMap([
            ['gender', ['kind' => 'option', 'options' => ['5' => 'Women']]],
            ['hero_layout', 'system/design attribute'],
            ['nope', 'no such product attribute'],
        ]);
        $this->cfg = $this->createMock(Config::class);
        $this->cfg->method('isAllProductAttributesAllowed')->willReturn(true);
        $this->cfg->method('getExtraProductAttributes')->willReturn([]);
        $target = $this->target();
        $this->assertSame('option', $target->getFields()['gender']);
        $this->assertArrayNotHasKey('gender', $target->schemaFields(), 'the schema stays short');
        [$kept, $skipped] = \Scandiweb\Mcp\Tool\Change\ProductUpdate::splitChanges($target, ['gender' => 'Women', 'hero_layout' => 'x', 'nope' => 1, 'name' => 'A']);
        $this->assertSame(['gender' => 'Women', 'name' => 'A'], $kept);
        $this->assertSame(['hero_layout' => 'system/design attribute', 'nope' => 'no such product attribute'], $skipped);
        $this->assertSame('5', $target->validateValue('gender', 'women'));
    }

    private function taxClasses(): \Magento\Tax\Model\TaxClass\Source\Product
    {
        $source = $this->createMock(\Magento\Tax\Model\TaxClass\Source\Product::class);
        $source->method('getAllOptions')->willReturn([['value' => '0', 'label' => 'None'], ['value' => '2', 'label' => 'Taxable Goods']]);
        return $source;
    }

    public function testWeightNewDatesAndTaxClassByName(): void
    {
        $target = $this->target();
        $this->assertSame('2', $target->validateValue('tax_class_id', 'taxable goods'));
        $this->assertSame('0', $target->validateValue('tax_class_id', 0));
        $target->apply('A', null, ['weight' => 1.5, 'news_from_date' => '2026-12-20', 'tax_class_id' => '0']);
        $this->assertSame([[[5], ['weight' => 1.5, 'news_from_date' => '2026-12-20', 'tax_class_id' => '0'], 0]], $this->updates);
        $this->expectException(LocalizedException::class);
        $target->validateValue('tax_class_id', 'Luxury');
    }

    /** @var string[] user-defined attribute codes the fake store has */
    private array $storeAttributeCodes = [];

    private function attributeCollectionFactory(): \Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory
    {
        $collection = $this->getMockBuilder(\Magento\Catalog\Model\ResourceModel\Product\Attribute\Collection::class)
            ->disableOriginalConstructor()->onlyMethods(['addFieldToFilter', 'getIterator'])->getMock();
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('getIterator')->willReturnCallback(fn() => new \ArrayIterator(array_map(
            fn($code) => new \Magento\Framework\DataObject(['attribute_code' => $code]), $this->storeAttributeCodes)));
        $factory = $this->createMock(\Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory::class);
        $factory->method('create')->willReturn($collection);
        return $factory;
    }

    public function testSpecialPriceNotBelowPriceWarns(): void
    {
        $w = $this->target()->check(['price' => 5.09, 'special_price' => 6.0], ['special_price' => 6.0]);
        $this->assertCount(1, $w);
        $this->assertStringContainsString('not lower', $w[0]);
    }

    public function testLowerSpecialPriceIsQuiet(): void
    {
        $this->assertSame([], $this->target()->check(
            ['price' => 5.09, 'special_price' => 4.5, 'special_from_date' => '2099-01-01', 'special_to_date' => '2099-01-31'],
            ['special_price' => 4.5, 'special_from_date' => '2099-01-01', 'special_to_date' => '2099-01-31']
        ));
    }

    public function testEndBeforeStartIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        $this->target()->check(['special_from_date' => '2099-02-01', 'special_to_date' => '2099-01-31'], ['special_to_date' => '2099-01-31']);
    }

    public function testZeroPriceAndPastEndWarn(): void
    {
        $w = $this->target()->check(['price' => 0.0, 'special_to_date' => '2000-01-01'], ['price' => 0.0, 'special_to_date' => '2000-01-01']);
        $this->assertCount(2, $w);
    }

    public function testUrlKeyIsNormalisedAndChecked(): void
    {
        $target = $this->target();
        $this->assertSame('blue-dress', $target->validateValue('url_key', ' Blue-Dress '));
        $this->assertSame('a1-b2', $target->validateValue('url_key', 'a1-b2'));
        foreach (['blue dress/2', 'blue_dress', 'summer-', '-summer', 'a--b', '', '   ', null] as $bad) {
            try {
                $target->validateValue('url_key', $bad);
                $this->fail(sprintf('url_key %s accepted', var_export($bad, true)));
            } catch (LocalizedException $e) {
                $this->assertStringContainsString('single "-"', $e->getMessage());
                $this->assertStringContainsString('cannot be empty', $e->getMessage());
            }
        }
    }

    /**
     * url_rewrite rows the fake connection answers from: the query is read back from the select's where() calls.
     *
     * @param array[] $rewrites rows with request_path, entity_type, entity_id, redirect_type
     */
    private function urlRewrites(array $rewrites, array &$wheres): void
    {
        $this->resource->method('getTable')->willReturnArgument(0);
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnCallback(function ($table) use ($select, &$wheres) {
            $wheres['from'] = $table;
            return $select;
        });
        $select->method('limit')->willReturnSelf();
        $select->method('where')->willReturnCallback(function ($cond, $value = null) use ($select, &$wheres) {
            $wheres[$cond] = $value;
            return $select;
        });
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(function () use ($select, &$wheres) {
            $wheres = [];
            return $select;
        });
        $connection->method('quoteInto')->willReturnCallback(fn($text, $value) => str_replace('?', "'" . $value . "'", $text));
        $connection->method('fetchOne')->willReturnCallback(function () use ($rewrites, &$wheres) {
            preg_match("/^request_path = '([^']*)' OR request_path LIKE '([^']*)\\.%'$/", (string)array_key_first(array_diff_key($wheres, ['from' => 1])), $m);
            $this->assertNotEmpty($m, 'request_path condition');
            $this->assertSame($m[1], $m[2]);
            $this->assertSame(0, $wheres['redirect_type = ?'] ?? null);
            $own = $wheres["NOT (entity_type = 'product' AND entity_id = ?)"] ?? null;
            foreach ($rewrites as $i => $row) {
                $path = $row['request_path'];
                if (($path === $m[1] || str_starts_with($path, $m[1] . '.')) && $row['redirect_type'] === 0
                    && !($own !== null && $row['entity_type'] === 'product' && $row['entity_id'] === $own)) {
                    return (string)($i + 1);
                }
            }
            return false;
        });
        $this->resource->method('getConnection')->willReturn($connection);
    }

    public function testUrlKeyTakenByAnotherProductOrCategoryUrlIsRefused(): void
    {
        $target = $this->target();
        $wheres = [];
        $this->urlRewrites([
            ['request_path' => 'blue-dress.html', 'entity_type' => 'product', 'entity_id' => 5, 'redirect_type' => 0],
            ['request_path' => 'red-dress.html', 'entity_type' => 'product', 'entity_id' => 6, 'redirect_type' => 0],
            ['request_path' => 'women', 'entity_type' => 'category', 'entity_id' => 11, 'redirect_type' => 0],
            ['request_path' => 'old-dress.html', 'entity_type' => 'product', 'entity_id' => 6, 'redirect_type' => 301],
            ['request_path' => 'women/blue-dress-xl.html', 'entity_type' => 'product', 'entity_id' => 7, 'redirect_type' => 0],
            ['request_path' => 'blue-dress-xl.html', 'entity_type' => 'product', 'entity_id' => 7, 'redirect_type' => 0],
        ], $wheres);

        $target->load('A', null);
        $this->assertSame([], $target->check(['url_key' => 'blue-dress'], ['url_key' => 'blue-dress']), "the product's own URL does not count");
        $this->assertSame('url_rewrite', $wheres['from']);
        $this->assertSame(5, $wheres["NOT (entity_type = 'product' AND entity_id = ?)"]);
        $this->assertSame([], $target->check(['url_key' => 'old-dress'], ['url_key' => 'old-dress']), 'a 301 redirect is not a live URL');
        $this->assertSame([], $target->check(['url_key' => 'blue'], ['url_key' => 'blue']), 'a longer key that only starts with it');

        foreach (['red-dress' => 'A', 'women' => 'A', 'blue-dress' => 'B'] as $key => $sku) {
            $target->load($sku, null);
            try {
                $target->check(['url_key' => $key], ['url_key' => $key]);
                $this->fail(sprintf('url_key %s of another entity accepted for %s', $key, $sku));
            } catch (LocalizedException $e) {
                $this->assertSame(sprintf('Another product or category already uses the URL "%s".', $key), $e->getMessage());
            }
        }
    }

    public function testUrlKeyCheckWithoutALoadedProductCountsEveryUrl(): void
    {
        $target = $this->target();
        $wheres = [];
        $this->urlRewrites([['request_path' => 'blue-dress.html', 'entity_type' => 'product', 'entity_id' => 5, 'redirect_type' => 0]], $wheres);
        $this->expectExceptionMessage('Another product or category already uses the URL "blue-dress".');
        try {
            $target->check(['url_key' => 'blue-dress'], ['url_key' => 'blue-dress']);
        } finally {
            $this->assertArrayNotHasKey("NOT (entity_type = 'product' AND entity_id = ?)", $wheres);
        }
    }

    public function testUrlKeyIsSavedInStoreZeroWithRedirectAndOtherValuesThroughUpdateAttributes(): void
    {
        $this->target()->apply('A', null, ['url_key' => 'new-a', 'name' => 'New A']);
        $this->assertCount(1, $this->saved);
        $product = $this->saved[0];
        $this->assertSame([0, true, 'new-a', true], [
            $product->getData('store_id'), $product->getData('edit'), $product->getData('url_key'), $product->getData('save_rewrites_history'),
        ]);
        $this->assertSame([[[5], ['name' => 'New A'], 0]], $this->updates);
        $this->assertSame([[5]], $this->cleaned);
    }

    public function testUrlKeyAloneNeedsNoAttributeUpdate(): void
    {
        $this->target()->apply('A', null, ['url_key' => 'new-a']);
        $this->assertCount(1, $this->saved);
        $this->assertSame([], $this->updates);
    }

    public function testUrlKeyInAStoreViewIsRefused(): void
    {
        $this->expectExceptionMessage('All Store Views');
        $this->target()->apply('A', 2, ['url_key' => 'new-a']);
    }

    public function testPageCacheIsCleanedAfterEveryAttributeUpdate(): void
    {
        $target = $this->target();
        $target->apply('A', 2, ['name' => 'A UK']);
        $this->assertSame([[[5], ['name' => 'A UK'], 2]], $this->updates);
        $this->assertSame([[5]], $this->cleaned);
    }

    public function testSavedProductsAreReindexedSoStockAndPriceShowAtOnce(): void
    {
        $this->productIndex = $this->createMock(\Scandiweb\Mcp\Model\Catalog\ProductIndex::class);
        $this->productIndex->expects($this->once())->method('refresh')->with([5]);
        $this->target()->apply('A', null, ['enabled' => true]);
    }

    public function testVisibilityByNameIsWrittenAsMagentoId(): void
    {
        $target = $this->target();
        $this->assertSame('catalog', $target->validateValue('visibility', 'catalog'));
        $target->apply('A', null, ['visibility' => 'catalog']);
        $this->assertSame([[[5], ['visibility' => 2], 0]], $this->updates);
        $this->expectException(LocalizedException::class);
        $target->validateValue('visibility', 'everywhere');
    }

    public function testPriceCannotBeRemovedButSpecialPriceCan(): void
    {
        $target = $this->target();
        $this->assertNull($target->validateValue('special_price', null));
        $target->apply('A', null, ['special_price' => null]);
        $this->assertSame([[[5], ['special_price' => null], 0]], $this->updates);
        $this->expectException(LocalizedException::class);
        $target->validateValue('price', null);
    }

    public function testBulkRowsWithUrlKeyGoThroughApply(): void
    {
        $this->target()->applyMany(['A' => ['price' => 9.0], 'B' => ['price' => 9.0, 'url_key' => 'new-b'], 'C' => ['price' => 9.0]], null);
        $this->assertCount(1, $this->saved);
        $this->assertSame('new-b', $this->saved[0]->getData('url_key'));
        $this->assertSame([[[6], ['price' => 9.0], 0], [[5, 7], ['price' => 9.0], 0]], $this->updates);
        $this->assertSame([[6], [5, 7]], $this->cleaned);
    }
}
