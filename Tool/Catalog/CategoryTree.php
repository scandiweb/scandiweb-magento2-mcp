<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Catalog;

use Magento\Catalog\Api\CategoryManagementInterface;
use Magento\Catalog\Api\Data\CategoryTreeInterface;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Acl\ScopeRules;

class CategoryTree implements RoleScopedToolInterface
{
    public function __construct(
        private readonly CategoryManagementInterface $categoryManagement,
        private readonly AdminScope $adminScope,
        private readonly ScopeRules $scopeRules,
        private readonly CollectionFactory $collectionFactory,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    public function toolName(): string
    {
        return 'catalog_category_tree';
    }

    public function toolTitle(): string
    {
        return 'Category tree';
    }

    public function aiGuidance(): string
    {
        return 'The category tree with ids, names, active and in-menu flags and product counts. Start from the root (default) or a given category, limited by depth.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'root_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Start category id; default is the catalog root.'],
                'depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 6, 'description' => 'Levels to return, default 3.'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Catalog::categories';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $scope = $this->adminScope->current();
        try {
            $rootId = isset($arguments['root_id']) ? (int)$arguments['root_id'] : null;
            if ($rootId === null && $scope->isRestricted()) {
                // The default root is the current store's; start from the role's own root (or the tree root, filtered).
                $roots = $scope->allowedRootCategoryIds();
                $rootId = count($roots) === 1 ? $roots[0] : 1;
            }
            if ($rootId !== null && $rootId !== 1 && !$scope->canSeeCategory($this->scopeRules->categoryPath($rootId))) {
                return ToolOutcome::fail('This category is outside the root categories your admin role may access (role scopes).');
            }
            $tree = $this->categoryManagement->getTree($rootId, $arguments['depth'] ?? 3);
        } catch (NoSuchEntityException|LocalizedException) {
            return ToolOutcome::fail('No such category.');
        }
        $allowedRoots = $scope->isRestricted() ? $scope->allowedRootCategoryIds() : null;
        return ToolOutcome::ok(['tree' => $this->node($tree, $this->inMenu($this->ids($tree)), $allowedRoots)]);
    }

    /**
     * @return int[]
     */
    private function ids(CategoryTreeInterface $node): array
    {
        $ids = [(int)$node->getId()];
        foreach ((array)$node->getChildrenData() as $child) {
            $ids = array_merge($ids, $this->ids($child));
        }
        return $ids;
    }

    /**
     * Category\Tree does not load include_in_menu; read it in the store the tree was built in (names, active flags).
     *
     * @param int[] $ids
     * @return array<int, bool>
     */
    private function inMenu(array $ids): array
    {
        $collection = $this->collectionFactory->create();
        $collection->setStoreId((int)$this->storeManager->getStore()->getId())
            ->addAttributeToSelect('include_in_menu')
            ->addIdFilter($ids);
        $flags = [];
        foreach ($collection as $category) {
            $flags[(int)$category->getId()] = (bool)(int)$category->getData('include_in_menu');
        }
        return $flags;
    }

    /**
     * @param array<int, bool> $inMenu category id => include_in_menu
     * @param int[]|null $allowedRoots root categories (level 1) a restricted role may see
     */
    private function node(CategoryTreeInterface $node, array $inMenu, ?array $allowedRoots = null): array
    {
        $children = (array)$node->getChildrenData();
        if ($allowedRoots !== null && (int)$node->getLevel() === 0) {
            $children = array_filter($children, fn($c) => in_array((int)$c->getId(), $allowedRoots, true));
        }
        return [
            'id' => (int)$node->getId(),
            'name' => $node->getName(),
            'active' => (bool)$node->getIsActive(),
            'include_in_menu' => $inMenu[(int)$node->getId()] ?? false,
            'level' => (int)$node->getLevel(),
            'product_count' => (int)$node->getProductCount(),
            'children' => array_values(array_map(fn($c) => $this->node($c, $inMenu), $children)),
        ];
    }
}
