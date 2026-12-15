<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Acl;

use Magento\Framework\Exception\LocalizedException;

/**
 * What one admin role may see and change in Adobe Commerce role scopes (Magento_AdminGws), with the same
 * meaning as Magento\AdminGws\Model\Role: explicit websites ("website level"), store groups, their store views,
 * and the websites those groups belong to ("relevant" websites). Unrestricted on Open Source and for "All".
 */
final class RoleScope
{
    public const OUT_OF_SCOPE = 'This is outside the websites your admin role may access (role scopes).';

    /**
     * @param int[] $websiteIds explicit website access (gws_websites)
     * @param int[] $groupIds store groups (gws_store_groups plus the groups of $websiteIds)
     * @param int[] $storeIds store views of $groupIds
     * @param int[] $relevantWebsiteIds websites of $groupIds
     * @param array<int, int> $groupRoots every store group id => its root category id
     */
    private function __construct(
        private readonly bool $all,
        private readonly bool $denied,
        private readonly array $websiteIds = [],
        private readonly array $groupIds = [],
        private readonly array $storeIds = [],
        private readonly array $relevantWebsiteIds = [],
        private readonly array $groupRoots = []
    ) {
    }

    public static function all(): self
    {
        return new self(true, false);
    }

    /** An admin user whose role cannot be resolved: no access at all (fail closed). */
    public static function denied(): self
    {
        return new self(false, true);
    }

    /**
     * @param int[] $websiteIds
     * @param int[] $groupIds
     * @param array<int, array{website_id: int, group_id: int}> $stores every store view (admin excluded)
     * @param array<int, array{website_id: int, root_category_id: int}> $groups every store group (admin excluded)
     */
    public static function limited(array $websiteIds, array $groupIds, array $stores, array $groups): self
    {
        $websiteIds = array_values(array_unique(array_map('intval', $websiteIds)));
        $groupIds = array_map('intval', $groupIds);
        foreach ($groups as $groupId => $group) {
            if (in_array((int)$group['website_id'], $websiteIds, true)) {
                $groupIds[] = (int)$groupId;
            }
        }
        $groupIds = array_values(array_unique(array_filter($groupIds, fn($id) => isset($groups[$id]))));
        $storeIds = [];
        foreach ($stores as $storeId => $store) {
            if (in_array((int)$store['group_id'], $groupIds, true)) {
                $storeIds[] = (int)$storeId;
            }
        }
        $relevant = [];
        $roots = [];
        foreach ($groups as $groupId => $group) {
            $roots[(int)$groupId] = (int)$group['root_category_id'];
            if (in_array((int)$groupId, $groupIds, true)) {
                $relevant[] = (int)$group['website_id'];
            }
        }
        return new self(false, false, $websiteIds, $groupIds, $storeIds, array_values(array_unique($relevant)), $roots);
    }

    public function isAll(): bool
    {
        return $this->all;
    }

    public function isDenied(): bool
    {
        return $this->denied;
    }

    public function isRestricted(): bool
    {
        return !$this->all;
    }

    /** Website-level access (at least one whole website), as opposed to store-group-only access. */
    public function isWebsiteLevel(): bool
    {
        return $this->all || $this->websiteIds !== [];
    }

    /** @return int[] */
    public function websiteIds(): array
    {
        return $this->websiteIds;
    }

    /** @return int[] */
    public function relevantWebsiteIds(): array
    {
        return $this->relevantWebsiteIds;
    }

    /** @return int[] */
    public function storeIds(): array
    {
        return $this->storeIds;
    }

    /** @return int[] */
    public function storeGroupIds(): array
    {
        return $this->groupIds;
    }

    /**
     * For SQL "IN (...)" filters: never empty, so a role with nothing matches nothing.
     *
     * @return int[]
     */
    public function storeFilter(): array
    {
        return $this->storeIds ?: [-1];
    }

    /** @return int[] */
    public function websiteFilter(): array
    {
        return $this->relevantWebsiteIds ?: [-1];
    }

    /**
     * @param bool $explicit true: the whole website must be granted (needed to change website-wide data)
     */
    public function hasWebsite(int $websiteId, bool $explicit = false): bool
    {
        return $this->all || in_array($websiteId, $explicit ? $this->websiteIds : $this->relevantWebsiteIds, true);
    }

    /** @param int[] $websiteIds */
    public function hasAnyWebsite(array $websiteIds): bool
    {
        return $this->all || array_intersect(array_map('intval', $websiteIds), $this->relevantWebsiteIds) !== [];
    }

    /** Store view 0 ("All Store Views" / default scope) is never granted to a restricted role. */
    public function hasStore(int $storeId): bool
    {
        return $this->all || in_array($storeId, $this->storeIds, true);
    }

    /** @param int[] $storeIds */
    public function hasAnyStore(array $storeIds): bool
    {
        return $this->all || array_intersect(array_map('intval', $storeIds), $this->storeIds) !== [];
    }

    /**
     * Every given website is granted as a whole: what Magento requires to delete or reassign shared entities.
     * An empty list is not exclusive for a restricted role (it would mean "all websites").
     *
     * @param int[] $websiteIds
     */
    public function hasExclusiveWebsites(array $websiteIds): bool
    {
        if ($this->all) {
            return true;
        }
        $websiteIds = array_unique(array_map('intval', $websiteIds));
        return $websiteIds !== [] && $this->websiteIds !== [] && array_diff($websiteIds, $this->websiteIds) === [];
    }

    /**
     * @param int[] $storeIds
     */
    public function hasExclusiveStores(array $storeIds): bool
    {
        if ($this->all) {
            return true;
        }
        $storeIds = array_unique(array_map('intval', $storeIds));
        return $storeIds !== [] && array_diff($storeIds, $this->storeIds) === [];
    }

    /**
     * Root categories of the granted store groups (only with website-level access, as in AdminGws).
     *
     * @return int[]
     */
    public function allowedRootCategoryIds(): array
    {
        if ($this->all || $this->websiteIds === []) {
            return [];
        }
        $roots = [];
        foreach ($this->groupIds as $groupId) {
            if (isset($this->groupRoots[$groupId])) {
                $roots[] = $this->groupRoots[$groupId];
            }
        }
        return array_values(array_unique($roots));
    }

    /**
     * Allowed roots that no other (not granted) store group uses.
     *
     * @return int[]
     */
    public function exclusiveRootCategoryIds(): array
    {
        $roots = $this->allowedRootCategoryIds();
        foreach ($this->groupRoots as $groupId => $rootId) {
            if (!in_array($groupId, $this->groupIds, true)) {
                $roots = array_diff($roots, [$rootId]);
            }
        }
        return array_values($roots);
    }

    /** A category (by path "1/2/15") is visible when it is, or is under, an allowed root category. */
    public function canSeeCategory(string $path): bool
    {
        if ($this->all) {
            return true;
        }
        $ids = array_map('intval', explode('/', $path));
        return isset($ids[1]) && in_array($ids[1], $this->allowedRootCategoryIds(), true);
    }

    /** Magento's catalogCategorySaveBefore: below an allowed root, or the root itself only when exclusive. */
    public function canSaveCategory(string $path): bool
    {
        if ($this->all) {
            return true;
        }
        $ids = array_map('intval', explode('/', $path));
        if (!isset($ids[1]) || !in_array($ids[1], $this->allowedRootCategoryIds(), true)) {
            return false;
        }
        return count($ids) > 2 || $this->hasExclusiveCategory($path);
    }

    /** Magento's hasExclusiveCategoryAccess: needed to add subcategories, move and delete. */
    public function hasExclusiveCategory(string $path): bool
    {
        if ($this->all) {
            return true;
        }
        $ids = array_map('intval', explode('/', $path));
        return count($ids) >= 2 && array_intersect($ids, $this->exclusiveRootCategoryIds()) !== [];
    }

    /**
     * Config scope ("default", "websites", "stores") the role may read and change, like the admin config page.
     */
    public function hasConfigScope(string $scope, int $scopeId): bool
    {
        if ($this->all) {
            return true;
        }
        return match ($scope) {
            'websites' => $this->hasWebsite($scopeId, true),
            'stores' => $this->hasStore($scopeId),
            default => false,
        };
    }

    /**
     * @throws LocalizedException
     */
    public function assert(bool $condition, ?string $message = null): void
    {
        if (!$condition) {
            throw new LocalizedException(__($message ?? self::OUT_OF_SCOPE));
        }
    }

    /** Short description for tool output. */
    public function describe(): array
    {
        if ($this->all) {
            return ['restricted' => false];
        }
        return [
            'restricted' => true,
            'website_ids' => $this->websiteIds,
            'relevant_website_ids' => $this->relevantWebsiteIds,
            'store_group_ids' => $this->groupIds,
            'store_ids' => $this->storeIds,
        ];
    }
}
