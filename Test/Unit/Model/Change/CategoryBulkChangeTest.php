<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change;

use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Catalog\Model\Attribute\ScopeOverriddenValue;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Acl\ChangeScope;
use Scandiweb\Mcp\Model\Acl\RoleScope;
use Scandiweb\Mcp\Model\Acl\ScopeRules;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\Target\BatchTarget;
use Scandiweb\Mcp\Model\Change\Target\CategoryRowTarget;
use Scandiweb\Mcp\Model\Change\Target\CategoryTarget;
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Clock;

class CategoryBulkChangeTest extends TestCase
{
    private ?\Scandiweb\Mcp\Model\Catalog\SingleStoreView $singleStore = null;
    private const PB = '<style>#html-body [data-pb-style=X1]{display:flex}</style><div data-content-type="row" data-element="main">'
        . '<div data-element="inner" data-pb-style="X1"><div data-content-type="text" data-element="main"><p>Hoodies</p></div></div></div>';

    /** category id => store id => field => value (store 0 = All Store Views) */
    private array $db = [
        10 => [0 => ['name' => 'Men', 'meta_title' => 'Men', 'description' => '<p>Men</p>', 'is_active' => 1, 'url_key' => 'men']],
        11 => [0 => ['name' => 'Women', 'meta_title' => 'Women', 'description' => self::PB, 'is_active' => 1], 2 => ['meta_title' => 'Women UK']],
        12 => [0 => ['name' => 'Kids', 'meta_title' => null, 'description' => null, 'is_active' => 1]],
    ];
    private FakeRepo $repo;
    private array $scopeCalls = [];
    private bool $rewriteHistory = true;
    /** save_rewrites_history of every All Store Views save that changed a url_key */
    private array $historyFlags = [];

    private function categoryTarget(): CategoryTarget
    {
        $factory = $this->createMock(CategoryInterfaceFactory::class);
        $factory->method('create')->willReturnCallback(function () {
            $c = $this->getMockBuilder(Category::class)->disableOriginalConstructor()
                ->onlyMethods(['setStoreId', 'cleanModelCache', 'reindex'])->getMock();
            $c->method('setStoreId')->willReturnCallback(fn($id) => $c->setData('store_id', $id));
            return $c;
        });
        $resource = $this->createMock(CategoryResource::class);
        $resource->method('load')->willReturnCallback(function ($c, $id) use ($resource) {
            $store = (int)$c->getData('store_id');
            if (isset($this->db[$id])) {
                $c->addData(($this->db[$id][$store] ?? []) + $this->db[$id][0] + ['level' => 2, 'row_id' => $id]);
                $c->setId($id);
            }
            return $resource;
        });
        $resource->method('save')->willReturnCallback(function ($c) use ($resource) {
            $id = $c->getId();
            $store = (int)$c->getData('store_id');
            $this->history[$id] = $c->getData('save_rewrites_history');
            if ($store === 0) {
                if ($c->hasData('save_rewrites_history')) {
                    $this->historyFlags[] = [$c->getData('url_key'), $c->getData('save_rewrites_history')];
                }
                foreach ($this->db[$id][0] as $field => $_) {
                    $this->db[$id][0][$field] = $c->getData($field);
                }
                return $resource;
            }
            // In a store view a resource save writes the values that differ from what the store view showed.
            $shown = ($this->db[$id][$store] ?? []) + $this->db[$id][0];
            $written = [];
            foreach ($shown as $field => $value) {
                if ($c->getData($field) !== $value) {
                    $written[$field] = $this->db[$id][$store][$field] = $c->getData($field);
                }
            }
            $this->storeSaves[] = [$id, $store, $written, $c->getData('save_rewrites_history')];
            return $resource;
        });
        $resource->method('saveAttribute')->willReturnCallback(function ($c, $field) use ($resource) {
            $this->db[$c->getId()][(int)$c->getData('store_id')][$field] = $c->getData($field);
            return $resource;
        });
        $codes = array_keys($this->categoryFields());
        $resource->method('getAttribute')->willReturnCallback(function ($code) use ($codes) {
            $attribute = $this->createMock(\Magento\Catalog\Model\ResourceModel\Eav\Attribute::class);
            $attribute->method('isStatic')->willReturn(false);
            $attribute->method('getId')->willReturn(array_search($code, $codes, true) + 1);
            return $attribute;
        });
        $resource->method('getLinkField')->willReturn('row_id');
        $connection = $this->createMock(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $resource->method('getConnection')->willReturn($connection);
        $connection->method('delete')->willReturnCallback(function ($table, $where) use ($codes) {
            $this->deleted[] = $where;
            unset($this->db[$where['row_id = ?']][$where['store_id = ?']][$codes[$where['attribute_id = ?'] - 1]]);
            return 1;
        });
        $scope = $this->createMock(CatalogScope::class);
        $scope->method('run')->willReturnCallback(fn($fn, $store = 0) => $fn());
        $scope->method('storeViewExists')->willReturn(true);
        $scope->method('storeViews')->willReturn([2 => 'uk_view', 3 => 'roi_view']);
        $overridden = $this->createMock(ScopeOverriddenValue::class);
        $overridden->method('containsValue')->willReturnCallback(
            fn($type, $c, $field, $store) => array_key_exists($field, $this->db[$c->getId()][$store] ?? [])
        );
        $config = $this->createMock(\Magento\Framework\App\Config\ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnCallback(fn($path) => $path === 'catalog/seo/save_rewrites_history' && $this->rewriteHistory);
        return new CategoryTarget($factory, $resource, $scope, $overridden, $config);
    }

    private array $deleted = [];
    private array $history = [];
    private array $storeSaves = [];

    private function categoryFields(): array
    {
        return ['name' => 1, 'is_active' => 1, 'include_in_menu' => 1, 'description' => 1, 'url_key' => 1, 'meta_title' => 1, 'meta_keywords' => 1, 'meta_description' => 1];
    }

    private function rowTarget(): CategoryRowTarget
    {
        $rules = $this->createMock(ScopeRules::class);
        $rules->method('assertCategoryChange')->willReturnCallback(function ($scope, $id, $store, $codes) {
            $this->scopeCalls[] = [$id, $store, $codes];
            if ($store === 3) {
                throw new LocalizedException(__('Store view 3 is outside the store views your admin role may access (role scopes).'));
            }
        });
        $scope = $this->createMock(CatalogScope::class);
        $scope->method('storeViews')->willReturn([2 => 'uk_view', 3 => 'roi_view']);
        return new CategoryRowTarget($this->categoryTarget(), $rules, $scope);
    }

    private function service(RoleScope $role): ChangeService
    {
        $this->repo ??= new FakeRepo($this->createMock(ResourceConnection::class));
        $auth = $this->createMock(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturn(true);
        $url = $this->createMock(BackendUrl::class);
        $url->method('getUrl')->willReturn('https://shop.test/x');
        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturn(1_800_000_000);
        $admin = $this->createMock(AdminScope::class);
        $admin->method('forAdmin')->willReturn($role);
        return new ChangeService($this->repo, new TargetPool([new BatchTarget($this->rowTarget(), 'category_bulk', 'Category', 'categories')]),
            $auth, $url, $clock, $this->createMock(LoggerInterface::class), $this->createMock(\Scandiweb\Mcp\Model\Telemetry\Policy::class),
            $admin, $this->createMock(ChangeScope::class), new \Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber(), $this->singleStore ?? new \Scandiweb\Mcp\Model\Catalog\SingleStoreView($this->createMock(\Magento\Store\Model\StoreManagerInterface::class)), $this->createMock(\Scandiweb\Mcp\Model\Tool\PiiMasker::class));
    }

    private function propose(array $rows, ?RoleScope $role = null): array
    {
        return $this->service($role ?? RoleScope::all())->proposeBatch(['admin_user_id' => 7, 'client_id' => 'c1'], 'catalog_category_bulk_update', 'category_bulk', null, $rows, 'seo');
    }

    public function testOneStoreViewRowsBecomeAllStoreViewsRows(): void
    {
        $sm = $this->createMock(\Magento\Store\Model\StoreManagerInterface::class);
        $sm->method('hasSingleStore')->willReturn(true);
        $this->singleStore = new \Scandiweb\Mcp\Model\Catalog\SingleStoreView($sm);
        $r = $this->propose([['ref' => '10@1', 'changes' => ['meta_title' => 'Men clothing']]]);
        $this->assertSame('10', end($this->repo->rows)['after_values']['rows'][0]['ref']);
        $this->assertStringContainsString('only one store view', $r['warnings'][0]);
        $this->service(RoleScope::all())->approve($r['change_id'], 1, 'admin');
        $this->assertSame('Men clothing', $this->db[10][0]['meta_title']);
    }

    public function testRefsCarryTheStoreView(): void
    {
        $this->assertSame('15', CategoryRowTarget::ref(15, 0));
        $this->assertSame('15@2', CategoryRowTarget::ref(15, 2));
        $this->assertSame([15, 2], CategoryRowTarget::parse('15@2'));
        $this->assertSame([15, 0], CategoryRowTarget::parse('15'));
        $this->expectException(LocalizedException::class);
        CategoryRowTarget::parse('15@x');
    }

    public function testRowsAcrossStoreViewsApplyAndRevertExactly(): void
    {
        $before = $this->db;
        $r = $this->propose([
            ['ref' => '10', 'changes' => ['meta_title' => 'Men clothing']],
            ['ref' => '10@2', 'changes' => ['meta_title' => 'Men UK', 'meta_description' => 'For him']],
            ['ref' => '11@2', 'changes' => ['meta_title' => '']],
            ['ref' => '12@3', 'changes' => ['meta_title' => 'Kids IE']],
            ['ref' => '12', 'changes' => ['meta_title' => null]],
        ]);
        $this->assertSame(4, $r['diff']['rows']);
        $this->assertSame(['count' => 1, 'refs' => ['12']], $r['skipped_unchanged']);
        $this->assertSame('Women (category #11) · store view uk_view', $r['diff']['first_rows'][2]['label']);
        $this->assertSame(['before' => null, 'after' => 'Men UK'], $r['diff']['first_rows'][1]['changes']['meta_title'], 'store 2 inherited before');

        $service = $this->service(RoleScope::all());
        $this->assertSame('applied', $service->approve($r['change_id'], 1, 'admin')['status']);
        $this->assertSame('Men clothing', $this->db[10][0]['meta_title']);
        $this->assertSame(['meta_title' => 'Men UK', 'meta_description' => 'For him'], $this->db[10][2]);
        $this->assertSame('Kids IE', $this->db[12][3]['meta_title']);
        $this->assertArrayNotHasKey('meta_title', $this->db[11][2], 'store 2 of #11 back to Use Default Value');
        $this->deleted = [];

        $this->assertSame('reverted', $service->revert($r['change_id'], 1)['status']);
        $this->assertSame('Men', $this->db[10][0]['meta_title']);
        $this->assertSame('Women UK', $this->db[11][2]['meta_title']);
        $this->assertSame([], $this->db[10][2], 'store values that did not exist before are removed again');
        $this->assertSame([], $this->db[12][3]);
        $this->assertCount(3, $this->deleted);
        $this->assertSame($before[11], $this->db[11]);
        $this->assertSame($before[10][0], $this->db[10][0]);
    }

    public function testUrlKeyChangeKeepsARedirectWhenTheStoreSettingIsOn(): void
    {
        $target = $this->categoryTarget();
        $target->apply('10', null, ['meta_title' => 'Men clothing']);
        $this->assertNull($this->history[10]);
        $target->apply('10', null, ['url_key' => 'men-clothing']);
        $this->assertTrue($this->history[10]);
    }

    public function testUrlKeyInAStoreViewIsSavedAloneThroughAResourceSave(): void
    {
        $this->db[10][0]['url_key'] = 'men';
        $target = $this->categoryTarget();
        $target->apply('10', 2, ['meta_title' => 'Men UK', 'url_key' => 'men-uk']);
        $this->assertSame(['meta_title' => 'Men UK', 'url_key' => 'men-uk'], $this->db[10][2]);
        $this->assertSame([[10, 2, ['url_key' => 'men-uk'], true]], $this->storeSaves, 'only the URL key, with the redirect setting');
        $this->assertSame('men', $this->db[10][0]['url_key'], 'All Store Views keeps its key');
        $this->assertSame([], $this->deleted);
    }

    public function testEmptyUrlKeyInAStoreViewSwitchesBackToTheDefault(): void
    {
        $this->db[11][0]['url_key'] = 'women';
        $this->db[11][2]['url_key'] = 'women-uk';
        $this->categoryTarget()->apply('11', 2, ['url_key' => '']);
        $this->assertSame([[11, 2, ['url_key' => 'women'], true]], $this->storeSaves, 'the store view gets the All Store Views key and URL first');
        $this->assertSame(['meta_title' => 'Women UK'], $this->db[11][2], 'then its own row is removed ("Use Default Value")');
        $this->assertSame([['attribute_id = ?' => 5, 'store_id = ?' => 2, 'row_id = ?' => 11]], $this->deleted);
        $this->assertSame('women', $this->db[11][0]['url_key']);
    }

    public function testStoreViewUrlKeyChangeAppliesAndRevertsExactly(): void
    {
        $this->db[11][0]['url_key'] = 'women';
        $this->db[11][2]['url_key'] = 'women-uk';
        $this->db[10][0]['url_key'] = 'men';
        $before = $this->db;
        $r = $this->propose([['ref' => '11@2', 'changes' => ['url_key' => '']], ['ref' => '10@2', 'changes' => ['url_key' => 'men-uk']]]);
        $service = $this->service(RoleScope::all());
        $this->assertSame('applied', $service->approve($r['change_id'], 1, 'admin')['status']);
        $this->assertArrayNotHasKey('url_key', $this->db[11][2]);
        $this->assertSame('men-uk', $this->db[10][2]['url_key']);
        $this->assertSame('reverted', $service->revert($r['change_id'], 1)['status']);
        $this->assertSame('women-uk', $this->db[11][2]['url_key']);
        $this->assertSame($before[11], $this->db[11]);
        $this->assertSame($before[10][0], $this->db[10][0]);
        $this->assertArrayNotHasKey('url_key', $this->db[10][2]);
    }

    public function testEmptyUrlKeyForAllStoreViewsIsRefused(): void
    {
        $this->db[10][0]['url_key'] = 'men';
        foreach (['', null] as $empty) {
            try {
                $this->categoryTarget()->apply('10', null, ['url_key' => $empty]);
                $this->fail('empty All Store Views url_key accepted');
            } catch (LocalizedException $e) {
                $this->assertSame('The URL key for All Store Views cannot be empty.', $e->getMessage());
            }
        }
        $this->assertSame('men', $this->db[10][0]['url_key']);
        $this->assertNull($this->history[10] ?? null, 'nothing saved');
    }

    public function testUrlKeyPattern(): void
    {
        $target = $this->categoryTarget();
        $this->assertSame('summer-sale-2', $target->validateValue('url_key', ' Summer-Sale-2 '));
        $this->assertSame('', $target->validateValue('url_key', ''), 'empty is "Use Default Value" in a store view');
        foreach (['blue_dress', 'summer-', '-summer', 'a--b', 'kids wear'] as $bad) {
            try {
                $target->validateValue('url_key', $bad);
                $this->fail(sprintf('url_key "%s" accepted', $bad));
            } catch (LocalizedException $e) {
                $this->assertStringContainsString('single "-"', $e->getMessage());
            }
        }
    }

    public function testAllStoreViewsUrlKeyChangeNamesStoreViewsWithTheirOwnKey(): void
    {
        $this->db[10][0]['url_key'] = 'men';
        $this->db[10][3] = ['url_key' => 'men-ie'];
        $target = $this->categoryTarget();
        $warnings = $target->advise('10', null, ['url_key' => 'men'], ['url_key' => 'men-clothing']);
        $this->assertCount(2, $warnings);
        $this->assertStringContainsString('will 301-redirect', $warnings[0]);
        $this->assertStringContainsString('roi_view (store_id 3)', $warnings[1]);
        $this->assertStringNotContainsString('uk_view', $warnings[1]);
        $storeView = $target->advise('10', 2, ['url_key' => null], ['url_key' => 'men-uk']);
        $this->assertCount(1, $storeView, 'own keys are not listed for a store view change');
        $this->assertStringContainsString('the All Store Views key becomes "men-uk" in this store view', $storeView[0]);
        $this->assertSame([], $target->advise('10', null, ['meta_title' => 'Men'], ['meta_title' => 'M']), 'not without url_key');
        $this->assertCount(1, $target->advise('11', null, ['url_key' => 'women'], ['url_key' => 'ladies']), 'no store view has its own key');
    }

    public function testConflictInOneStoreViewRowStopsTheApproval(): void
    {
        $id = $this->propose([['ref' => '10@2', 'changes' => ['meta_title' => 'Men UK']], ['ref' => '11', 'changes' => ['meta_title' => 'W']]])['change_id'];
        $this->db[10][2]['meta_title'] = 'edited in admin';
        try {
            $this->service(RoleScope::all())->approve($id, 1, 'admin');
            $this->fail('expected conflict');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('10@2 (meta_title)', $e->getMessage());
        }
        $this->assertSame('Women', $this->db[11][0]['meta_title']);
    }

    public function testRoleScopeIsCheckedPerRowWithItsStoreView(): void
    {
        $role = RoleScope::limited([2], [], [2 => ['website_id' => 2, 'group_id' => 2]], [2 => ['website_id' => 2, 'root_category_id' => 2]]);
        try {
            $this->propose([['ref' => '10@2', 'changes' => ['meta_title' => 'a']], ['ref' => '11@3', 'changes' => ['meta_title' => 'b']]], $role);
            $this->fail('expected refusal');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('11@3: Store view 3 is outside', $e->getMessage());
        }
        $this->assertSame([[10, 2, ['meta_title']], [11, 3, ['meta_title']]], $this->scopeCalls);
    }

    public function testPageBuilderWarningInChatAndOnTheReviewPage(): void
    {
        $r = $this->propose([
            ['ref' => '11', 'changes' => ['description' => 'Plain text now']],
            ['ref' => '11@2', 'changes' => ['description' => '<p>UK text</p>']],
            ['ref' => '10', 'changes' => ['description' => '<p>x</p><script>alert(1)</script>']],
        ]);
        $all = implode("\n", $r['warnings']);
        $this->assertStringContainsString('11: description: plain text replaces Page Builder content', $all);
        $this->assertStringContainsString('11@2: description: HTML without Page Builder markup replaces the Page Builder content this store view now shows from All Store Views', $all);
        $this->assertStringContainsString('10: description adds a <script> tag', $all);
        $review = $this->service(RoleScope::all())->reviewWarnings($this->repo->get($r['change_id']));
        $this->assertCount(2, $review);
        $this->assertStringStartsWith('Women (category #11) · All Store Views: description: plain text', $review[0]);
    }

    public function testUrlKeyChangeFollowsRewriteHistoryConfigOnApplyAndRevert(): void
    {
        $r = $this->propose([['ref' => '10', 'changes' => ['url_key' => 'mens-clothing']]]);
        $this->assertStringContainsString('10: URL key "men" becomes "mens-clothing": the old category URL (and its product URLs) will 301-redirect', implode("\n", $r['warnings']));
        $service = $this->service(RoleScope::all());
        $service->approve($r['change_id'], 1, 'admin');
        $service->revert($r['change_id'], 1);
        $this->assertSame([['mens-clothing', true], ['men', true]], $this->historyFlags);
        $this->assertSame('men', $this->db[10][0]['url_key']);

        $this->rewriteHistory = false;
        $this->historyFlags = [];
        $r = $this->propose([['ref' => '10', 'changes' => ['url_key' => 'mens-clothing', 'meta_title' => 'M']]]);
        $this->assertStringContainsString('will NOT redirect', implode("\n", $r['warnings']));
        $this->service(RoleScope::all())->approve($r['change_id'], 1, 'admin');
        $this->assertSame([['mens-clothing', false]], $this->historyFlags);
    }

    public function testNoRewriteFlagWithoutUrlKey(): void
    {
        $r = $this->propose([['ref' => '10', 'changes' => ['meta_title' => 'Men clothing']]]);
        $this->assertArrayNotHasKey('warnings', $r);
        $this->service(RoleScope::all())->approve($r['change_id'], 1, 'admin');
        $this->assertSame([], $this->historyFlags);
    }
}
