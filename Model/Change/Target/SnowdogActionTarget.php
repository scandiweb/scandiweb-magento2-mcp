<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;
use Scandiweb\Mcp\Model\Content\SnowdogMenu;
use Scandiweb\Mcp\Model\Content\SnowdogNodeContent;
use Scandiweb\Mcp\Model\Content\SnowdogTree;

/**
 * Snowdog menu actions with a clean opposite: create a menu (Revert deletes it while unchanged and empty), create a
 * node (Revert deletes it while unchanged and childless), delete a node without children (Revert creates it again
 * exactly as it was). Whole item trees: SnowdogTreeTarget. Deleting whole menus is not offered.
 */
class SnowdogActionTarget implements PreparingTargetInterface, RevertibleActionTargetInterface
{
    public const TYPE = 'snowdog_menu_action';
    private const NODE_FIELDS = ['type', 'title', 'content', 'classes', 'target', 'is_active', 'parent_id', 'position', 'level'];

    public function __construct(
        private readonly SnowdogMenu $snowdog,
        private readonly CatalogScope $scope,
        private readonly SnowdogNodeContent $content,
        private readonly SnowdogTree $tree
    ) {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return SnowdogMenu::ACL;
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
        return [SnowdogMenu::ACL];
    }

    public function isRevertible(array $payload): bool
    {
        return true;
    }

    public function getRevertAclResourcesFor(array $payload): array
    {
        return [SnowdogMenu::ACL];
    }

    public function prepare(array $in): array
    {
        return match ($in['action'] ?? '') {
            'menu_create' => $this->prepareMenu($in),
            'node_create' => $this->prepareNode($in),
            'node_delete' => $this->prepareDelete($in),
            default => throw new LocalizedException(__('Unknown Snowdog menu action.')),
        };
    }

    private function prepareMenu(array $in): array
    {
        $identifier = trim((string)($in['identifier'] ?? ''));
        $title = trim((string)($in['title'] ?? ''));
        if ($identifier === '' || $title === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $identifier)) {
            throw new LocalizedException(__('identifier (a-z, 0-9, "-", "_") and title are required.'));
        }
        foreach ($this->snowdog->menus() as $menu) {
            if ((string)$menu->getIdentifier() === $identifier) {
                throw new LocalizedException(__('Menu #%1 already has identifier "%2".', $menu->getId(), $identifier));
            }
        }
        $stores = $this->scope->resolveStoreViews((array)($in['stores'] ?? ['all']));
        $params = ['identifier' => $identifier, 'title' => $title, 'css_class' => (string)($in['css_class'] ?? 'menu'),
            'is_active' => (bool)($in['is_active'] ?? true), 'stores' => $stores];
        return $this->prepared('menu_create', $params, [
            sprintf('Creates Snowdog menu "%s" (identifier %s), %s, in %s, with no items.', $title, $identifier, $params['is_active'] ? 'enabled' : 'disabled', $this->scope->names($stores, true)),
            'It shows only where the theme or a widget renders this identifier.',
            'Revert deletes the menu again while it is unchanged and has no items.',
        ], sprintf('Create menu "%s"', $identifier), $identifier, 'deletes the menu again if it is unchanged and has no items');
    }

    private function prepareNode(array $in): array
    {
        $menu = isset($in['menu_id']) ? $this->snowdog->menu((int)$in['menu_id']) : $this->snowdog->menuByIdentifier((string)($in['menu_identifier'] ?? ''));
        $type = (string)($in['type'] ?? 'custom_url');
        if (!in_array($type, SnowdogMenu::NODE_TYPES, true)) {
            throw new LocalizedException(__('type must be one of %1.', implode(', ', SnowdogMenu::NODE_TYPES)));
        }
        $title = trim((string)($in['title'] ?? ''));
        if ($title === '') {
            throw new LocalizedException(__('title is required.'));
        }
        $parentId = (int)($in['parent_id'] ?? 0);
        $level = 0;
        $siblings = [];
        $parentActive = true;
        foreach ($this->snowdog->nodes((int)$menu->getId()) as $node) {
            if ((int)$node->getId() === $parentId) {
                $level = (int)$node->getLevel() + 1;
                $parentActive = (bool)$node->getIsActive();
            }
            if ((int)$node->getParentId() === $parentId) {
                $siblings[] = (int)$node->getPosition();
            }
        }
        if ($parentId && $level === 0) {
            throw new LocalizedException(__('Node #%1 is not in menu #%2.', $parentId, $menu->getId()));
        }
        $params = [
            'menu_id' => (int)$menu->getId(),
            'type' => $type,
            'title' => $title,
            'content' => $this->content->normalise($type, $in['content'] ?? null),
            'classes' => isset($in['classes']) ? (string)$in['classes'] : null,
            'target' => (bool)($in['target'] ?? false),
            'is_active' => (bool)($in['is_active'] ?? true),
            'parent_id' => $parentId ?: null,
            'level' => $level,
            'position' => isset($in['position']) ? (int)$in['position'] : ($siblings ? max($siblings) + 1 : 0),
        ];
        return $this->prepared('node_create', $params, [
            sprintf('Adds item "%s" (%s%s) to menu "%s" (#%d), %s, position %d.', $title, $type, $params['content'] !== null ? ': ' . $params['content'] : '',
                $menu->getTitle(), $menu->getId(), $parentId ? 'under node #' . $parentId : 'at the top level', $params['position']),
            match (true) {
                !$params['is_active'] => 'Disabled.',
                !$menu->getIsActive() => 'Enabled, but the menu itself is disabled, so customers do not see it until the menu is switched on.',
                !$parentActive => sprintf('Enabled, but its parent node #%d is disabled, so customers do not see it until the parent is switched on.', $parentId),
                default => 'Visible as soon as it is approved.',
            },
            'Revert deletes the item again while it is unchanged and has no children.',
        ], sprintf('Add menu item "%s"', mb_substr($title, 0, 150)), $title, 'deletes the item again if it is unchanged and has no children');
    }

    private function prepareDelete(array $in): array
    {
        $node = $this->snowdog->node((int)($in['node_id'] ?? 0));
        if ($this->snowdog->descendants((int)$node->getMenuId(), (int)$node->getId())) {
            throw new LocalizedException(__('Node #%1 has children; delete or move them first (only single items can be deleted).', $node->getId()));
        }
        $params = ['node_id' => (int)$node->getId(), 'menu_id' => (int)$node->getMenuId(), 'node' => $this->nodeData($node),
            'row' => $this->tree->rows((int)$node->getMenuId())[(int)$node->getId()] ?? null];
        return $this->prepared('node_delete', $params, [
            sprintf('Deletes item "%s" (#%d, %s) from menu #%d.', $node->getTitle(), $node->getId(), $node->getType(), $node->getMenuId()),
            'To only hide it, set is_active false with snowdog_menu_node_update instead.',
            'Revert puts the item back exactly as it was.',
        ], sprintf('Delete menu item #%d', $node->getId()), (string)$node->getId(), 'puts the item back as it was');
    }

    private function prepared(string $action, array $params, array $lines, string $label, string $ref, string $undo): array
    {
        return [
            'ref' => mb_substr($ref, 0, 200),
            'label' => mb_substr($label, 0, 250),
            'payload' => ['action' => $action, 'params' => $params, 'what_happens' => $lines, 'warnings' => [], 'undo' => $undo],
            'warnings' => [],
        ];
    }

    public function execute(array $payload): mixed
    {
        $p = (array)$payload['params'];
        switch ($payload['action']) {
            case 'menu_create':
                $menu = $this->snowdog->newMenu();
                $menu->setIdentifier($p['identifier'])->setTitle($p['title'])->setCssClass($p['css_class'])->setIsActive((int)$p['is_active']);
                $menu = $this->snowdog->menuRepository()->save($menu);
                $menu->saveStores(array_map('intval', $p['stores']));
                $this->snowdog->cleanCache((int)$menu->getId());
                return ['menu_id' => (int)$menu->getId(), 'snapshot' => $this->menuSnapshot((int)$menu->getId())];
            case 'node_create':
                $this->snowdog->menu((int)$p['menu_id']);
                $id = $this->createNode((int)$p['menu_id'], $p);
                return ['node_id' => $id, 'snapshot' => $this->nodeData($this->snowdog->node($id))];
            case 'node_delete':
                $node = $this->snowdog->node((int)$p['node_id']);
                if ($this->nodeData($node) != $p['node']) {
                    throw new LocalizedException(__('Item #%1 was changed after the deletion was proposed; nothing was deleted.', $p['node_id']));
                }
                if ($this->snowdog->descendants((int)$p['menu_id'], (int)$p['node_id'])) {
                    throw new LocalizedException(__('Item #%1 has children now; nothing was deleted.', $p['node_id']));
                }
                $this->snowdog->nodeRepository()->delete($node);
                $this->snowdog->cleanCache((int)$p['menu_id']);
                return ['deleted_node_id' => (int)$p['node_id']];
        }
        throw new LocalizedException(__('Unknown Snowdog menu action.'));
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        $p = (array)$payload['params'];
        switch ($payload['action']) {
            case 'menu_create':
                $id = (int)($result['menu_id'] ?? 0);
                try {
                    $now = $this->menuSnapshot($id);
                } catch (LocalizedException) {
                    return ['note' => sprintf('Menu #%d was already deleted.', $id)];
                }
                if ($now !== ($result['snapshot'] ?? null)) {
                    throw new LocalizedException(__('Menu #%1 was changed after it was created. It is kept; disable it instead.', $id));
                }
                if ($this->snowdog->nodes($id)) {
                    throw new LocalizedException(__('Menu #%1 has items now. It is kept; disable it instead.', $id));
                }
                $this->snowdog->menuRepository()->deleteById($id);
                $this->snowdog->cleanCache($id);
                return ['note' => sprintf('Menu #%d deleted.', $id)];
            case 'node_create':
                $id = (int)($result['node_id'] ?? 0);
                try {
                    $node = $this->snowdog->node($id);
                } catch (LocalizedException) {
                    return ['note' => sprintf('Item #%d was already deleted.', $id)];
                }
                if ($this->nodeData($node) != ($result['snapshot'] ?? null)) {
                    throw new LocalizedException(__('Item #%1 was changed after it was created. It is kept; disable it instead.', $id));
                }
                if ($this->snowdog->descendants((int)$node->getMenuId(), $id)) {
                    throw new LocalizedException(__('Item #%1 has children now. It is kept.', $id));
                }
                $this->snowdog->nodeRepository()->delete($node);
                $this->snowdog->cleanCache((int)$node->getMenuId());
                return ['note' => sprintf('Item #%d deleted.', $id)];
            case 'node_delete':
                $data = (array)$p['node'];
                if (!empty($data['parent_id'])) {
                    $this->snowdog->node((int)$data['parent_id']);
                }
                if (!empty($p['row'])) {
                    $this->tree->restore((int)$p['menu_id'], [(int)$p['node_id'] => $p['row']]);
                    return ['note' => sprintf('Item "%s" is back as #%d.', $data['title'], $p['node_id'])];
                }
                // Proposed before 2.4.11, without the full row.
                $id = $this->createNode((int)$p['menu_id'], $data);
                return ['note' => sprintf('Item "%s" created again as #%d.', $data['title'], $id)];
        }
        throw new LocalizedException(__('Unknown Snowdog menu action.'));
    }

    private function createNode(int $menuId, array $data): int
    {
        $node = $this->snowdog->newNode();
        $node->setMenuId($menuId);
        foreach (self::NODE_FIELDS as $field) {
            $value = $data[$field] ?? null;
            $node->setData($field, is_bool($value) ? (int)$value : $value);
        }
        $id = (int)$this->snowdog->nodeRepository()->save($node)->getId();
        $this->snowdog->cleanCache($menuId);
        return $id;
    }

    private function nodeData(object $node): array
    {
        $data = [];
        foreach (self::NODE_FIELDS as $field) {
            $value = $node->getData($field);
            $data[$field] = $value === null ? null : (string)$value;
        }
        $data['target'] = (bool)$data['target'];
        $data['is_active'] = (bool)$data['is_active'];
        return $data;
    }

    private function menuSnapshot(int $id): array
    {
        $menu = $this->snowdog->menu($id);
        return [
            'identifier' => (string)$menu->getIdentifier(),
            'title' => (string)$menu->getTitle(),
            'css_class' => (string)$menu->getCssClass(),
            'is_active' => (bool)$menu->getIsActive(),
            'stores' => $this->snowdog->stores($menu),
            'update_time' => (string)$menu->getUpdateTime(),
        ];
    }
}
