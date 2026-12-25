<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Grid;

use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Acl\RoleScope;
use Scandiweb\Mcp\Model\Grid\GridScope;

class GridScopeTest extends TestCase
{
    private const TABLES = [
        'sales_order_grid' => ['entity_id' => 'int', 'store_id' => 'smallint'],
        'customer_grid_flat' => ['entity_id' => 'int', 'website_id' => 'smallint', 'store_id' => 'smallint'],
        'rules' => ['rule_id' => 'int', 'stores' => 'varchar'],
        'cms_page' => ['page_id' => 'int', 'row_id' => 'int'],
        'cms_page_store' => ['row_id' => 'int', 'store_id' => 'smallint'],
        'pre_catalog_product_entity' => ['entity_id' => 'int', 'sku' => 'varchar'],
        'cron_schedule' => ['schedule_id' => 'int', 'job_code' => 'varchar'],
    ];

    private array $where = [];
    private bool $loaded = false;

    private function scope(string $grid = 'x', bool $all = false): GridScope
    {
        $scope = new GridScope();
        $scope->set($all ? RoleScope::all() : RoleScope::limited([2], [], [2 => ['website_id' => 2, 'group_id' => 2], 3 => ['website_id' => 3, 'group_id' => 3]],
            [2 => ['website_id' => 2, 'root_category_id' => 2], 3 => ['website_id' => 3, 'root_category_id' => 2]]));
        $scope->open($grid);
        return $scope;
    }

    private function collection(string $table): AbstractDb
    {
        $connection = $this->createMock(Mysql::class);
        $connection->method('isTableExists')->willReturnCallback(static fn($name) => isset(self::TABLES[$name]));
        $connection->method('describeTable')->willReturnCallback(static fn($name) => array_map(static fn($t) => ['DATA_TYPE' => $t], self::TABLES[$name]));
        $connection->method('quoteIdentifier')->willReturnArgument(0);
        $select = $this->createMock(Select::class);
        $select->method('getPart')->willReturnCallback(fn($part) => match ($part) {
            Select::FROM => ['main_table' => ['joinType' => Select::FROM, 'tableName' => $table], 'j' => ['joinType' => 'left join', 'tableName' => 'store']],
            Select::WHERE => $this->where,
            default => [],
        });
        $select->method('where')->willReturnCallback(function ($condition) use ($select) {
            $this->where[] = ($this->where ? 'AND ' : '') . '(' . $condition . ')';
            return $select;
        });
        $collection = $this->createMock(AbstractDb::class);
        $collection->method('getConnection')->willReturn($connection);
        $collection->method('getSelect')->willReturn($select);
        $collection->method('isLoaded')->willReturnCallback(fn() => $this->loaded);
        return $collection;
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function tables(): array
    {
        return [
            'store column' => ['sales_order_grid', '((main_table.store_id IN (0, 2)))'],
            'website column, store may be empty' => ['customer_grid_flat', '((main_table.website_id IN (0, 2)) AND (main_table.store_id IN (0, 2) OR main_table.store_id IS NULL))'],
            'list in a text column' => ['rules', "((FIND_IN_SET('0', REPLACE(main_table.stores, ' ', '')) OR FIND_IN_SET('2', REPLACE(main_table.stores, ' ', ''))))"],
            'link table' => ['cms_page', '(EXISTS (SELECT 1 FROM cms_page_store AS mcp_scope WHERE mcp_scope.row_id = main_table.row_id AND mcp_scope.store_id IN (0, 2)))'],
            'products, with a table prefix' => ['pre_catalog_product_entity', '(EXISTS (SELECT 1 FROM pre_catalog_product_website AS mcp_scope WHERE mcp_scope.product_id = main_table.entity_id AND mcp_scope.website_id IN (0, 2)))'],
        ];
    }

    /** @dataProvider tables */
    public function testRowsAreLimitedInTheQuery(string $table, string $where): void
    {
        $scope = $this->scope();
        $collection = $this->collection($table);
        $scope->limit($collection);
        $scope->limit($collection);
        $this->assertSame([$where], $this->where, 'added once');
        $this->loaded = true;
        $scope->assertLimited();
    }

    public function testTableWithoutWebsiteIsRefused(): void
    {
        $this->expectExceptionMessage('does not say which website');
        $this->scope()->limit($this->collection('cron_schedule'));
    }

    public function testRowsReadBeforeTheLimitAreRefused(): void
    {
        $this->loaded = true;
        $this->expectException(LocalizedException::class);
        $this->scope()->limit($this->collection('sales_order_grid'));
    }

    public function testRowsThatDidNotComeFromTheLimitedQueryAreRefused(): void
    {
        $scope = $this->scope();
        $scope->limit($this->collection('sales_order_grid'));
        $this->expectExceptionMessage('does not say which website');
        $scope->assertLimited();
    }

    public function testConditionRemovedOrBypassedIsRefused(): void
    {
        foreach ([static fn(array $w) => [], static fn(array $w) => [...$w, 'OR (sku LIKE 1)']] as $tamper) {
            $this->where = [];
            $this->loaded = false;
            $scope = $this->scope();
            $scope->limit($this->collection('sales_order_grid'));
            $this->loaded = true;
            $this->where = $tamper($this->where);
            try {
                $scope->assertLimited();
                $this->fail('unlimited rows accepted');
            } catch (LocalizedException $e) {
                $this->assertStringContainsString('cannot be limited', $e->getMessage());
            }
        }
    }

    public function testFullAdminAndSharedGridsAreLeftAlone(): void
    {
        foreach ([$this->scope('x', true), $this->scope('customer_group_listing')] as $scope) {
            $scope->limit($this->collection('cron_schedule'));
            $scope->assertLimited();
            $this->assertSame([], $this->where);
        }
    }

    public function testFilterChoicesOfOtherWebsitesAreLeftOut(): void
    {
        $this->assertSame([0 => 'All', 2 => 'UK'], $this->scope()->options('store_id', [0 => 'All', 2 => 'UK', 3 => 'ROI']));
        $this->assertSame([1 => 'a', 3 => 'b'], $this->scope()->options('status', [1 => 'a', 3 => 'b']));
    }
}
