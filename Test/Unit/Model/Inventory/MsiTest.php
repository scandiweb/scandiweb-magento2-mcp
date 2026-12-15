<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Inventory;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Inventory\Msi;

class MsiTest extends TestCase
{
    private function msi(callable $moduleOn, callable $tableThere): Msi
    {
        $modules = $this->createMock(Manager::class);
        $modules->method('isEnabled')->willReturnCallback($moduleOn);
        $db = $this->createMock(AdapterInterface::class);
        $db->method('isTableExists')->willReturnCallback($tableThere);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        return new Msi($modules, $this->createMock(ObjectManagerInterface::class), $this->createMock(StoreManagerInterface::class), $resource);
    }

    public function testCompleteMsiIsEnabled(): void
    {
        $msi = $this->msi(fn() => true, fn() => true);
        $this->assertTrue($msi->isEnabled());
        $this->assertFalse($msi->isPartial());
    }

    public function testNoMsiModulesMeansClassicStockEvenIfTablesRemain(): void
    {
        $msi = $this->msi(fn() => false, fn() => true);
        $this->assertFalse($msi->isEnabled());
        $this->assertFalse($msi->isPartial());
    }

    public function testOneModuleOffIsPartialAndNamed(): void
    {
        $msi = $this->msi(fn($m) => $m !== 'Magento_InventoryLowQuantityNotification', fn() => true);
        $this->assertFalse($msi->isEnabled());
        $this->assertTrue($msi->isPartial());
        $this->assertStringContainsString('Magento_InventoryLowQuantityNotification', $msi->partialReason());
    }

    public function testMissingTableIsPartial(): void
    {
        $msi = $this->msi(fn() => true, fn($t) => $t !== 'inventory_reservation');
        $this->assertTrue($msi->isPartial());
        $this->assertStringContainsString('inventory_reservation', $msi->partialReason());
    }
}
