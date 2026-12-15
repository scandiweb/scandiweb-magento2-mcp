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
use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Catalog\Model\Attribute\ScopeOverriddenValue;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Eav\Model\Entity\Attribute\Source\Boolean;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\HtmlRisk;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;

/**
 * Creates a category through CategoryRepositoryInterface (in "All Store Views").
 * Revert deletes it, but only while it is exactly as created, has no subcategories and no products.
 */
class CategoryCreateTarget implements PreparingTargetInterface, RevertibleActionTargetInterface
{
    public const TYPE = 'category_create';
    public const ACL = 'Magento_Catalog::categories';
    private const TEXT = ['description', 'meta_title', 'meta_keywords', 'meta_description'];
    // Not updated_at: moving a sibling or a child touches the row (positions, children_count).
    private const SNAPSHOT = ['name', 'is_active', 'include_in_menu', 'description', 'url_key', 'meta_title', 'meta_keywords',
        'meta_description', 'parent_id'];
    private const STORE_FIELDS = ['name', 'is_active', 'include_in_menu', 'description', 'meta_title', 'meta_keywords', 'meta_description'];
    // CategoryRepository::save() fills these from the store config.
    private const CONFIG_FILLED = ['available_sort_by', 'default_sort_by', 'filter_price_range'];

    public function __construct(
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly CategoryInterfaceFactory $categoryFactory,
        private readonly CategoryResource $categoryResource,
        private readonly CategoryCollectionFactory $collectionFactory,
        private readonly CatalogScope $scope,
        private readonly ScopeOverriddenValue $overridden
    ) {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return self::ACL;
    }

    public function getFields(): array
    {
        return ['action' => 'text', 'params' => 'text', 'what_happens' => 'text', 'undo' => 'text'];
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
        return [self::ACL];
    }

    public function isRevertible(array $payload): bool
    {
        return true;
    }

    public function getRevertAclResourcesFor(array $payload): array
    {
        return [self::ACL];
    }

    public function prepare(array $in): array
    {
        $warnings = [];
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') {
            throw new LocalizedException(__('name is required.'));
        }
        $parentId = (int)($in['parent_id'] ?? 0);
        $parent = $this->category($parentId);
        if ((int)$parent->getLevel() === 0) {
            $warnings[] = 'The parent is the tree root, so this creates a new root category. It shows in no store until a store uses it as its root.';
        }
        $urlKey = isset($in['url_key']) && $in['url_key'] !== '' ? strtolower(trim((string)$in['url_key'])) : null;
        if ($urlKey !== null && !preg_match('/^[a-z0-9][a-z0-9_-]*$/', $urlKey)) {
            throw new LocalizedException(__('url_key may only contain a-z, 0-9, "-" and "_" (e.g. "summer-sale").'));
        }
        foreach ($this->siblings($parentId) as $sibling) {
            if ($urlKey !== null && $sibling['url_key'] === $urlKey) {
                throw new LocalizedException(__('Category #%1 under this parent already has url_key "%2".', $sibling['id'], $urlKey));
            }
            if (mb_strtolower((string)$sibling['name']) === mb_strtolower($name)) {
                $warnings[] = sprintf('Category #%d under this parent is already called "%s".', $sibling['id'], $sibling['name']);
            }
        }
        $params = [
            'name' => $name,
            'parent_id' => $parentId,
            'is_active' => (bool)($in['is_active'] ?? true),
            'include_in_menu' => (bool)($in['include_in_menu'] ?? true),
            'url_key' => $urlKey,
            'position' => isset($in['position']) ? (int)$in['position'] : null,
        ];
        foreach (self::TEXT as $field) {
            $params[$field] = isset($in[$field]) && $in[$field] !== '' ? (string)$in[$field] : null;
        }
        if ($risks = HtmlRisk::scan($params['description'])) {
            $warnings[] = sprintf('description adds %s. This runs in the browser of everyone who views the category; the approver must check it is intended.', implode(', ', $risks));
        }
        $lines = [
            sprintf('Creates category "%s" under "%s" (#%d), in All Store Views.', $name, $parent->getName(), $parentId),
            sprintf('%s; %s the top menu.', $params['is_active'] ? 'Enabled' : 'Disabled', $params['include_in_menu'] ? 'shown in' : 'not in'),
            'URL key: ' . ($urlKey ?? 'made from the name by Magento') . '.',
        ];
        if ($params['position'] !== null) {
            $lines[] = sprintf('Position among its siblings: %d.', $params['position']);
        }
        $set = array_keys(array_filter(array_intersect_key($params, array_flip(self::TEXT)), fn($v) => $v !== null));
        if ($set) {
            $lines[] = 'Also sets: ' . implode(', ', $set) . '.';
        }
        $params['fill'] = $this->requiredFill(array_keys(array_filter($params, fn($v) => $v !== null)));
        if ($params['fill']) {
            $lines[] = 'Required store attributes it fills in: ' . implode('; ', array_map(
                fn($code, $f) => sprintf('%s (%s) = %s', $f['label'], $code, $f['shown']),
                array_keys($params['fill']), $params['fill']
            )) . '.';
        }
        $lines[] = 'No products are assigned. Revert deletes the category again while it is unchanged, empty and has no subcategories.';
        return [
            'ref' => mb_substr($name, 0, 200),
            'label' => sprintf('Create category "%s"', mb_substr($name, 0, 200)),
            'payload' => [
                'action' => 'create',
                'params' => $params,
                'what_happens' => $lines,
                'warnings' => $warnings,
                'undo' => 'deletes the category again if it is unchanged, empty and has no subcategories',
            ],
            'warnings' => $warnings,
        ];
    }

    public function execute(array $payload): mixed
    {
        $p = (array)$payload['params'];
        $this->category((int)$p['parent_id']);
        if ($p['url_key'] !== null) {
            foreach ($this->siblings((int)$p['parent_id']) as $sibling) {
                if ($sibling['url_key'] === $p['url_key']) {
                    throw new LocalizedException(__('Category #%1 took url_key "%2" in the meantime.', $sibling['id'], $p['url_key']));
                }
            }
        }
        $id = $this->scope->run(function () use ($p) {
            $category = $this->categoryFactory->create();
            $category->setParentId((int)$p['parent_id']);
            $category->setName($p['name']);
            $category->setIsActive($p['is_active']);
            $category->setIncludeInMenu($p['include_in_menu']);
            if ($p['position'] !== null) {
                $category->setPosition((int)$p['position']);
            }
            foreach (['url_key', 'description', 'meta_title', 'meta_keywords', 'meta_description'] as $field) {
                if ($p[$field] !== null) {
                    $category->setCustomAttribute($field, $p[$field]);
                }
            }
            foreach ((array)($p['fill'] ?? []) as $code => $fill) {
                $category->setCustomAttribute($code, $fill['value']);
            }
            // Store-specific required attributes with a default (e.g. a theme's flags) would otherwise fail validation.
            foreach ($this->categoryResource->loadAllAttributes()->getAttributesByCode() as $code => $attribute) {
                if ($attribute->getIsRequired() && $attribute->getDefaultValue() !== null && $attribute->getDefaultValue() !== ''
                    && $category->getData($code) === null && $category->getCustomAttribute($code) === null) {
                    $category->setCustomAttribute($code, $attribute->getDefaultValue());
                }
            }
            return (int)$this->categoryRepository->save($category)->getId();
        });
        return ['category_id' => $id, 'snapshot' => $this->snapshot($id)];
    }

    /**
     * Required attributes the store added (e.g. a theme's yes/no flags) fail Magento's validation when empty. A default
     * or "No" for a yes/no attribute is filled in and shown to the approver; any other one refuses the proposal now.
     *
     * @param string[] $set codes this tool sets
     * @return array<string, array{label: string, value: mixed, shown: string}>
     */
    private function requiredFill(array $set): array
    {
        $fill = [];
        $missing = [];
        foreach ($this->categoryResource->loadAllAttributes()->getAttributesByCode() as $code => $attribute) {
            if (!$attribute->getIsRequired() || !$attribute->getIsVisible() || $attribute->getBackendType() === 'static'
                || in_array($code, $set, true) || in_array($code, self::CONFIG_FILLED, true)) {
                continue;
            }
            $label = (string)($attribute->getFrontendLabel() ?: $code);
            $default = $attribute->getDefaultValue();
            if ($default !== null && $default !== '') {
                $fill[$code] = ['label' => $label, 'value' => $default, 'shown' => sprintf('"%s" (its default)', $default)];
            } elseif ($attribute->getFrontendInput() === 'boolean'
                || is_a(ltrim((string)$attribute->getSourceModel(), '\\'), Boolean::class, true)) {
                $fill[$code] = ['label' => $label, 'value' => 0, 'shown' => 'No'];
            } else {
                $missing[] = sprintf('"%s" (%s)', $label, $code);
            }
        }
        if ($missing) {
            throw new LocalizedException(__(
                'This store requires category attributes that have no default value and that this tool cannot set: %1. Create the category in the admin, or give these attributes a default value.',
                implode(', ', $missing)
            ));
        }
        return $fill;
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        $id = (int)($result['category_id'] ?? 0);
        if ($id < 1) {
            throw new LocalizedException(__('The id of the created category is not recorded; delete it in admin if needed.'));
        }
        try {
            $now = $this->snapshot($id);
        } catch (LocalizedException) {
            return ['note' => sprintf('Category #%d was already deleted.', $id)];
        }
        $then = (array)($result['snapshot'] ?? []);
        $changed = [];
        foreach (array_merge(self::SNAPSHOT, ['store_values']) as $key) {
            if (($then[$key] ?? null) != ($now[$key] ?? null)) {
                $changed[] = $key;
            }
        }
        if ($changed) {
            throw new LocalizedException(__('Category #%1 was changed after it was created (%2). It is kept; delete it in admin if needed.', $id, implode(', ', $changed)));
        }
        if ($now['children'] > 0) {
            throw new LocalizedException(__('Category #%1 now has %2 subcategories. It is kept; move or delete them first.', $id, $now['children']));
        }
        if ($now['products'] > 0) {
            throw new LocalizedException(__('Category #%1 now has %2 products assigned. It is kept; unassign them first or disable the category.', $id, $now['products']));
        }
        $this->scope->run(fn() => $this->categoryRepository->deleteByIdentifier($id));
        return ['note' => sprintf('Category #%d deleted.', $id)];
    }

    /**
     * @return array<string, mixed> the created fields (store 0), store-view values set since, subcategory and product counts
     */
    public function snapshot(int $id): array
    {
        $category = $this->category($id, true);
        $snap = [];
        foreach (self::SNAPSHOT as $key) {
            $value = $category->getData($key);
            $snap[$key] = $value === null ? null : (string)$value;
        }
        $own = [];
        foreach (array_keys($this->scope->storeViews()) as $storeId) {
            foreach (self::STORE_FIELDS as $field) {
                if ($this->overridden->containsValue(CategoryInterface::class, $category, $field, $storeId)) {
                    $own[] = $field . '@' . $storeId;
                }
            }
        }
        $snap['store_values'] = implode(',', $own);
        $snap['children'] = (int)$category->getChildrenCount();
        $snap['products'] = (int)$this->categoryResource->getProductCount($category);
        return $snap;
    }

    /**
     * @return CategoryInterface&\Magento\Catalog\Model\Category
     */
    private function category(int $id, bool $fresh = false): CategoryInterface
    {
        try {
            if ($fresh) {
                $category = $this->categoryFactory->create();
                $category->setStoreId(0);
                $this->categoryResource->load($category, $id);
                if (!$category->getId()) {
                    throw new NoSuchEntityException();
                }
                return $category;
            }
            return $this->categoryRepository->get($id, 0);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No category with id %1.', $id));
        }
    }

    /**
     * @return array<int, array{id: int, name: ?string, url_key: ?string}>
     */
    private function siblings(int $parentId): array
    {
        $collection = $this->collectionFactory->create();
        $collection->setStoreId(0)
            ->addAttributeToSelect(['name', 'url_key'])
            ->addFieldToFilter('parent_id', $parentId);
        $list = [];
        foreach ($collection as $item) {
            $list[] = ['id' => (int)$item->getId(), 'name' => $item->getName(), 'url_key' => $item->getUrlKey()];
        }
        return $list;
    }
}
