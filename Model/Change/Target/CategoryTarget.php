<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Catalog\Model\Attribute\ScopeOverriddenValue;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\CatalogUrlRewrite\Block\UrlKeyRenderer;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\AdvisingTargetInterface;
use Scandiweb\Mcp\Model\Change\ValidatingTargetInterface;
use Scandiweb\Mcp\Model\Content\PageBuilderHtml;

/**
 * Category fields in one store scope. Not CategoryRepositoryInterface::save: it re-sets every field it read, and in a
 * store view (Commerce entity manager included) that copies all of them into the store ("Use Default Value" off everywhere).
 * All Store Views: one resource save with only the changed values set, so save events run (URL rewrites, cache, index).
 * A store view: each changed attribute alone with saveAttribute() (scope-aware), then cache clean and reindex; an
 * empty value removes the store value ("Use Default Value"). URL keys only for All Store Views, where the URL
 * rewrites are rebuilt; the old URL gets a 301 when catalog/seo/save_rewrites_history is on, as in the admin form.
 */
class CategoryTarget implements ValidatingTargetInterface, AdvisingTargetInterface
{
    public const TYPE = 'category';
    private const FIELDS = [
        'name' => 'string',
        'is_active' => 'bool',
        'include_in_menu' => 'bool',
        'description' => 'html',
        'url_key' => 'text',
        'meta_title' => 'text',
        'meta_keywords' => 'text',
        'meta_description' => 'text',
    ];

    public function __construct(
        private readonly CategoryInterfaceFactory $categoryFactory,
        private readonly CategoryResource $categoryResource,
        private readonly CatalogScope $scope,
        private readonly ScopeOverriddenValue $overridden,
        private readonly ScopeConfigInterface $scopeConfig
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

    public function validateValue(string $field, mixed $value): mixed
    {
        if ($field === 'url_key' && $value !== null && $value !== '') {
            $value = strtolower(trim((string)$value));
            if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/', $value)) {
                throw new LocalizedException(__('url_key may only contain a-z, 0-9, "-" and "_" (e.g. "summer-sale").'));
            }
        }
        return $value;
    }

    public function load(string $ref, ?int $storeId): array
    {
        $category = $this->category((int)$ref, $storeId ?? 0);
        $values = [];
        foreach (self::FIELDS as $field => $kind) {
            // In a store view only its own values count; null = "Use Default Value", so Revert restores exactly that.
            $value = $storeId && !$this->overridden->containsValue(CategoryInterface::class, $category, $field, $storeId)
                ? null : $category->getData($field);
            $values[$field] = $kind === 'bool' ? ($value === null ? null : (bool)(int)$value) : $value;
        }
        return ['label' => sprintf('%s (category #%d)', $category->getName(), $category->getId()), 'values' => $values];
    }

    public function advise(string $ref, ?int $storeId, array $before, array $after): array
    {
        $notes = [];
        if (array_key_exists('url_key', $after) && !$storeId) {
            $notes[] = $this->saveRewritesHistory()
                ? sprintf('URL key "%s" becomes "%s": the old category URL (and its product URLs) will 301-redirect to the new one (catalog/seo/save_rewrites_history is on). Revert does the same back.', $before['url_key'] ?? '', $after['url_key'] ?? '')
                : sprintf('URL key "%s" becomes "%s": the old category URL will NOT redirect and will return 404 (catalog/seo/save_rewrites_history is off).', $before['url_key'] ?? '', $after['url_key'] ?? '');
        }
        if (!array_key_exists('description', $after)) {
            return $notes;
        }
        $old = $before['description'] ?? null;
        $inherited = $storeId && $old === null;
        if ($inherited) {
            $old = $this->category((int)$ref, 0)->getData('description');
        }
        return array_merge($notes, PageBuilderHtml::warnings('description', is_string($old) ? $old : null, is_string($after['description']) ? $after['description'] : null, (bool)$inherited));
    }

    private function saveRewritesHistory(): bool
    {
        return $this->scopeConfig->isSetFlag(UrlKeyRenderer::XML_PATH_SEO_SAVE_HISTORY);
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $storeId = $storeId ?? 0;
        if ($storeId !== 0 && array_key_exists('url_key', $values)) {
            throw new LocalizedException(__('URL keys can only be changed for All Store Views (without store_id) here.'));
        }
        $this->scope->run(function () use ($ref, $storeId, $values) {
            $category = $this->category((int)$ref, $storeId);
            if ($storeId === 0) {
                foreach ($values as $field => $value) {
                    $category->setData($field, is_bool($value) ? (int)$value : $value);
                }
                if (array_key_exists('url_key', $values)) {
                    $category->setData('save_rewrites_history', $this->saveRewritesHistory());
                }
                $this->categoryResource->save($category);
                return;
            }
            foreach ($values as $field => $value) {
                if ($value === null || $value === '') {
                    $this->dropStoreValue($category, $field, $storeId);
                    continue;
                }
                $category->setData($field, is_bool($value) ? (int)$value : $value);
                $this->categoryResource->saveAttribute($category, $field);
            }
            $category->cleanModelCache();
            $category->reindex();
        }, $storeId);
    }

    /**
     * EAV saveAttribute() with an empty value deletes the attribute in every store, so the store row is removed here.
     */
    private function dropStoreValue(Category $category, string $code, int $storeId): void
    {
        $attribute = $this->categoryResource->getAttribute($code);
        if (!$attribute || $attribute->isStatic()) {
            return;
        }
        $linkField = $this->categoryResource->getLinkField();
        $this->categoryResource->getConnection()->delete($attribute->getBackendTable(), [
            'attribute_id = ?' => (int)$attribute->getId(),
            'store_id = ?' => $storeId,
            $linkField . ' = ?' => (int)$category->getData($linkField),
        ]);
    }

    private function category(int $id, int $storeId): Category
    {
        if (!$this->scope->storeViewExists($storeId)) {
            throw new LocalizedException(__('No store view with id %1.', $storeId));
        }
        /** @var Category $category */
        $category = $this->categoryFactory->create();
        $category->setStoreId($storeId);
        $this->categoryResource->load($category, $id);
        if (!$category->getId() || (int)$category->getLevel() < 1) {
            throw new LocalizedException(__('No category with id %1.', $id));
        }
        return $category;
    }
}
