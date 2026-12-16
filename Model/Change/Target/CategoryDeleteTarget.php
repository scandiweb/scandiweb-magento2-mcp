<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;

/**
 * Deletes a category and, as Magento does, all its subcategories (CategoryRepositoryInterface::deleteByIdentifier,
 * REST DELETE /V1/categories/:id). One-way: products stay, but their links to these categories and the URLs are gone.
 */
class CategoryDeleteTarget implements PreparingTargetInterface
{
    public const TYPE = 'category_delete';

    public function __construct(
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly CategoryInterfaceFactory $categoryFactory,
        private readonly CategoryResource $categoryResource,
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
        return ['action' => 'text', 'params' => 'text', 'what_happens' => 'text'];
    }

    public function load(string $ref, ?int $storeId): array
    {
        return ['label' => $ref, 'values' => []];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $this->execute($values);
    }

    public function requiredPermissionsFor(array $payload): array
    {
        return [CategoryCreateTarget::ACL];
    }

    public function prepare(array $in): array
    {
        $category = $this->category((int)($in['category_id'] ?? 0));
        $id = (int)$category->getId();
        if ((int)$category->getLevel() < 2) {
            throw new LocalizedException(__('Category #%1 is a root category; root categories are not deleted here.', $id));
        }
        [$subcategories, $products] = $this->counts($category);
        $lines = [sprintf('Deletes category "%s" (#%d, %s) in every store view.', $category->getName(), $id, $category->getPath())];
        $warnings = [];
        if ($subcategories) {
            $warnings[] = sprintf('Its %d subcategories are deleted with it.', $subcategories);
        }
        if ($products) {
            $warnings[] = sprintf('%d products lose their link to %s. The products themselves stay.', $products, $subcategories ? 'these categories' : 'it');
        }
        if ($category->getIsActive()) {
            $warnings[] = 'It is enabled, so its URL and menu entry disappear for customers. Disabling it (catalog_category_update is_active=false) is reversible; deleting is not.';
        }
        $lines[] = 'This cannot be undone.';
        return [
            'ref' => (string)$id,
            'label' => sprintf('Delete category #%d %s', $id, $category->getName()),
            'payload' => [
                'action' => 'delete',
                'params' => ['category_id' => $id, 'updated_at' => (string)$category->getUpdatedAt(), 'children_count' => $subcategories],
                'snapshot' => ['name' => $category->getName(), 'path' => $category->getPath(), 'url_key' => $category->getUrlKey(), 'products' => $products],
                'what_happens' => $lines,
                'warnings' => $warnings,
            ],
            'warnings' => $warnings,
        ];
    }

    public function execute(array $payload): mixed
    {
        $p = (array)$payload['params'];
        $category = $this->category((int)$p['category_id']);
        if ((string)$category->getUpdatedAt() !== (string)$p['updated_at'] || (int)$category->getChildrenCount() !== (int)$p['children_count']) {
            throw new LocalizedException(__('Category #%1 was changed after the deletion was proposed; nothing was deleted. Propose it again if it should still go.', $p['category_id']));
        }
        $this->scope->run(fn() => $this->categoryRepository->deleteByIdentifier((int)$p['category_id']));
        return ['deleted' => (int)$p['category_id']];
    }

    /** @return array{0: int, 1: int} subcategories, distinct products linked to the category or its subcategories */
    private function counts(Category $category): array
    {
        $connection = $this->categoryResource->getConnection();
        $ids = $connection->fetchCol($connection->select()
            ->from($this->categoryResource->getEntityTable(), ['entity_id'])
            ->where('entity_id = ?', $category->getId())
            ->orWhere('path LIKE ?', $category->getPath() . '/%'));
        $products = (int)$connection->fetchOne($connection->select()
            ->from($this->categoryResource->getTable('catalog_category_product'), ['COUNT(DISTINCT product_id)'])
            ->where('category_id IN (?)', $ids ?: [0]));
        return [max(0, count($ids) - 1), $products];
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
