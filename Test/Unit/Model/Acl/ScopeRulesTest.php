<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Acl;

use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Acl\ChangeScope;
use Scandiweb\Mcp\Model\Acl\RoleScope;
use Scandiweb\Mcp\Model\Acl\ScopeRules;
use Scandiweb\Mcp\Model\Promo\Promo;

class ScopeRulesTest extends TestCase
{
    private const STORES = [2 => ['website_id' => 2, 'group_id' => 2], 3 => ['website_id' => 3, 'group_id' => 3]];
    private const GROUPS = [2 => ['website_id' => 2, 'root_category_id' => 2], 3 => ['website_id' => 3, 'root_category_id' => 2]];

    /** product id => website ids */
    private array $productWebsites = [10 => [2], 11 => [2, 3], 12 => [3]];
    /** store id => website id */
    private array $storeWebsites = [2 => 2, 3 => 3];

    private function uk(): RoleScope
    {
        return RoleScope::limited([2], [], self::STORES, self::GROUPS);
    }

    private function rules(): ScopeRules
    {
        $attributes = [];
        foreach (['name' => 'store', 'price' => 'website', 'weight' => 'global', 'status' => 'website'] as $code => $kind) {
            $attribute = $this->createMock(Attribute::class);
            $attribute->method('isScopeGlobal')->willReturn($kind === 'global');
            $attribute->method('isScopeWebsite')->willReturn($kind === 'website');
            $attributes[$code] = $attribute;
        }
        $productResource = $this->createMock(ProductResource::class);
        $productResource->method('getAttribute')->willReturnCallback(fn($code) => $attributes[$code] ?? false);
        $rules = $this->getMockBuilder(ScopeRules::class)
            ->setConstructorArgs([
                $productResource,
                $this->createMock(\Magento\Catalog\Model\ResourceModel\Category::class),
                $this->createMock(\Magento\Cms\Model\ResourceModel\Page::class),
                $this->createMock(\Magento\Cms\Model\ResourceModel\Block::class),
                $this->createMock(\Magento\Store\Model\StoreManagerInterface::class),
                $this->createMock(\Scandiweb\Mcp\Model\Inventory\Msi::class),
            ])
            ->onlyMethods(['productWebsiteIds', 'storeWebsiteId', 'cmsStoreIds', 'categoryPath', 'productIdBySku', 'allowedSources'])
            ->getMock();
        $rules->method('productWebsiteIds')->willReturnCallback(fn(int $id) => $this->productWebsites[$id] ?? []);
        $rules->method('storeWebsiteId')->willReturnCallback(fn(int $id) => $this->storeWebsites[$id] ?? -1);
        $rules->method('cmsStoreIds')->willReturnCallback(fn(string $type, int $id) => [1 => [2], 2 => [0], 3 => [2, 3]][$id] ?? []);
        $rules->method('categoryPath')->willReturnCallback(fn(int $id) => [15 => '1/2/15', 2 => '1/2'][$id] ?? '1/99');
        $rules->method('productIdBySku')->willReturnCallback(fn(string $sku) => (int)substr($sku, 1));
        $rules->method('allowedSources')->willReturn(['default', 'eu_main']);
        return $rules;
    }

    private function refused(callable $fn, string $contains = ''): void
    {
        try {
            $fn();
            $this->fail('expected a role-scope refusal');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());
        }
    }

    public function testProductOnlyInOwnWebsiteCanBeChangedAnywhereIncludingDefaultScope(): void
    {
        $this->rules()->assertProductChange($this->uk(), 10, null, ['name', 'weight']);
        $this->rules()->assertProductChange($this->uk(), 10, 2, ['price']);
        $this->addToAssertionCount(2);
    }

    public function testSharedProductOnlyInOwnStoreViewAndNotGlobalAttributes(): void
    {
        $rules = $this->rules();
        $rules->assertProductChange($this->uk(), 11, 2, ['name', 'price', 'enabled']);
        $this->refused(fn() => $rules->assertProductChange($this->uk(), 11, null, ['name']), 'store_id');
        $this->refused(fn() => $rules->assertProductChange($this->uk(), 11, 2, ['weight']), 'global attribute');
        $this->refused(fn() => $rules->assertProductChange($this->uk(), 11, 3, ['name']), 'Store view 3');
    }

    public function testProductOfAnotherWebsiteIsRefused(): void
    {
        $this->refused(fn() => $this->rules()->assertProductChange($this->uk(), 12, 2, ['name']), 'not in any website');
    }

    public function testFullAdminIsNeverChecked(): void
    {
        $this->rules()->assertProductChange(RoleScope::all(), 12, null, ['weight']);
        $this->rules()->assertOrderAction(RoleScope::all(), 3);
        $this->rules()->assertRule(RoleScope::all(), [2, 3]);
        $this->addToAssertionCount(3);
    }

    public function testDeleteNeedsEveryWebsite(): void
    {
        $this->rules()->assertProductExclusive($this->uk(), 10, 'delete it');
        $this->refused(fn() => $this->rules()->assertProductExclusive($this->uk(), 11, 'delete it'), 'Cannot delete it');
    }

    public function testNewProductOnlyInOwnWebsites(): void
    {
        $this->rules()->assertNewProduct($this->uk(), [2], [15]);
        $this->refused(fn() => $this->rules()->assertNewProduct($this->uk(), [2, 3], []), 'only be assigned to your websites');
        $group = RoleScope::limited([], [2], self::STORES, self::GROUPS);
        $this->refused(fn() => $this->rules()->assertNewProduct($group, [2], []), 'no whole website');
    }

    public function testOrderActionsNeedTheOrdersWebsite(): void
    {
        $this->rules()->assertOrderAction($this->uk(), 2);
        $this->refused(fn() => $this->rules()->assertOrderAction($this->uk(), 3), 'store view your admin role cannot access');
        $group = RoleScope::limited([], [2], self::STORES, self::GROUPS);
        $this->refused(fn() => $this->rules()->assertOrderAction($group, 2), 'whole website');
    }

    public function testRulesNeedEveryWebsiteOfTheRule(): void
    {
        $this->rules()->assertRule($this->uk(), [2]);
        $this->refused(fn() => $this->rules()->assertRule($this->uk(), [2, 3]), 'rule websites: 2, 3');
        $this->refused(fn() => $this->rules()->assertRule($this->uk(), []), 'rule websites: none');
    }

    public function testCmsOnlyWhenEveryStoreViewIsTheRoles(): void
    {
        $rules = $this->rules();
        $rules->assertCms($this->uk(), 'page', 1);
        $this->refused(fn() => $rules->assertCms($this->uk(), 'page', 2), 'All Store Views');
        $this->refused(fn() => $rules->assertCms($this->uk(), 'block', 3));
        $this->assertTrue($rules->canSeeCms($this->uk(), 'page', 2), 'All Store Views content is readable');
        $this->assertTrue($rules->canSeeCms($this->uk(), 'page', 3));
        $this->assertFalse($rules->canSeeCms($this->uk(), 'page', 99));
        $rules->assertNewCms($this->uk(), [2]);
        $this->refused(fn() => $rules->assertNewCms($this->uk(), [0]), 'not to All Store Views');
    }

    public function testCategoryOnSharedRootOnlyPerStoreView(): void
    {
        $rules = $this->rules();
        $rules->assertCategoryChange($this->uk(), 15, 2, []);
        $this->refused(fn() => $rules->assertCategoryChange($this->uk(), 15, null, ['name']), 'store_id');
        $this->refused(fn() => $rules->assertCategoryChange($this->uk(), 2, 2, []), 'outside the root categories');
        $this->refused(fn() => $rules->assertCategoryExclusive($this->uk(), 15, 'add a subcategory'), 'shared with store groups');
    }

    public function testStockNeedsWebsiteLevelAndOwnSources(): void
    {
        $rules = $this->rules();
        $rules->assertStockChange($this->uk(), 10, ['qty', 'eu_main:qty']);
        $this->refused(fn() => $rules->assertStockChange($this->uk(), 10, ['ie_main:qty']), 'Source "ie_main"');
        $group = RoleScope::limited([], [2], self::STORES, self::GROUPS);
        $this->refused(fn() => $rules->assertStockChange($group, 10, ['qty']), 'no whole website');
    }

    public function testChangeScopeRoutesTypesAndRefusesUnknownOnes(): void
    {
        $promo = $this->createMock(Promo::class);
        $connection = $this->createMock(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $select = $this->createMock(\Magento\Framework\DB\Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturn('3');
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $changeScope = new ChangeScope($this->rules(), $promo, $resource);

        $changeScope->assert('product', $this->uk(), 'P10', 2, ['name' => 'x']);
        $changeScope->assert('config', $this->uk(), 'general/locale/code@websites:2', null, ['value' => 'en_GB']);
        $changeScope->assert('product', RoleScope::all(), 'P12', null, ['weight' => 1]);
        $this->refused(fn() => $changeScope->assert('config', $this->uk(), 'general/locale/code@default:0', null, []), 'not the default scope');
        $this->refused(fn() => $changeScope->assert('sales_order_action', $this->uk(), '000001', null, ['order_id' => 5]), 'cannot access');
        $this->refused(fn() => $changeScope->assert('api_call', $this->uk(), 'POST /V1/x', null, []), 'cannot make this kind of change (api_call)');
        $this->refused(fn() => $changeScope->assert('cache_flush', $this->uk(), 'all', null, []), 'cache_flush');
        $this->refused(fn() => $changeScope->assert('cms_page_create', $this->uk(), 'x', null, ['params' => ['stores' => [0]]]), 'All Store Views');
        $this->assertTrue($changeScope->supports('product'));
        $this->assertFalse($changeScope->supports('snowdog_menu'));
    }
}
