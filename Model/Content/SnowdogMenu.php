<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Content;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Indexer\CacheContextFactory;
use Magento\Framework\ObjectManagerInterface;
use Scandiweb\Mcp\Model\Compat\Environment;

/**
 * Snowdog menus (Snowdog_Menu: snowmenu_menu, snowmenu_node). Optional module: its classes are resolved at runtime
 * only after the module check, never as constructor types. Snowdog exposes no REST write endpoints; changes go
 * through its repositories. Built from the snowdog/module-menu source (Api/MenuRepositoryInterface, NodeRepositoryInterface);
 * not tested on a live store.
 */
class SnowdogMenu
{
    public const MODULE = 'Snowdog_Menu';
    public const ACL = 'Snowdog_Menu::menus';
    public const NODE_TYPES = ['category', 'category_child', 'product', 'cms_page', 'cms_block', 'custom_url', 'wrapper'];
    private const MENU_TAG = 'snowdog_menu_menu';

    public function __construct(
        private readonly Environment $environment,
        private readonly ObjectManagerInterface $objectManager,
        private readonly CacheInterface $cache,
        private readonly CacheContextFactory $cacheContextFactory,
        private readonly EventManager $eventManager
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->environment->has(Environment::SNOWDOG_MENU);
    }

    public function unavailableReason(): string
    {
        return $this->environment->missingFeatureReason(Environment::SNOWDOG_MENU);
    }

    public function menuRepository(): object
    {
        return $this->get('Snowdog\Menu\Api\MenuRepositoryInterface');
    }

    public function nodeRepository(): object
    {
        return $this->get('Snowdog\Menu\Api\NodeRepositoryInterface');
    }

    public function newMenu(): object
    {
        return $this->get('Snowdog\Menu\Api\Data\MenuInterfaceFactory')->create();
    }

    public function newNode(): object
    {
        return $this->get('Snowdog\Menu\Api\Data\NodeInterfaceFactory')->create();
    }

    /**
     * @return object[] every menu
     */
    public function menus(): array
    {
        $criteria = $this->objectManager->create(\Magento\Framework\Api\SearchCriteriaBuilder::class)->create();
        return array_values((array)$this->menuRepository()->getList($criteria)->getItems());
    }

    public function menu(int $id): object
    {
        try {
            return $this->menuRepository()->getById($id);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No Snowdog menu with id %1.', $id));
        }
    }

    public function menuByIdentifier(string $identifier): object
    {
        foreach ($this->menus() as $menu) {
            if ((string)$menu->getIdentifier() === $identifier) {
                return $menu;
            }
        }
        throw new LocalizedException(__('No Snowdog menu with identifier "%1".', $identifier));
    }

    public function node(int $id): object
    {
        try {
            return $this->nodeRepository()->getById($id);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No Snowdog menu node with id %1.', $id));
        }
    }

    /**
     * @return object[] nodes of the menu, by level, parent, position
     */
    public function nodes(int $menuId): array
    {
        return array_values((array)$this->nodeRepository()->getByMenu($menuId));
    }

    /**
     * @return int[] ids of every node below $nodeId
     */
    public function descendants(int $menuId, int $nodeId): array
    {
        $byParent = [];
        foreach ($this->nodes($menuId) as $node) {
            $byParent[(int)$node->getParentId()][] = (int)$node->getId();
        }
        $out = [];
        $stack = [$nodeId];
        while ($stack) {
            foreach ($byParent[array_pop($stack)] ?? [] as $child) {
                $out[] = $child;
                $stack[] = $child;
            }
        }
        return $out;
    }

    public function stores(object $menu): array
    {
        $stores = array_map('intval', method_exists($menu, 'getStores') ? (array)$menu->getStores() : []);
        sort($stores);
        return $stores;
    }

    /**
     * Menu blocks are cached by Snowdog's tags in block_html and the full page cache.
     */
    public function cleanCache(int $menuId): void
    {
        $this->cache->clean([self::MENU_TAG, self::MENU_TAG . '_' . $menuId]);
        $context = $this->cacheContextFactory->create();
        $context->registerEntities(self::MENU_TAG, [$menuId]);
        $this->eventManager->dispatch('clean_cache_by_tags', ['object' => $context]);
    }

    public static function menuArray(object $menu, array $stores): array
    {
        return [
            'menu_id' => (int)$menu->getId(),
            'identifier' => $menu->getIdentifier(),
            'title' => $menu->getTitle(),
            'is_active' => (bool)$menu->getIsActive(),
            'css_class' => $menu->getCssClass(),
            'stores' => $stores,
        ];
    }

    public static function nodeArray(object $node): array
    {
        return [
            'node_id' => (int)$node->getId(),
            'type' => $node->getType(),
            'title' => $node->getTitle(),
            'content' => $node->getContent(),
            'parent_id' => $node->getParentId() !== null ? (int)$node->getParentId() : null,
            'level' => (int)$node->getLevel(),
            'position' => (int)$node->getPosition(),
            'classes' => $node->getClasses(),
            'target' => (bool)$node->getTarget(),
            'is_active' => (bool)$node->getIsActive(),
        ];
    }

    private function get(string $class): object
    {
        if (!$this->isAvailable()) {
            throw new LocalizedException(__($this->unavailableReason()));
        }
        return $this->objectManager->get($class);
    }
}
