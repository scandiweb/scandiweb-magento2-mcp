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
 * empty value removes the store value ("Use Default Value"). A URL key always goes through a resource save, in a
 * store view with nothing else set, because only save events rebuild the URL rewrites; the old URL keeps a 301
 * redirect when the store's "Create Permanent Redirect" setting is on.
 */
class CategoryTarget implements ValidatingTargetInterface, AdvisingTargetInterface
{
    public const TYPE = 'category';
    public const SAVE_REWRITES_HISTORY = 'catalog/seo/save_rewrites_history';
    /** What Magento's own URL key formatting leaves unchanged, so the stored key is the proposed one. */
    public const URL_KEY_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';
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
            if (!preg_match(self::URL_KEY_PATTERN, $value)) {
                throw new LocalizedException(__('url_key may only contain a-z and 0-9, with single "-" between them (e.g. "summer-sale").'));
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
        if (array_key_exists('url_key', $after)) {
            $notes[] = $this->redirectNote($storeId, $before['url_key'] ?? null, $after['url_key']);
            if (!$storeId) {
                $notes = array_merge($notes, $this->ownUrlKeyWarnings((int)$ref));
            }
        }
        if (!array_key_exists('description', $after)) {
            return $notes;
        }
        $old = $before['description'] ?? null;
        $inherited = $storeId && $old === null;
        if ($inherited) {
            $old = $this->category((int)$ref, 0)->getData('description');
        }
        return array_merge($notes, PageBuilderHtml::warnings('description', is_string($old) ? $old : null,
            is_string($after['description']) ? $after['description'] : null, (bool)$inherited));
    }

    private function redirectNote(?int $storeId, ?string $old, ?string $new): string
    {
        $name = static fn(?string $key): string => $storeId && (string)$key === '' ? 'the All Store Views key' : '"' . $key . '"';
        $change = sprintf('URL key %s becomes %s%s', $name($old), $name($new), $storeId ? ' in this store view' : '');
        return $this->saveRewritesHistory()
            ? $change . ': the old category URL (and its product URLs) will 301-redirect to the new one (catalog/seo/save_rewrites_history is on). Revert does the same back.'
            : $change . ': the old category URL will NOT redirect and will return 404 (catalog/seo/save_rewrites_history is off).';
    }

    private function saveRewritesHistory(): bool
    {
        return $this->scopeConfig->isSetFlag(self::SAVE_REWRITES_HISTORY);
    }

    /**
     * A store view with its own URL key keeps its URL when the All Store Views key changes.
     *
     * @return string[]
     */
    private function ownUrlKeyWarnings(int $id): array
    {
        $category = $this->category($id, 0);
        $own = [];
        foreach ($this->scope->storeViews() as $storeId => $code) {
            if ($this->overridden->containsValue(CategoryInterface::class, $category, 'url_key', $storeId)) {
                $own[] = sprintf('%s (store_id %d)', $code, $storeId);
            }
        }
        return $own ? [sprintf('These store views have their own URL key, so their URL will not change: %s. Change it there with store_id.', implode(', ', $own))] : [];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $storeId = $storeId ?? 0;
        if ($storeId === 0 && array_key_exists('url_key', $values) && ($values['url_key'] === null || $values['url_key'] === '')) {
            throw new LocalizedException(__('The URL key for All Store Views cannot be empty.'));
        }
        $this->scope->run(function () use ($ref, $storeId, $values) {
            $category = $this->category((int)$ref, $storeId);
            if ($storeId === 0) {
                if (array_key_exists('url_key', $values) && $values['url_key'] !== $category->getData('url_key')) {
                    $category->setData('save_rewrites_history', $this->saveRewritesHistory());
                }
                foreach ($values as $field => $value) {
                    $category->setData($field, is_bool($value) ? (int)$value : $value);
                }
                $this->categoryResource->save($category);
                return;
            }
            $hasUrlKey = array_key_exists('url_key', $values);
            $urlKey = $values['url_key'] ?? null;
            unset($values['url_key']);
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
            if ($hasUrlKey) {
                $this->saveStoreUrlKey((int)$ref, $storeId, $urlKey === '' ? null : $urlKey);
            }
        }, $storeId);
    }

    /**
     * The store view's own URL key, saved alone so only that value is written there and the store's rewrites are
     * rebuilt. Empty = "Use Default Value": the store gets the All Store Views key and URL, then its own row is removed.
     */
    private function saveStoreUrlKey(int $id, int $storeId, ?string $urlKey): void
    {
        $category = $this->category($id, $storeId);
        $category->setData('save_rewrites_history', $this->saveRewritesHistory());
        $category->setData('url_key', $urlKey ?? $this->category($id, 0)->getData('url_key'));
        $this->categoryResource->save($category);
        if ($urlKey === null) {
            $this->dropStoreValue($category, 'url_key', $storeId);
        }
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
