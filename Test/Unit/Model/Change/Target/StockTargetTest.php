<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\Target\StockTarget;
use Scandiweb\Mcp\Model\Inventory\Msi;

class StockTargetTest extends TestCase
{
    private function target(bool $msi = true, string $type = 'simple', bool $manageDefault = true, array $assigned = ['default', 'main']): StockTarget
    {
        $config = $this->createMock(StockConfigurationInterface::class);
        $config->method('isQty')->willReturnCallback(fn($t) => $t === 'simple');
        $config->method('getManageStock')->willReturn($manageDefault);
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->method('fetchRow')->willReturn(['entity_id' => 5, 'sku' => 'S1', 'type_id' => $type]);
        $resource = $this->createMock(ProductResource::class);
        $resource->method('getConnection')->willReturn($db);
        $m = $this->createMock(Msi::class);
        $m->method('isEnabled')->willReturn($msi);
        $m->method('defaultSourceCode')->willReturn('default');
        $m->method('sources')->willReturn($msi ? ['default' => [], 'main' => [], 'other' => []] : []);
        $m->method('sourceItems')->willReturn($msi ? array_fill_keys($assigned, new \stdClass()) : []);
        return new StockTarget($this->createMock(StockRegistryInterface::class), $config, $resource, $m);
    }

    public function testFieldsAndAclFollowMsi(): void
    {
        $this->assertSame(['qty', 'is_in_stock', 'manage_stock', 'main:qty', 'main:in_stock', 'other:qty', 'other:in_stock'], array_keys($this->target()->getFields()));
        $this->assertSame(['Magento_Catalog::products', StockTarget::MSI_ACL], $this->target()->requiredPermissionsForRef('S1'));
        $this->assertSame(['qty', 'is_in_stock', 'manage_stock'], array_keys($this->target(false)->getFields()));
        $this->assertSame(['Magento_Catalog::products'], $this->target(false)->requiredPermissionsForRef('S1'));
    }

    public function testInputMapsDefaultSourceAndOtherSources(): void
    {
        $changes = $this->target()->changesFromInput('S1', ['manage_stock' => 'yes', 'sources' => [
            ['source_code' => 'default', 'qty' => 4], ['source_code' => 'main', 'qty' => 7, 'in_stock' => true],
        ]]);
        $this->assertSame(['manage_stock' => 'yes', 'qty' => 4, 'main:qty' => 7, 'main:in_stock' => true], $changes);
    }

    public function testUnassignedSourceIsRefused(): void
    {
        $this->expectExceptionMessage('not assigned');
        $this->target()->changesFromInput('S1', ['sources' => [['source_code' => 'other', 'qty' => 1]]]);
    }

    public function testQtyOnConfigurableIsRefused(): void
    {
        $this->expectExceptionMessage('no quantity of its own');
        $this->target(true, 'configurable')->changesFromInput('S1', ['qty' => 3]);
    }

    public function testSourcesWithoutMsiAreRefused(): void
    {
        $this->expectExceptionMessage('no Multi-Source Inventory');
        $this->target(false)->changesFromInput('S1', ['sources' => [['source_code' => 'main', 'qty' => 1]]]);
    }

    public function testManageStockValues(): void
    {
        $t = $this->target();
        $this->assertSame('yes', $t->validateValue('manage_stock', true));
        $this->assertSame('config', $t->validateValue('manage_stock', null));
        $this->assertSame('no', $t->validateValue('manage_stock', 'NO'));
        $this->expectException(LocalizedException::class);
        $t->validateValue('manage_stock', 'maybe');
    }

    public function testWarnings(): void
    {
        $w = $this->target(true, 'simple', false)->check(
            ['qty' => 5.0, 'is_in_stock' => false, 'manage_stock' => 'config', 'main:qty' => -2.0, 'main:in_stock' => true],
            ['qty' => 5.0, 'main:qty' => -2.0]
        );
        $this->assertCount(3, $w);
        $this->assertStringContainsString('does not limit', $w[0]);
        $this->assertStringContainsString('marked out of stock', $w[1]);
        $this->assertStringContainsString('negative', $w[2]);
        $this->assertSame([], $this->target()->check(['qty' => 5.0, 'is_in_stock' => true, 'manage_stock' => 'yes'], ['qty' => 5.0]));
    }
}
