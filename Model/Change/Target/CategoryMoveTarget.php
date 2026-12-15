<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\CheckingTargetInterface;

/**
 * Where a category sits: its parent and the sibling it comes after (0 = first). Applied with the category model's
 * move(), the call behind CategoryManagementInterface::move: that API replaces after_id with the last child when after_id
 * is the larger id, so the category would land elsewhere and Revert could not put it back.
 */
class CategoryMoveTarget implements CheckingTargetInterface
{
    public const TYPE = 'category_move';
    private const FIELDS = ['parent_id' => 'number', 'after_id' => 'number'];

    /** The category of the last load(): check() runs right after it in ChangeService::propose(). */
    private int $loadedId = 0;

    public function __construct(
        private readonly CategoryInterfaceFactory $categoryFactory,
        private readonly CategoryResource $categoryResource,
        private readonly CategoryCollectionFactory $collectionFactory,
        private readonly CatalogScope $scope
    ) {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return CategoryCreateTarget::ACL;
    }

    public function getFields(): array
    {
        return self::FIELDS;
    }

    public function load(string $ref, ?int $storeId): array
    {
        $category = $this->category((int)$ref);
        if ((int)$category->getLevel() < 2) {
            throw new LocalizedException(__('Category #%1 is a root category; root categories cannot be moved.', $ref));
        }
        $previous = 0;
        foreach ($this->children((int)$category->getParentId()) as $id) {
            if ($id === (int)$category->getId()) {
                break;
            }
            $previous = $id;
        }
        $this->loadedId = (int)$category->getId();
        return [
            'label' => sprintf('%s (category #%d)', $category->getName(), $category->getId()),
            'values' => ['parent_id' => (int)$category->getParentId(), 'after_id' => $previous],
        ];
    }

    public function check(array $resulting, array $changed): array
    {
        $parentId = (int)$resulting['parent_id'];
        $afterId = (int)$resulting['after_id'];
        $parent = $this->category($parentId);
        $categoryId = $this->loadedId;
        if ($parentId === $categoryId || ($categoryId && in_array((string)$categoryId, explode('/', (string)$parent->getPath()), true))) {
            throw new LocalizedException(__('A category cannot be moved into itself or one of its own subcategories.'));
        }
        if ($afterId !== 0 && ($afterId === $categoryId || !in_array($afterId, $this->children($parentId), true))) {
            throw new LocalizedException(__('after_id %1 is not a subcategory of #%2. Use 0 to put it first.', $afterId, $parentId));
        }
        $warnings = [];
        if ((int)$parent->getLevel() === 0) {
            $warnings[] = 'The new parent is the tree root, so this category becomes a root category and shows in no store until a store uses it.';
        }
        if (isset($changed['parent_id'])) {
            $warnings[] = 'Moving to another parent changes the category URL path and its products\' category URLs; Magento rebuilds the URL rewrites.';
        }
        return $warnings;
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $current = $this->load($ref, null)['values'];
        $parentId = (int)($values['parent_id'] ?? $current['parent_id']);
        $afterId = (int)($values['after_id'] ?? $current['after_id']);
        $this->check(['parent_id' => $parentId, 'after_id' => $afterId], []);
        $category = $this->category((int)$ref);
        $this->scope->run(fn() => $category->move($parentId, $afterId));
    }

    /**
     * @return int[] ids of the parent's direct children, in their order
     */
    public function children(int $parentId): array
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('parent_id', $parentId)->setOrder('position', 'ASC');
        $ids = [];
        foreach ($collection as $child) {
            $ids[] = (int)$child->getId();
        }
        return $ids;
    }

    /**
     * The last child of the parent other than the category itself (0 if none): "put it at the end".
     */
    public function lastChild(int $parentId, int $except): int
    {
        $ids = array_values(array_diff($this->children($parentId), [$except]));
        return $ids ? (int)end($ids) : 0;
    }

    private function category(int $id): Category
    {
        /** @var Category $category */
        $category = $this->categoryFactory->create();
        $category->setStoreId(0);
        $this->categoryResource->load($category, $id);
        if (!$category->getId()) {
            throw new LocalizedException(__('No category with id %1.', $id));
        }
        return $category;
    }
}
