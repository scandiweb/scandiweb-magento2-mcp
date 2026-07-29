<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_McpContent
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\McpContent\Tool;

use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;

/**
 * MCP tool for the Snowdog_Menu module (snowmenu_menu / snowmenu_node) — the
 * store's managed navigation menus (this store's main top menu is Snowdog).
 *
 * Snowdog only exposes READ endpoints over REST (getList / getByMenu /
 * getByIdentifier), so the generic rest_api tool cannot create/update/delete
 * menus or nodes. This tool wraps the repositories to provide full CRUD, tree
 * management (parent/level/position) and cache invalidation.
 *
 * Snowdog is a soft dependency: all Snowdog classes are resolved lazily via the
 * ObjectManager (mirroring HyvaCmsTool), so this module still loads on stores
 * without Snowdog_Menu.
 */
class SnowdogMenuTool extends AbstractContentTool
{
    private const SNOWDOG_MODULE = 'Snowdog_Menu';
    private const MENU_CACHE_TAG = 'snowdog_menu_menu';

    /** Node reference types and what their `content` holds. */
    private const NODE_TYPES = ['category', 'category_child', 'product', 'cms_page', 'cms_block', 'custom_url', 'wrapper'];

    private \Magento\Framework\Api\SearchCriteriaBuilder $searchCriteriaBuilder;
    private CacheInterface $cache;

    public function __construct(
        AclBuilder $aclBuilder,
        Registry $registry,
        ModuleManager $moduleManager,
        ObjectManagerInterface $objectManager,
        \Magento\Framework\Api\SearchCriteriaBuilder $searchCriteriaBuilder,
        CacheInterface $cache
    ) {
        parent::__construct(
            $aclBuilder,
            $registry,
            $moduleManager,
            $objectManager
        );
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->cache                 = $cache;
    }

    public function getTitle(): string
    {
        return (string)__('Snowdog Menu');
    }

    public function getDescription(): string
    {
        return 'Manage Snowdog navigation menus and their nodes (menu items). The generic REST API can only READ '
            . 'Snowdog menus, so use this for any change. '
            . 'Actions: list_menus | get_menu | create_menu | update_menu | delete_menu | create_node | update_node | '
            . 'delete_node | move_node. '
            . 'get_menu (by menu_id or identifier) returns the menu plus its full node tree. '
            . 'A node has: type (' . implode(', ', self::NODE_TYPES) . '), title (the displayed label), and content '
            . '(type-specific reference: category=category_id, cms_page=page_id, cms_block=block_id, product=product_id, '
            . 'custom_url=the URL; wrapper/category_child may omit it). Tree is built with parent_id (a NODE id, not a '
            . 'category id), level and position. delete_menu cascades and needs confirm=true. '
            . 'Menu store scope is set with store_id (array; [0] = All Store Views). Changes clean the menu cache automatically.';
    }

    public function getInputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'action' => [
                    'type'        => 'string',
                    'enum'        => [
                        'list_menus', 'get_menu', 'create_menu', 'update_menu', 'delete_menu',
                        'create_node', 'update_node', 'delete_node', 'move_node',
                    ],
                    'description' => 'Operation to perform.',
                    'default'     => 'list_menus',
                ],
                'menu_id'    => ['type' => 'integer', 'description' => 'Menu id (get_menu/update_menu/delete_menu/create_node).'],
                'identifier' => ['type' => 'string', 'description' => 'Menu identifier — alternative to menu_id for get_menu/create_node, and the identifier for create_menu.'],
                'node_id'    => ['type' => 'integer', 'description' => 'Node id (update_node/delete_node/move_node).'],
                'menu_data'  => [
                    'type'        => 'object',
                    'description' => 'Menu fields for create_menu/update_menu: identifier, title, is_active, css_class.',
                ],
                'store_id' => [
                    'type'        => 'array',
                    'items'       => ['type' => 'integer'],
                    'description' => 'Store-view ids the menu belongs to. [0] = All Store Views. Applied on create_menu/update_menu.',
                ],
                'node_data' => [
                    'type'        => 'object',
                    'description' => 'Node fields for create_node/update_node: type, title, content, parent_id (node id), '
                        . 'position, level, classes, target, image, is_active. Omit position to append.',
                ],
                'parent_id' => ['type' => 'integer', 'description' => 'For move_node: new parent NODE id (0/omit = top level).'],
                'position'  => ['type' => 'integer', 'description' => 'For move_node: position among siblings.'],
                'cascade'   => ['type' => 'boolean', 'description' => 'For delete_node: also delete descendant nodes (default true).'],
                'confirm'   => ['type' => 'boolean', 'description' => 'Required (true) for delete_menu (cascades to all nodes).'],
            ],
            'required' => [],
        ];
    }

    public function execute(array $arguments): array
    {
        if (!$this->moduleManager->isEnabled(self::SNOWDOG_MODULE)) {
            return $this->error('Snowdog_Menu is not installed/enabled; this tool is unavailable on this store.');
        }
        if ($deny = $this->requireAnyResource('Snowdog_Menu::menus')) {
            return $deny;
        }

        $action = $arguments['action'] ?? 'list_menus';

        try {
            return match ($action) {
                'list_menus'  => $this->listMenus(),
                'get_menu'    => $this->getMenu($arguments),
                'create_menu' => $this->saveMenu($arguments, true),
                'update_menu' => $this->saveMenu($arguments, false),
                'delete_menu' => $this->deleteMenu($arguments),
                'create_node' => $this->saveNode($arguments, true),
                'update_node' => $this->saveNode($arguments, false),
                'delete_node' => $this->deleteNode($arguments),
                'move_node'   => $this->moveNode($arguments),
                default       => $this->error(sprintf('Unknown action "%s".', $action)),
            };
        } catch (\Throwable $e) {
            return $this->error('Snowdog menu operation failed: ' . $e->getMessage());
        }
    }

    // --- menus -------------------------------------------------------------

    private function listMenus(): array
    {
        $result = $this->menuRepo()->getList($this->searchCriteriaBuilder->create());
        $items  = [];
        foreach ($result->getItems() as $menu) {
            $items[] = $this->menuToArray($menu);
        }

        return $this->success(['total_count' => $result->getTotalCount(), 'items' => $items]);
    }

    private function getMenu(array $arguments): array
    {
        $menu = $this->resolveMenu($arguments);
        if ($menu === null) {
            return $this->error('Provide "menu_id" or "identifier".');
        }

        $data          = $this->menuToArray($menu);
        $data['nodes'] = $this->buildNodeTree((int)$menu->getId());

        return $this->success($data);
    }

    private function saveMenu(array $arguments, bool $isCreate): array
    {
        $data = $arguments['menu_data'] ?? [];
        if (!is_array($data)) {
            return $this->error('"menu_data" must be an object.');
        }

        if ($isCreate) {
            $menu = $this->menuFactory()->create();
            $identifier = $data['identifier'] ?? $arguments['identifier'] ?? null;
            if (empty($identifier)) {
                return $this->error('"identifier" is required to create a menu.');
            }
            if (empty($data['title'])) {
                return $this->error('menu_data.title is required to create a menu.');
            }
            $menu->setData('identifier', $identifier);
        } else {
            $menu = $this->resolveMenu($arguments);
            if ($menu === null) {
                return $this->error('Provide "menu_id" or "identifier" to update a menu.');
            }
        }

        foreach (['identifier', 'title', 'css_class'] as $field) {
            if (array_key_exists($field, $data)) {
                $menu->setData($field, $data[$field]);
            }
        }
        if (array_key_exists('is_active', $data)) {
            $menu->setData('is_active', $data['is_active'] ? 1 : 0);
        } elseif ($isCreate) {
            $menu->setData('is_active', 1);
        }

        $saved = $this->runSecure(fn() => $this->menuRepo()->save($menu));

        // Store scope: Snowdog\Menu\Model\Menu::saveStores() writes snowmenu_store.
        $stores = null;
        if (isset($arguments['store_id']) && is_array($arguments['store_id'])) {
            $stores = array_map('intval', $arguments['store_id']);
        } elseif ($isCreate) {
            $stores = [0];
        }
        if ($stores !== null && method_exists($saved, 'saveStores')) {
            $saved->saveStores($stores);
        }

        $this->cleanMenuCache((int)$saved->getId());

        return $this->success(array_merge(
            ['message' => $isCreate ? 'Menu created.' : 'Menu updated.'],
            $this->menuToArray($saved)
        ));
    }

    private function deleteMenu(array $arguments): array
    {
        $menu = $this->resolveMenu($arguments);
        if ($menu === null) {
            return $this->error('Provide "menu_id" or "identifier".');
        }
        $id = (int)$menu->getId();

        if (empty($arguments['confirm'])) {
            return $this->error(
                'Deleting a menu removes the menu and ALL its nodes. Re-send with confirm=true to proceed.',
                ['menu_id' => $id, 'identifier' => $menu->getIdentifier(), 'node_count' => count($this->getMenuNodes($id))]
            );
        }

        $this->runSecure(fn() => $this->menuRepo()->delete($menu));
        $this->cleanMenuCache($id);

        return $this->success(['message' => 'Menu deleted.', 'menu_id' => $id]);
    }

    // --- nodes -------------------------------------------------------------

    private function saveNode(array $arguments, bool $isCreate): array
    {
        $data = $arguments['node_data'] ?? [];
        if (!is_array($data)) {
            return $this->error('"node_data" must be an object.');
        }

        if ($isCreate) {
            $menu = $this->resolveMenu($arguments);
            if ($menu === null) {
                return $this->error('create_node requires "menu_id" or "identifier".');
            }
            $menuId = (int)$menu->getId();
            $type   = $data['type'] ?? 'custom_url';
            if (!in_array($type, self::NODE_TYPES, true)) {
                return $this->error('Invalid node type. Allowed: ' . implode(', ', self::NODE_TYPES));
            }
            $node = $this->nodeFactory()->create();
            $node->setData('menu_id', $menuId);
            $node->setData('type', $type);

            $parentId = isset($data['parent_id']) ? (int)$data['parent_id'] : 0;
            $level    = $parentId > 0 ? ($this->getNodeLevel($parentId) + 1) : 0;
            $node->setData('parent_id', $parentId ?: null);
            $node->setData('level', $data['level'] ?? $level);
            $node->setData('position', $data['position'] ?? $this->nextPosition($menuId, $parentId));
            $node->setData('is_active', array_key_exists('is_active', $data) ? ($data['is_active'] ? 1 : 0) : 1);
        } else {
            if (empty($arguments['node_id'])) {
                return $this->error('update_node requires "node_id".');
            }
            $node   = $this->nodeRepo()->getById((int)$arguments['node_id']);
            $menuId = (int)$node->getData('menu_id');
            if (isset($data['type']) && !in_array($data['type'], self::NODE_TYPES, true)) {
                return $this->error('Invalid node type. Allowed: ' . implode(', ', self::NODE_TYPES));
            }
        }

        foreach (['type', 'title', 'content', 'classes', 'target', 'image', 'image_alt_text'] as $field) {
            if (array_key_exists($field, $data)) {
                $node->setData($field, $data[$field]);
            }
        }
        if (array_key_exists('is_active', $data) && !$isCreate) {
            $node->setData('is_active', $data['is_active'] ? 1 : 0);
        }

        $saved = $this->runSecure(fn() => $this->nodeRepo()->save($node));
        $this->cleanMenuCache($menuId);

        return $this->success(array_merge(
            ['message' => $isCreate ? 'Node created.' : 'Node updated.', 'menu_id' => $menuId],
            $this->nodeToArray($saved)
        ));
    }

    private function deleteNode(array $arguments): array
    {
        if (empty($arguments['node_id'])) {
            return $this->error('"node_id" is required.');
        }
        $node    = $this->nodeRepo()->getById((int)$arguments['node_id']);
        $menuId  = (int)$node->getData('menu_id');
        $cascade = !array_key_exists('cascade', $arguments) || $arguments['cascade'];

        $deleted = [];
        $this->runSecure(function () use ($node, $menuId, $cascade, &$deleted) {
            if ($cascade) {
                foreach ($this->collectDescendants($menuId, (int)$node->getId()) as $child) {
                    $deleted[] = (int)$child->getId();
                    $this->nodeRepo()->delete($child);
                }
            }
            $deleted[] = (int)$node->getId();
            $this->nodeRepo()->delete($node);
        });

        $this->cleanMenuCache($menuId);

        return $this->success(['message' => 'Node(s) deleted.', 'menu_id' => $menuId, 'deleted_node_ids' => $deleted]);
    }

    private function moveNode(array $arguments): array
    {
        if (empty($arguments['node_id'])) {
            return $this->error('"node_id" is required.');
        }
        $node     = $this->nodeRepo()->getById((int)$arguments['node_id']);
        $menuId   = (int)$node->getData('menu_id');
        $parentId = isset($arguments['parent_id']) ? (int)$arguments['parent_id'] : 0;

        $level = $parentId > 0 ? ($this->getNodeLevel($parentId) + 1) : 0;
        $node->setData('parent_id', $parentId ?: null);
        $node->setData('level', $level);
        $node->setData('position', $arguments['position'] ?? $this->nextPosition($menuId, $parentId));

        $saved = $this->runSecure(fn() => $this->nodeRepo()->save($node));
        $this->cleanMenuCache($menuId);

        return $this->success(array_merge(['message' => 'Node moved.', 'menu_id' => $menuId], $this->nodeToArray($saved)));
    }

    // --- Snowdog resolution (lazy / soft dependency) -----------------------

    private function menuRepo(): object
    {
        return $this->objectManager->get(\Snowdog\Menu\Api\MenuRepositoryInterface::class);
    }

    private function nodeRepo(): object
    {
        return $this->objectManager->get(\Snowdog\Menu\Api\NodeRepositoryInterface::class);
    }

    private function menuFactory(): object
    {
        return $this->objectManager->get(\Snowdog\Menu\Api\Data\MenuInterfaceFactory::class);
    }

    private function nodeFactory(): object
    {
        return $this->objectManager->get(\Snowdog\Menu\Api\Data\NodeInterfaceFactory::class);
    }

    private function resolveMenu(array $arguments): ?object
    {
        if (!empty($arguments['menu_id'])) {
            $menu = $this->menuRepo()->getById((int)$arguments['menu_id']);

            return $menu->getId() ? $menu : null;
        }
        if (!empty($arguments['identifier'])) {
            $menu = $this->menuRepo()->get($arguments['identifier'], 0);

            return $menu && $menu->getId() ? $menu : null;
        }

        return null;
    }

    /**
     * @return object[]
     */
    private function getMenuNodes(int $menuId): array
    {
        $nodes = $this->nodeRepo()->getByMenu($menuId);

        return is_array($nodes) ? $nodes : iterator_to_array($nodes);
    }

    private function getNodeLevel(int $nodeId): int
    {
        try {
            return (int)$this->nodeRepo()->getById($nodeId)->getData('level');
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function nextPosition(int $menuId, int $parentId): int
    {
        $max = -1;
        foreach ($this->getMenuNodes($menuId) as $n) {
            if ((int)$n->getData('parent_id') === $parentId) {
                $max = max($max, (int)$n->getData('position'));
            }
        }

        return $max + 1;
    }

    /**
     * @return object[]
     */
    private function collectDescendants(int $menuId, int $parentNodeId): array
    {
        $all      = $this->getMenuNodes($menuId);
        $byParent = [];
        foreach ($all as $n) {
            $byParent[(int)$n->getData('parent_id')][] = $n;
        }
        $out   = [];
        $stack = [$parentNodeId];
        while ($stack) {
            $pid = array_pop($stack);
            foreach ($byParent[$pid] ?? [] as $child) {
                $out[]   = $child;
                $stack[] = (int)$child->getId();
            }
        }

        return $out;
    }

    private function buildNodeTree(int $menuId): array
    {
        $byParent = [];
        foreach ($this->getMenuNodes($menuId) as $n) {
            $byParent[(int)$n->getData('parent_id')][] = $n;
        }

        $build = function (int $parentId) use (&$build, $byParent): array {
            $children = $byParent[$parentId] ?? [];
            usort($children, fn($a, $b) => (int)$a->getData('position') <=> (int)$b->getData('position'));
            $out = [];
            foreach ($children as $n) {
                $row             = $this->nodeToArray($n);
                $row['children'] = $build((int)$n->getId());
                $out[]           = $row;
            }

            return $out;
        };

        return $build(0);
    }

    private function cleanMenuCache(int $menuId): void
    {
        try {
            $this->cache->clean([self::MENU_CACHE_TAG . '_' . $menuId, self::MENU_CACHE_TAG]);
        } catch (\Throwable $e) {
            // cache cleaning is best-effort
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function menuToArray(object $menu): array
    {
        $stores = method_exists($menu, 'getStores') ? (array)$menu->getStores() : [];

        return [
            'menu_id'    => (int)$menu->getId(),
            'identifier' => $menu->getData('identifier'),
            'title'      => $menu->getData('title'),
            'is_active'  => (bool)$menu->getData('is_active'),
            'css_class'  => $menu->getData('css_class'),
            'stores'     => array_map('intval', $stores),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function nodeToArray(object $node): array
    {
        return [
            'node_id'   => (int)$node->getId(),
            'menu_id'   => (int)$node->getData('menu_id'),
            'type'      => $node->getData('type'),
            'title'     => $node->getData('title'),
            'content'   => $node->getData('content'),
            'parent_id' => $node->getData('parent_id') !== null ? (int)$node->getData('parent_id') : null,
            'level'     => (int)$node->getData('level'),
            'position'  => (int)$node->getData('position'),
            'classes'   => $node->getData('classes'),
            'target'    => $node->getData('target'),
            'is_active' => (bool)$node->getData('is_active'),
        ];
    }
}
