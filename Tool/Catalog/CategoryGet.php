<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Catalog;

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Acl\RoleScope;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\Target\CategoryCreateTarget;
use Scandiweb\Mcp\Model\Change\Target\CategoryTarget;
use Scandiweb\Mcp\Model\Content\PageBuilderHtml;

class CategoryGet implements RoleScopedToolInterface
{
    public const MAX_IDS = 50;
    private const MAX_HTML = 20000;

    public function __construct(
        private readonly CollectionFactory $collectionFactory,
        private readonly CategoryResource $categoryResource,
        private readonly CategoryTarget $target,
        private readonly CatalogScope $catalogScope,
        private readonly AdminScope $adminScope
    ) {
    }

    public function toolName(): string
    {
        return 'catalog_category_get';
    }

    public function toolTitle(): string
    {
        return 'Get categories with their SEO texts';
    }

    public function aiGuidance(): string
    {
        return 'Up to ' . self::MAX_IDS . ' categories by id (see catalog_category_tree): name, path and breadcrumb, enabled, in menu, URL key, '
            . 'description, meta title, keywords and description for All Store Views, and with store_ids per store view. In a store view, '
            . '"uses_default" lists the fields that show the All Store Views value; "own" holds the store view\'s own values. '
            . 'Page Builder descriptions come with page_builder: true and a plain-text version; keep the Page Builder markup when you '
            . 'edit them. Change them with catalog_category_update (one) or catalog_category_bulk_update (many).';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'category_ids' => ['type' => 'array', 'maxItems' => self::MAX_IDS, 'items' => ['type' => 'integer', 'minimum' => 1]],
                'store_ids' => ['type' => 'array', 'maxItems' => 50, 'items' => ['description' => 'Store view id or code'],
                    'description' => 'Store views to show besides All Store Views; ["all"] = every store view you may access.'],
            ],
            'required' => ['category_ids'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return CategoryCreateTarget::ACL;
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $ids = array_values(array_unique(array_map('intval', $arguments['category_ids'])));
        if (!$ids) {
            return ToolOutcome::fail('Give at least one category id.');
        }
        $scope = $this->adminScope->current();
        $stores = $this->stores((array)($arguments['store_ids'] ?? []), $scope);
        $fields = array_keys($this->target->getFields());

        $collection = $this->collectionFactory->create();
        $collection->setStoreId(0)->addAttributeToSelect(array_merge($fields, ['name']))->addIdFilter($ids);
        /** @var Category[] $found */
        $found = [];
        foreach ($collection as $category) {
            $found[(int)$category->getId()] = $category;
        }
        $categories = [];
        $unavailable = [];
        foreach ($ids as $id) {
            $category = $found[$id] ?? null;
            if ($category === null || (int)$category->getLevel() < 1) {
                $unavailable[] = ['id' => $id, 'reason' => 'no such category'];
            } elseif (!$scope->canSeeCategory((string)$category->getPath())) {
                $unavailable[] = ['id' => $id, 'reason' => 'outside the root categories your admin role may access (role scopes)'];
            } else {
                $categories[$id] = $category;
            }
        }
        $names = $this->names($categories);
        $own = $stores ? $this->storeValues($categories, array_keys($stores), $fields) : [];

        $items = [];
        foreach ($categories as $id => $category) {
            $defaults = [];
            foreach ($fields as $field) {
                $defaults[$field] = $this->value($this->target->getFields()[$field], $category->getData($field));
            }
            $path = array_map('intval', explode('/', (string)$category->getPath()));
            $item = [
                'id' => $id,
                'path' => (string)$category->getPath(),
                'breadcrumb' => implode(' > ', array_map(fn($p) => $names[$p] ?? '#' . $p, array_slice($path, 1))),
                'level' => (int)$category->getLevel(),
                'all_store_views' => $this->withDescription($defaults),
            ];
            foreach ($stores as $storeId => $code) {
                $values = $own[$id][$storeId] ?? [];
                $ownValues = [];
                foreach ($values as $field => $value) {
                    $ownValues[$field] = $this->value($this->target->getFields()[$field], $value);
                }
                $item['store_views'][] = [
                    'store_id' => $storeId,
                    'code' => $code,
                    'own' => $ownValues ? $this->withDescription($ownValues) : new \stdClass(),
                    'uses_default' => array_values(array_diff($fields, array_keys($values))),
                ];
            }
            $items[] = $item;
        }
        $out = ['categories' => $items];
        if ($unavailable) {
            $out['unavailable'] = $unavailable;
        }
        return ToolOutcome::ok($out);
    }

    /** @return array<int, string> store id => code */
    private function stores(array $requested, RoleScope $scope): array
    {
        if (!$requested) {
            return [];
        }
        $known = $this->catalogScope->storeViews();
        $all = in_array('all', array_map(fn($v) => is_string($v) ? strtolower($v) : $v, $requested), true);
        $ids = $all ? array_keys($known) : array_diff($this->catalogScope->resolveStoreViews($requested), [0]);
        $stores = [];
        foreach ($ids as $id) {
            if (!$scope->hasStore($id)) {
                if ($all) {
                    continue;
                }
                throw new LocalizedException(__('Store view %1 is outside the store views your admin role may access (role scopes).', $id));
            }
            $stores[$id] = $known[$id];
        }
        ksort($stores);
        return $stores;
    }

    /**
     * Names of every category on the given paths, All Store Views.
     *
     * @param Category[] $categories
     * @return array<int, string>
     */
    private function names(array $categories): array
    {
        $pathIds = [];
        foreach ($categories as $category) {
            $pathIds = array_merge($pathIds, array_map('intval', explode('/', (string)$category->getPath())));
        }
        if (!$pathIds) {
            return [];
        }
        $collection = $this->collectionFactory->create();
        $collection->setStoreId(0)->addAttributeToSelect('name')->addIdFilter(array_values(array_unique($pathIds)));
        $names = [];
        foreach ($collection as $category) {
            $names[(int)$category->getId()] = (string)$category->getName();
        }
        return $names;
    }

    /**
     * Values stored in the store views themselves (a missing row = "Use Default Value"), straight from the EAV tables.
     *
     * @param Category[] $categories
     * @param int[] $storeIds
     * @param string[] $fields
     * @return array<int, array<int, array<string, mixed>>> category id => store id => field => value
     */
    private function storeValues(array $categories, array $storeIds, array $fields): array
    {
        if (!$categories) {
            return [];
        }
        $linkField = $this->categoryResource->getLinkField();
        $byLink = [];
        foreach ($categories as $id => $category) {
            $byLink[(int)$category->getData($linkField)] = $id;
        }
        $connection = $this->categoryResource->getConnection();
        $out = [];
        foreach ($fields as $field) {
            $attribute = $this->categoryResource->getAttribute($field);
            if (!$attribute || $attribute->isStatic()) {
                continue;
            }
            $rows = $connection->fetchAll($connection->select()
                ->from($attribute->getBackendTable(), [$linkField, 'store_id', 'value'])
                ->where('attribute_id = ?', (int)$attribute->getId())
                ->where('store_id IN (?)', $storeIds)
                ->where($linkField . ' IN (?)', array_keys($byLink)));
            foreach ($rows as $row) {
                $out[$byLink[(int)$row[$linkField]]][(int)$row['store_id']][$field] = $row['value'];
            }
        }
        return $out;
    }

    private function value(string $kind, mixed $value): mixed
    {
        if ($kind === 'bool') {
            return $value === null ? null : (bool)(int)$value;
        }
        return $value === null ? null : (string)$value;
    }

    /** Adds the Page Builder flag and, for HTML, a plain-text version next to a description; caps very long HTML. */
    private function withDescription(array $values): array
    {
        if (!isset($values['description']) || $values['description'] === '') {
            return $values;
        }
        $html = (string)$values['description'];
        $values['page_builder'] = PageBuilderHtml::isPageBuilder($html);
        if ($html !== strip_tags($html)) {
            $values['description_text'] = PageBuilderHtml::plainText($html);
        }
        if (mb_strlen($html) > self::MAX_HTML) {
            $values['description'] = mb_substr($html, 0, self::MAX_HTML);
            $values['description_truncated'] = sprintf('first %d of %d characters', self::MAX_HTML, mb_strlen($html));
        }
        return $values;
    }
}
