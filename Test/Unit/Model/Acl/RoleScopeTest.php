<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Acl;

use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Acl\RoleScope;

/**
 * Sample store: website 2 (uk, group 2, store 2), 3 (roi, group 3, store 3), 4 (catalogue, group 4, store 4);
 * groups 2 and 3 share root category 2, group 4 has its own root 40.
 */
class RoleScopeTest extends TestCase
{
    private const STORES = [2 => ['website_id' => 2, 'group_id' => 2], 3 => ['website_id' => 3, 'group_id' => 3], 4 => ['website_id' => 4, 'group_id' => 4]];
    private const GROUPS = [2 => ['website_id' => 2, 'root_category_id' => 2], 3 => ['website_id' => 3, 'root_category_id' => 2], 4 => ['website_id' => 4, 'root_category_id' => 40]];

    private static function websites(array $ids): RoleScope
    {
        return RoleScope::limited($ids, [], self::STORES, self::GROUPS);
    }

    public function testAllIsUnrestricted(): void
    {
        $all = RoleScope::all();
        $this->assertFalse($all->isRestricted());
        $this->assertTrue($all->hasStore(0));
        $this->assertTrue($all->hasExclusiveWebsites([2, 3]));
        $this->assertTrue($all->hasConfigScope('default', 0));
        $this->assertTrue($all->canSaveCategory('1/2'));
    }

    public function testDeniedHasNothing(): void
    {
        $denied = RoleScope::denied();
        $this->assertTrue($denied->isDenied());
        $this->assertTrue($denied->isRestricted());
        $this->assertFalse($denied->hasStore(2));
        $this->assertSame([-1], $denied->storeFilter());
    }

    public function testWebsiteLevelRoleGetsItsGroupsAndStores(): void
    {
        $uk = self::websites([2]);
        $this->assertTrue($uk->isWebsiteLevel());
        $this->assertSame([2], $uk->storeGroupIds());
        $this->assertSame([2], $uk->storeIds());
        $this->assertSame([2], $uk->relevantWebsiteIds());
        $this->assertTrue($uk->hasStore(2));
        $this->assertFalse($uk->hasStore(3));
        $this->assertFalse($uk->hasStore(0), 'All Store Views is never granted to a restricted role');
        $this->assertTrue($uk->hasWebsite(2, true));
        $this->assertFalse($uk->hasWebsite(3));
    }

    public function testStoreGroupOnlyRoleIsNotWebsiteLevel(): void
    {
        $group = RoleScope::limited([], [3], self::STORES, self::GROUPS);
        $this->assertFalse($group->isWebsiteLevel());
        $this->assertSame([3], $group->storeIds());
        $this->assertTrue($group->hasWebsite(3), 'relevant website');
        $this->assertFalse($group->hasWebsite(3, true), 'but not explicitly');
        $this->assertSame([], $group->allowedRootCategoryIds(), 'AdminGws gives categories only with website-level access');
        $this->assertFalse($group->hasConfigScope('websites', 3));
        $this->assertTrue($group->hasConfigScope('stores', 3));
    }

    public function testExclusiveAccessMeansEveryWebsiteIsGranted(): void
    {
        $uk = self::websites([2]);
        $this->assertTrue($uk->hasExclusiveWebsites([2]));
        $this->assertFalse($uk->hasExclusiveWebsites([2, 3]));
        $this->assertFalse($uk->hasExclusiveWebsites([]), 'no websites would mean all of them');
        $this->assertTrue($uk->hasAnyWebsite([2, 3]));
        $this->assertTrue($uk->hasExclusiveStores([2]));
        $this->assertFalse($uk->hasExclusiveStores([0]));
        $this->assertFalse($uk->hasExclusiveStores([2, 3]));
    }

    public function testSharedRootCategoryIsVisibleButNotExclusive(): void
    {
        $uk = self::websites([2]);
        $this->assertSame([2], $uk->allowedRootCategoryIds());
        $this->assertSame([], $uk->exclusiveRootCategoryIds(), 'ROI uses the same root');
        $this->assertTrue($uk->canSeeCategory('1/2/15'));
        $this->assertFalse($uk->canSeeCategory('1/40/7'));
        $this->assertTrue($uk->canSaveCategory('1/2/15'), 'below an allowed root');
        $this->assertFalse($uk->canSaveCategory('1/2'), 'the shared root itself');
        $this->assertFalse($uk->hasExclusiveCategory('1/2/15'));

        $catalogue = self::websites([4]);
        $this->assertSame([40], $catalogue->exclusiveRootCategoryIds());
        $this->assertTrue($catalogue->hasExclusiveCategory('1/40/7'));
        $this->assertTrue($catalogue->canSaveCategory('1/40'));
    }

    public function testConfigOnlyInOwnWebsitesAndStores(): void
    {
        $uk = self::websites([2]);
        $this->assertFalse($uk->hasConfigScope('default', 0));
        $this->assertTrue($uk->hasConfigScope('websites', 2));
        $this->assertFalse($uk->hasConfigScope('websites', 3));
        $this->assertTrue($uk->hasConfigScope('stores', 2));
        $this->assertFalse($uk->hasConfigScope('stores', 3));
    }

    public function testFiltersNeverEmpty(): void
    {
        $nothing = RoleScope::limited([], [], self::STORES, self::GROUPS);
        $this->assertSame([-1], $nothing->storeFilter());
        $this->assertSame([-1], $nothing->websiteFilter());
        $this->assertSame([2], self::websites([2])->storeFilter());
    }

    public function testUnknownGroupsAreIgnored(): void
    {
        $role = RoleScope::limited([], [99, 2], self::STORES, self::GROUPS);
        $this->assertSame([2], $role->storeGroupIds());
    }

    public function testAssertThrows(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('role scopes');
        self::websites([2])->assert(false);
    }
}
