<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Catalog;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type\Simple;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable\Product\Collection;
use Magento\Framework\DataObject;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Catalog\ConfigurableVariants;

class ConfigurableVariantsTest extends TestCase
{
    private array $calls = [];

    private function product(int $children, int $total): Product
    {
        $type = $this->createMock(Configurable::class);
        $type->method('getConfigurableAttributes')->willReturn([
            new DataObject(['label' => 'Colour', 'position' => 0, 'product_attribute' => new DataObject(['id' => 93, 'attribute_code' => 'color']),
                'options' => [['value_index' => 5, 'label' => 'Red'], ['value_index' => 6, 'label' => 'Blue']]]),
            new DataObject(['label' => 'Size', 'position' => 1, 'product_attribute' => new DataObject(['id' => 144, 'attribute_code' => 'size']),
                'options' => [['value_index' => 20, 'label' => 'M']]]),
        ]);
        $collection = $this->createMock(Collection::class);
        foreach (['setStoreId', 'addAttributeToSelect', 'setOrder', 'setPageSize', 'setCurPage'] as $m) {
            $collection->method($m)->willReturnCallback(function (...$args) use ($m, $collection) {
                $this->calls[$m] = $args;
                return $collection;
            });
        }
        $collection->method('getSize')->willReturn($total);
        $rows = [];
        for ($i = 1; $i <= $children; $i++) {
            $rows[] = new DataObject(['id' => 100 + $i, 'sku' => 'TEE-' . $i, 'color' => $i % 2 ? '5' : '6', 'size' => $i === 1 ? null : '20',
                'status' => $i === 2 ? 2 : 1, 'price' => $i === 3 ? null : '19.5']);
        }
        $collection->method('getIterator')->willReturn(new \ArrayIterator($rows));
        $type->method('getUsedProductCollection')->willReturn($collection);
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->onlyMethods(['getTypeInstance'])->getMock();
        $product->method('getTypeInstance')->willReturn($type);
        return $product;
    }

    public function testOptionsAndVariantsInTheGivenStore(): void
    {
        $out = (new ConfigurableVariants())->describe($this->product(3, 3), 2);
        $this->assertSame(['color', 'size'], array_column($out['configurable_options'], 'attribute_code'));
        $this->assertSame([['value_index' => 5, 'label' => 'Red'], ['value_index' => 6, 'label' => 'Blue']], $out['configurable_options'][0]['values']);
        $this->assertSame('Colour', $out['configurable_options'][0]['label']);
        $this->assertSame(2, $this->calls['setStoreId'][0]);
        $this->assertSame(['status', 'price', 'color', 'size'], $this->calls['addAttributeToSelect'][0]);
        $this->assertSame(['id' => 101, 'sku' => 'TEE-1', 'options' => ['color' => 'Red', 'size' => null], 'status' => 'enabled', 'price' => 19.5], $out['variants'][0]);
        $this->assertSame(['color' => 'Blue', 'size' => 'M'], $out['variants'][1]['options']);
        $this->assertSame('disabled', $out['variants'][1]['status']);
        $this->assertNull($out['variants'][2]['price']);
        $this->assertSame(3, $out['variants_total']);
        $this->assertFalse($out['variants_truncated']);
    }

    public function testVariantCountIsCapped(): void
    {
        $out = (new ConfigurableVariants())->describe($this->product(ConfigurableVariants::MAX_VARIANTS, 404), 0);
        $this->assertSame(ConfigurableVariants::MAX_VARIANTS, $this->calls['setPageSize'][0]);
        $this->assertCount(ConfigurableVariants::MAX_VARIANTS, $out['variants']);
        $this->assertSame(404, $out['variants_total']);
        $this->assertTrue($out['variants_truncated']);
    }

    public function testNotConfigurable(): void
    {
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->onlyMethods(['getTypeInstance'])->getMock();
        $product->method('getTypeInstance')->willReturn($this->createMock(Simple::class));
        $this->assertNull((new ConfigurableVariants())->describe($product, 0));
    }
}
