<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Content;

use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Catalog\Model\Category;
use Magento\Cms\Model\Block;
use Magento\Cms\Model\Page;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Indexer\CacheContextFactory;

/**
 * Where a CMS block shows. A disabled block does not load, so pages cached while it was off carry none of its cache
 * tags and core's purge on save misses them: switching it on purges the pages, blocks and categories whose content
 * shows it. A block placed by a widget instance, layout XML or a template cannot be traced; then the whole full page
 * cache is cleaned (TypeListInterface::cleanType, which also purges Varnish). Snowdog menus cache a cms_block item's
 * content under the menu's tags only, so they are purged on every content or status change.
 */
class CmsBlockUsage
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly MetadataPool $metadataPool,
        private readonly CacheContextFactory $cacheContextFactory,
        private readonly EventManager $eventManager,
        private readonly TypeListInterface $cacheTypes,
        private readonly SnowdogMenu $snowdog
    ) {
    }

    /**
     * @return array{pages: int[], blocks: array<int, string>, categories: int[], menus: int[], untraced: bool}
     */
    public function find(int $id, string $identifier): array
    {
        $connection = $this->resource->getConnection();
        $pages = [];
        foreach ($connection->fetchAll($this->contentSelect('cms_page', ['page_id', 'content'], $id, $identifier)) as $row) {
            if (self::references((string)$row['content'], $id, $identifier)) {
                $pages[] = (int)$row['page_id'];
            }
        }
        $blocks = [];
        $select = $this->contentSelect('cms_block', ['block_id', 'identifier', 'content'], $id, $identifier)->where('block_id <> ?', $id);
        foreach ($connection->fetchAll($select) as $row) {
            if (self::references((string)$row['content'], $id, $identifier)) {
                $blocks[(int)$row['block_id']] = (string)$row['identifier'];
            }
        }
        $link = $this->metadataPool->getMetadata(CategoryInterface::class)->getLinkField();
        $categories = $connection->fetchCol($connection->select()
            ->from(['v' => $this->resource->getTableName('catalog_category_entity_int')], [])
            ->join(['a' => $this->resource->getTableName('eav_attribute')], 'a.attribute_id = v.attribute_id', [])
            ->join(['t' => $this->resource->getTableName('eav_entity_type')], 't.entity_type_id = a.entity_type_id', [])
            ->join(['e' => $this->resource->getTableName('catalog_category_entity')], "e.$link = v.$link", ['entity_id'])
            ->where('a.attribute_code = ?', 'landing_page')
            ->where('t.entity_type_code = ?', Category::ENTITY)
            ->where('v.value = ?', $id)
            ->distinct());
        $widgets = false;
        $select = $connection->select()->from($this->resource->getTableName('widget_instance'), ['widget_parameters'])
            ->where('widget_parameters LIKE ?', '%block_id%');
        foreach ($connection->fetchCol($select) as $parameters) {
            $value = json_decode((string)$parameters, true)['block_id'] ?? null;
            if ($value === null && preg_match('/"block_id";s:\d+:"([^"]*)"/', (string)$parameters, $m)) {
                $value = $m[1];
            }
            $widgets = $widgets || self::same((string)$value, $id, $identifier);
        }
        $menus = [];
        if ($this->snowdog->isAvailable()) {
            $menus = $connection->fetchCol($connection->select()->distinct()
                ->from($this->resource->getTableName('snowmenu_node'), ['menu_id'])
                ->where('type = ?', 'cms_block')
                ->where('content IN (?)', [(string)$id, $identifier]));
        }
        $categories = array_map('intval', $categories);
        $menus = array_map('intval', $menus);
        $pages = array_values(array_unique($pages));
        return ['pages' => $pages, 'blocks' => $blocks, 'categories' => $categories, 'menus' => $menus,
            'untraced' => $widgets || !($pages || $blocks || $categories || $menus)];
    }

    /**
     * After the block was switched on.
     *
     * @return bool whether the whole full page cache was cleaned
     */
    public function refreshAfterEnable(int $id, string $identifier): bool
    {
        $usage = $this->find($id, $identifier);
        $context = $this->cacheContextFactory->create();
        $context->registerEntities(Page::CACHE_TAG, $usage['pages']);
        $context->registerEntities(Block::CACHE_TAG, array_merge(array_keys($usage['blocks']), array_values($usage['blocks'])));
        $context->registerEntities(Category::CACHE_TAG, $usage['categories']);
        if ($context->getIdentities()) {
            $this->eventManager->dispatch('clean_cache_by_tags', ['object' => $context]);
        }
        foreach ($usage['menus'] as $menuId) {
            $this->snowdog->cleanCache($menuId);
        }
        if ($usage['untraced']) {
            $this->cacheTypes->cleanType('full_page');
        }
        return $usage['untraced'];
    }

    public function refreshMenus(int $id, string $identifier): void
    {
        foreach ($this->find($id, $identifier)['menus'] as $menuId) {
            $this->snowdog->cleanCache($menuId);
        }
    }

    /**
     * Whether $content holds a {{widget ... block_id=...}} or {{block id=...}} / {{block ... block_id=...}} directive
     * for this block, in any quoting the directive parser accepts (also escaped or HTML-encoded quotes).
     */
    public static function references(string $content, int $id, string $identifier): bool
    {
        preg_match_all('/\{\{(widget|block)\b(.*?)\}\}/si', $content, $directives, PREG_SET_ORDER);
        foreach ($directives as [, $kind, $params]) {
            $params = html_entity_decode(stripslashes($params), ENT_QUOTES | ENT_HTML5);
            $names = strtolower($kind) === 'block' ? 'block_id|id' : 'block_id';
            preg_match_all('/(?<![\w-])(?:' . $names . ')\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'}]+))/i', $params, $values, PREG_SET_ORDER);
            foreach ($values as $value) {
                if (self::same(($value[1] ?? '') . ($value[2] ?? '') . ($value[3] ?? ''), $id, $identifier)) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function same(string $value, int $id, string $identifier): bool
    {
        $value = trim($value);
        return $value !== '' && ($value === (string)$id || strcasecmp($value, $identifier) === 0);
    }

    private function contentSelect(string $table, array $columns, int $id, string $identifier): Select
    {
        $connection = $this->resource->getConnection();
        $any = fn(string ...$patterns) => implode(' OR ', array_map(fn($p) => $connection->quoteInto('content LIKE ?', $p), $patterns));
        return $connection->select()->from($this->resource->getTableName($table), $columns)
            ->where($any('%{{widget%', '%{{block%'))
            ->where($any('%' . $id . '%', '%' . $identifier . '%'));
    }
}
