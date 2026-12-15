<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Tool\Catalog;

use Magento\Catalog\Api\CategoryManagementInterface;
use Magento\Catalog\Api\Data\CategoryTreeInterface;
use Magento\Catalog\Api\Data\ProductSearchResultsInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\ResourceModel\Category\Collection as CategoryCollection;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\DataObject;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Acl\RoleScope;
use Scandiweb\Mcp\Model\Acl\ScopeRules;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Tool\PriceContext;
use Scandiweb\Mcp\Tool\Catalog\CategoryTree;
use Scandiweb\Mcp\Tool\Catalog\ProductSearch;

class CatalogReadScopeTest extends TestCase
{
    private array $runIn = [];
    private array $described = [];

    private function search(RoleScope $role): ProductSearch
    {
        $criteria = $this->createMock(SearchCriteriaBuilder::class);
        foreach (['addFilter', 'setCurrentPage', 'setPageSize', 'addSortOrder'] as $m) {
            $criteria->method($m)->willReturnSelf();
        }
        $criteria->method('create')->willReturn(new SearchCriteria());
        $sort = $this->createMock(SortOrderBuilder::class);
        $sort->method('setField')->willReturnSelf();
        $sort->method('setDirection')->willReturnSelf();
        $sort->method('create')->willReturn(new SortOrder());
        $results = $this->createMock(ProductSearchResultsInterface::class);
        $results->method('getItems')->willReturn([]);
        $results->method('getTotalCount')->willReturn(0);
        $repository = $this->createMock(ProductRepositoryInterface::class);
        $repository->method('getList')->willReturn($results);
        $price = $this->createMock(PriceContext::class);
        $price->method('describe')->willReturnCallback(function ($id) {
            $this->described[] = $id;
            return ['price_from' => $id ? 'store view ' . $id : 'default scope'];
        });
        $admin = $this->createMock(AdminScope::class);
        $admin->method('current')->willReturn($role);
        $scope = $this->createMock(CatalogScope::class);
        $scope->method('storeViewExists')->willReturnCallback(fn($id) => in_array($id, [0, 2, 3], true));
        $scope->method('run')->willReturnCallback(function ($fn, $id = 0) {
            $this->runIn[] = $id;
            return $fn();
        });
        return new ProductSearch($criteria, $sort, $repository, $price, $admin, $scope);
    }

    public function testSearchReadsTheSameScopeAsProductGet(): void
    {
        $out = $this->search(RoleScope::all())->invoke(['name' => 'tee']);
        $this->assertSame('default scope', $out->payload()['pricing']['price_from'], 'no store_id = default scope, like catalog_product_get');
        $this->search(RoleScope::all())->invoke(['store_id' => 2]);
        $this->assertSame([0, 2], $this->runIn);
        $this->assertSame([0, 2], $this->described);
        $this->assertStringContainsString('No store view with id 9', (string)$this->search(RoleScope::all())->invoke(['store_id' => 9])->failureText());
    }

    public function testSearchStoreOutsideRoleRefused(): void
    {
        $role = RoleScope::limited([2], [], [2 => ['website_id' => 2, 'group_id' => 2], 3 => ['website_id' => 3, 'group_id' => 3]],
            [2 => ['website_id' => 2, 'root_category_id' => 2], 3 => ['website_id' => 3, 'root_category_id' => 2]]);
        $out = $this->search($role)->invoke(['store_id' => 3]);
        $this->assertStringContainsString('role scopes', (string)$out->failureText());
        $this->assertSame([], $this->runIn);
    }

    public function testCategoryTreeReturnsIncludeInMenu(): void
    {
        $leaf = $this->createMock(CategoryTreeInterface::class);
        $leaf->method('getId')->willReturn(5);
        $leaf->method('getLevel')->willReturn(2);
        $leaf->method('getChildrenData')->willReturn([]);
        $root = $this->createMock(CategoryTreeInterface::class);
        $root->method('getId')->willReturn(2);
        $root->method('getLevel')->willReturn(1);
        $root->method('getChildrenData')->willReturn([$leaf]);
        $management = $this->createMock(CategoryManagementInterface::class);
        $management->method('getTree')->willReturn($root);
        $admin = $this->createMock(AdminScope::class);
        $admin->method('current')->willReturn(RoleScope::all());
        $ids = null;
        $collection = $this->createMock(CategoryCollection::class);
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->method('addIdFilter')->willReturnCallback(function ($in) use (&$ids, $collection) {
            $ids = $in;
            return $collection;
        });
        $collection->method('getIterator')->willReturn(new \ArrayIterator([
            new DataObject(['id' => 2, 'include_in_menu' => '1']),
            new DataObject(['id' => 5, 'include_in_menu' => '0']),
        ]));
        $factory = $this->createMock(CategoryCollectionFactory::class);
        $factory->method('create')->willReturn($collection);
        $tree = (new CategoryTree($management, $admin, $this->createMock(ScopeRules::class), $factory))->invoke(['root_id' => 2])->payload()['tree'];
        $this->assertSame([2, 5], $ids);
        $this->assertTrue($tree['include_in_menu']);
        $this->assertFalse($tree['children'][0]['include_in_menu']);
    }
}
