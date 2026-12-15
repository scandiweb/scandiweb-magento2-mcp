<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Tool\Report;

use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Acl\RoleScope;
use Scandiweb\Mcp\Model\Acl\ScopeRules;
use Scandiweb\Mcp\Model\Clock;
use Scandiweb\Mcp\Model\Inventory\Msi;
use Scandiweb\Mcp\Model\Inventory\StockData;
use Scandiweb\Mcp\Model\Promo\Promo;
use Scandiweb\Mcp\Model\Report\SalesReport;
use Scandiweb\Mcp\Tool\Health\Overview as HealthOverview;
use Scandiweb\Mcp\Tool\Inventory\LowStock;
use Scandiweb\Mcp\Tool\Report\CouponUsage;
use Scandiweb\Mcp\Tool\Report\StoreOverview;
use Scandiweb\Mcp\Tool\Sales\OrdersAttention;

class ReportToolsTest extends TestCase
{
    /** @var array<int, array{0: string, 1: mixed}> where() calls of every select built */
    private array $wheres = [];

    private function select(): Select
    {
        $select = $this->createMock(Select::class);
        foreach (['from', 'join', 'joinLeft', 'group', 'order', 'limit', 'columns', 'reset', 'distinct'] as $m) {
            $select->method($m)->willReturnSelf();
        }
        $select->method('where')->willReturnCallback(function ($cond, $value = null) use ($select) {
            $this->wheres[] = [$cond, $value];
            return $select;
        });
        return $select;
    }

    private function scope(?RoleScope $role = null): AdminScope
    {
        $scope = $this->createMock(AdminScope::class);
        $scope->method('current')->willReturn($role ?? RoleScope::all());
        return $scope;
    }

    public function testCouponUsageFiltersByRuleInSqlBeforeTheLimit(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(fn() => $this->select());
        $connection->method('fetchAll')->willReturn([['code' => 'XMAS', 'rule_name' => 'Xmas', 'currency' => 'EUR', 'orders' => 1, 'discount' => 5, 'revenue' => 50]]);
        $connection->method('fetchPairs')->willReturn(['XMAS' => 7]);
        $report = $this->createMock(SalesReport::class);
        $report->method('connection')->willReturn($connection);
        $report->method('table')->willReturnArgument(0);
        $report->method('orders')->willReturnCallback(fn() => $this->select());
        $report->method('period')->willReturn([]);
        $promo = $this->createMock(Promo::class);
        $promo->method('hasCartRules')->willReturn(true);

        $out = (new CouponUsage($report, $promo))->invoke(['by' => 'coupon', 'rule_id' => 7, 'limit' => 1])->payload();
        $this->assertSame('XMAS', $out['coupons'][0]['code']);
        $this->assertContains(['rule_id = ?', 7], $this->wheres);
        $this->assertContains('so.coupon_code IN ?', array_column($this->wheres, 0));
    }

    public function testStockSoldCountsPerProductUnderTheCatalogSku(): void
    {
        $select = $this->createMock(Select::class);
        foreach (['from', 'group', 'where'] as $m) {
            $select->method($m)->willReturnSelf();
        }
        $joins = [];
        $select->method('join')->willReturnCallback(function ($name, $cond, $cols = []) use (&$joins, $select) {
            $joins[key($name)] = [$cond, $cols];
            return $select;
        });
        $select->expects($this->once())->method('group')->with('sp.entity_id')->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $data = new StockData($resource, $this->createMock(MetadataPool::class), $this->createMock(EavConfig::class),
            $this->createMock(StockConfigurationInterface::class), $this->createMock(Msi::class));

        $data->soldSelect('2026-12-01 00:00:00', false, 'MUG');
        $this->assertSame(['sp.entity_id = soi.product_id', ['sku' => 'sp.sku']], $joins['sp']);
    }

    public function testStoreOverviewPassesTheStoreFilterToAttentionAndStock(): void
    {
        $report = $this->createMock(SalesReport::class);
        $report->method('storeIds')->willReturn([3, 4]);
        $report->method('period')->willReturn([]);
        $report->method('totals')->willReturn([]);
        $report->method('scopeLabel')->willReturn([['store_id' => 3, 'code' => 'en', 'website_id' => 2], ['store_id' => 4, 'code' => 'fr', 'website_id' => 2]]);
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(true);
        $attention = $this->createMock(OrdersAttention::class);
        $attention->expects($this->once())->method('invoke')->with(['limit' => 1, 'store_ids' => [3, 4]])->willReturn(ToolOutcome::ok(['groups' => []]));
        $stock = $this->createMock(LowStock::class);
        $stock->method('isOffered')->willReturn(true);
        $stock->expects($this->once())->method('invoke')->with(['limit' => 1, 'website_id' => 2])->willReturn(ToolOutcome::ok(['groups' => []]));
        $health = $this->createMock(HealthOverview::class);
        $health->method('invoke')->willReturn(ToolOutcome::ok(['problems' => []]));

        $out = (new StoreOverview($report, $authorization, $attention, $stock, $health, $this->scope()))
            ->invoke(['website_id' => 2, 'top_products' => 0])->payload();
        $this->assertStringContainsString('Stock counts: enabled products of website 2', $out['note']);
        $this->assertStringContainsString('Health is store-wide.', $out['note']);
    }

    public function testLowStockRefusesAWebsiteOutsideTheRole(): void
    {
        $role = RoleScope::limited([1], [], [1 => ['website_id' => 1, 'group_id' => 1]], [1 => ['website_id' => 1, 'root_category_id' => 2]]);
        $tool = new LowStock($this->createMock(StockData::class), $this->createMock(Msi::class), $this->createMock(StockConfigurationInterface::class),
            $this->createMock(Clock::class), $this->scope($role), $this->createMock(ScopeRules::class), $this->createMock(StoreManagerInterface::class));
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Website 2 is outside');
        $tool->invoke(['website_id' => 2]);
    }
}
