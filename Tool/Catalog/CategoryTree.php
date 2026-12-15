<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Catalog;

use Magento\Catalog\Api\CategoryManagementInterface;
use Magento\Catalog\Api\Data\CategoryTreeInterface;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Acl\ScopeRules;

class CategoryTree implements RoleScopedToolInterface
{
    /** Core's tree loads only name and is_active. */
    private array $inMenu = [];

    public function __construct(
        private readonly CategoryManagementInterface $categoryManagement,
        private readonly AdminScope $adminScope,
        private readonly ScopeRules $scopeRules,
        private readonly CollectionFactory $collections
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
        return 'The category tree with ids, names, active and include_in_menu flags and product counts. Start from the root (default) or a given category, limited by depth.';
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
        $this->inMenu = $this->includeInMenu($this->ids($tree));
        return ToolOutcome::ok(['tree' => $this->node($tree, $allowedRoots)]);
    }

    /**
     * @param int[]|null $allowedRoots root categories (level 1) a restricted role may see
     */
    private function node(CategoryTreeInterface $node, ?array $allowedRoots = null): array
    {
        $children = (array)$node->getChildrenData();
        if ($allowedRoots !== null && (int)$node->getLevel() === 0) {
            $children = array_filter($children, fn($c) => in_array((int)$c->getId(), $allowedRoots, true));
        }
        return [
            'id' => (int)$node->getId(),
            'name' => $node->getName(),
            'active' => (bool)$node->getIsActive(),
            'include_in_menu' => $this->inMenu[(int)$node->getId()] ?? null,
            'level' => (int)$node->getLevel(),
            'product_count' => (int)$node->getProductCount(),
            'children' => array_values(array_map(fn($c) => $this->node($c), $children)),
        ];
    }

    private function ids(CategoryTreeInterface $node): array
    {
        $ids = [(int)$node->getId()];
        foreach ((array)$node->getChildrenData() as $child) {
            array_push($ids, ...$this->ids($child));
        }
        return $ids;
    }

    /**
     * @return array<int, bool> category id => include_in_menu, in the store the tree was read in
     */
    private function includeInMenu(array $ids): array
    {
        $collection = $this->collections->create()->addAttributeToSelect('include_in_menu')->addIdFilter($ids);
        $out = [];
        foreach ($collection as $category) {
            $out[(int)$category->getId()] = (bool)(int)$category->getData('include_in_menu');
        }
        return $out;
    }
}
