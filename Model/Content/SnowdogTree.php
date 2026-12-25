<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Content;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

/**
 * All items of one Snowdog menu as plain rows: read, compare with a wanted tree, save, and put back exactly
 * (same ids). Rows hold every column the installed Snowdog version has, so images, templates and customer groups survive.
 */
class SnowdogTree
{
    public const MAX_ITEMS = 1000;
    private const MAX_DEPTH = 10;
    private const TABLE = 'snowmenu_node';
    private const GROUPS = 'snowmenu_customer';
    private const TIMES = ['creation_time' => 1, 'update_time' => 1];
    /** What an item of the wanted tree may set; place comes from where it stands. */
    private const EDITABLE = ['type', 'title', 'content', 'classes', 'target', 'is_active', 'hide_if_empty', 'customer_groups'];
    private const DEFAULTS = ['content' => null, 'classes' => null, 'target' => '0', 'is_active' => '1', 'customer_groups' => []];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly SnowdogMenu $snowdog,
        private readonly SnowdogNodeContent $content
    ) {
    }

    /** @return array<int, array<string, mixed>> node id => row, parents before children */
    public function rows(int $menuId): array
    {
        $connection = $this->resource->getConnection();
        $rows = [];
        foreach ($connection->fetchAll($connection->select()->from($this->table(self::TABLE))->where('menu_id = ?', $menuId)
            ->order(['level ASC', 'position ASC', 'node_id ASC'])) as $row) {
            $rows[(int)$row['node_id']] = array_map(static fn($v) => $v === null ? null : (string)$v, $row) + ['customer_groups' => []];
        }
        foreach ($this->snowdog->customerGroups(array_keys($rows)) as $nodeId => $groups) {
            $rows[$nodeId]['customer_groups'] = $groups;
        }
        return $rows;
    }

    /** The same tree gives the same text, whoever saved it when. */
    public static function fingerprint(array $rows): string
    {
        ksort($rows);
        return hash('sha256', (string)json_encode(array_map(static function (array $row): array {
            $row = array_diff_key($row, self::TIMES);
            ksort($row);
            return $row;
        }, $rows)));
    }

    /**
     * What has to be done to turn the menu into the wanted tree. Items with node_id are kept and only what is given
     * changes; "children" left out keeps the children as they are; items without node_id are new.
     *
     * @param array<int, array> $rows from rows()
     * @return array{create: array, update: array, delete: int[]}
     * @throws LocalizedException
     */
    public function plan(array $rows, array $items, bool $removeMissing): array
    {
        $explicit = [];
        $this->collectIds($items, $rows, $explicit);
        $columns = [...array_keys($this->resource->getConnection()->describeTable($this->table(self::TABLE))), 'customer_groups'];
        $plan = ['create' => [], 'update' => [], 'delete' => []];
        $placed = [];
        $this->place($items, null, 0, $rows, $explicit, $columns, $plan, $placed);
        if (count($placed) + count($plan['create']) > self::MAX_ITEMS) {
            throw new LocalizedException(__('A menu can have at most %1 items here.', self::MAX_ITEMS));
        }
        $missing = array_values(array_diff(array_keys($rows), array_keys($placed)));
        if ($missing && !$removeMissing) {
            throw new LocalizedException(__(
                'These items of the menu are not in the given list: %1. Add them, or set remove_missing to true to delete them.',
                implode(', ', array_map(static fn(int $id): string => sprintf('#%d "%s"', $id, $rows[$id]['title']), array_slice($missing, 0, 30))) . (count($missing) > 30 ? sprintf(' and %d more', count($missing) - 30) : '')
            ));
        }
        // Children first, so nothing is left hanging if a delete fails.
        $plan['delete'] = array_reverse($missing);
        return $plan;
    }

    /** Every item of another menu as new items, with all their columns. Items whose parent is gone are not shown by Snowdog and stay out. */
    public static function copyPlan(array $rows): array
    {
        $create = [];
        $walk = static function (int $parent, int $level) use (&$walk, &$create, $rows): void {
            foreach ($rows as $id => $row) {
                if ((int)$row['parent_id'] === $parent && !isset($create['new' . $id])) {
                    $create['new' . $id] = ['copy_of' => $id, 'parent_id' => $parent ? 'new' . $parent : null, 'level' => (string)$level]
                        + array_diff_key($row, self::TIMES + ['node_id' => 1, 'menu_id' => 1]);
                    $walk($id, $level + 1);
                }
            }
        };
        $walk(0, 0);
        return ['create' => $create, 'update' => [], 'delete' => []];
    }

    /**
     * Saves through Snowdog's own models, all or nothing.
     *
     * @return int[] ids of the new items
     */
    public function apply(int $menuId, array $plan): array
    {
        return $this->transaction($menuId, function () use ($menuId, $plan): array {
            $ids = [];
            foreach ($plan['create'] as $key => $data) {
                $node = $this->snowdog->newNode();
                $source = $data['copy_of'] ?? null;
                $groups = (array)$data['customer_groups'];
                unset($data['copy_of'], $data['customer_groups']);
                if ($data['parent_id'] !== null) {
                    $data['parent_id'] = $ids[$data['parent_id']] ?? (int)$data['parent_id'];
                }
                $node->addData($data)->setMenuId($menuId);
                if ($source !== null && !empty($data['image'])) {
                    $this->snowdog->copyImage($this->snowdog->node((int)$source), $node);
                }
                $ids[$key] = (int)$this->snowdog->saveNode($node, $groups)->getId();
            }
            foreach ($plan['update'] as $id => $data) {
                $node = $this->snowdog->node((int)$id);
                $groups = isset($data['customer_groups']) ? (array)$data['customer_groups'] : null;
                unset($data['customer_groups']);
                if (array_key_exists('parent_id', $data) && $data['parent_id'] !== null) {
                    $data['parent_id'] = $ids[$data['parent_id']] ?? (int)$data['parent_id'];
                }
                $this->snowdog->saveNode($node->addData($data), $groups);
            }
            foreach ($plan['delete'] as $id) {
                $this->snowdog->nodeRepository()->delete($this->snowdog->node((int)$id));
            }
            return array_values($ids);
        });
    }

    /** @return int id of the new menu */
    public function copy(array $menu, array $rows): int
    {
        $connection = $this->resource->getConnection();
        $connection->beginTransaction();
        try {
            $copy = $this->snowdog->newMenu();
            $copy->setIdentifier($menu['identifier'])->setTitle($menu['title'])->setCssClass($menu['css_class'])->setIsActive((int)$menu['is_active']);
            $copy = $this->snowdog->menuRepository()->save($copy);
            $copy->saveStores(array_map('intval', $menu['stores']));
            $id = (int)$copy->getId();
            $this->apply($id, self::copyPlan($rows));
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        return $id;
    }

    /**
     * Puts rows back as they were, with their old ids, and removes the given new ones. Written to the tables directly,
     * because a Snowdog model cannot be saved under an id that no longer exists.
     *
     * @param array<int, array> $rows changed and deleted rows with their old values
     * @param int[] $created
     */
    public function restore(int $menuId, array $rows, array $created = []): void
    {
        $this->transaction($menuId, function () use ($menuId, $rows, $created): void {
            $connection = $this->resource->getConnection();
            if ($created) {
                $connection->delete($this->table(self::TABLE), ['node_id IN (?)' => $created, 'menu_id = ?' => $menuId]);
            }
            $columns = $connection->describeTable($this->table(self::TABLE));
            $taken = $rows ? $connection->fetchCol($connection->select()->from($this->table(self::TABLE), ['node_id'])
                ->where('node_id IN (?)', array_keys($rows))->where('menu_id <> ?', $menuId)) : [];
            if ($taken) {
                throw new LocalizedException(__('Item ids %1 belong to another menu now.', implode(', ', $taken)));
            }
            foreach ($rows as $id => $row) {
                $connection->insertOnDuplicate($this->table(self::TABLE), array_intersect_key($row, $columns));
                if ($connection->isTableExists($this->table(self::GROUPS))) {
                    $connection->delete($this->table(self::GROUPS), ['node_id = ?' => (int)$id]);
                    foreach ((array)$row['customer_groups'] as $group) {
                        $connection->insert($this->table(self::GROUPS), ['node_id' => (int)$id, 'group_id' => (int)$group]);
                    }
                }
            }
        });
    }

    private function transaction(int $menuId, callable $work): mixed
    {
        $connection = $this->resource->getConnection();
        $connection->beginTransaction();
        try {
            $out = $work();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        $this->snowdog->cleanCache($menuId);
        return $out;
    }

    /** @param array<int, true> $explicit */
    private function collectIds(array $items, array $rows, array &$explicit, int $depth = 1): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new LocalizedException(__('A menu can be at most %1 levels deep here.', self::MAX_DEPTH));
        }
        if (!array_is_list($items)) {
            throw new LocalizedException(__('items and children must be lists.'));
        }
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new LocalizedException(__('Every menu item must be an object.'));
            }
            if ($unknown = array_diff(array_keys($item), [...self::EDITABLE, 'node_id', 'children'])) {
                throw new LocalizedException(__('Unknown menu item fields: %1. Allowed: %2. The place of an item is where it stands in the list.', implode(', ', $unknown), 'node_id, children, ' . implode(', ', self::EDITABLE)));
            }
            if (isset($item['node_id'])) {
                $id = is_int($item['node_id']) ? $item['node_id'] : 0;
                if (!isset($rows[$id])) {
                    throw new LocalizedException(__('Item #%1 is not in this menu.', is_scalar($item['node_id']) ? $item['node_id'] : '?'));
                }
                if (isset($explicit[$id])) {
                    throw new LocalizedException(__('Item #%1 is listed twice.', $id));
                }
                $explicit[$id] = true;
            }
            if (isset($item['children'])) {
                if (!is_array($item['children'])) {
                    throw new LocalizedException(__('items and children must be lists.'));
                }
                $this->collectIds($item['children'], $rows, $explicit, $depth + 1);
            }
        }
    }

    /** @param int|string|null $parent node id, "new1" or null for the top level */
    private function place(array $items, int|string|null $parent, int $level, array $rows, array $explicit, array $columns, array &$plan, array &$placed): void
    {
        if ($level >= self::MAX_DEPTH) {
            throw new LocalizedException(__('A menu can be at most %1 levels deep here.', self::MAX_DEPTH));
        }
        $positions = $this->positions($items, $parent, $rows);
        foreach ($items as $i => $item) {
            $id = $item['node_id'] ?? null;
            $place = ['parent_id' => $parent, 'level' => (string)$level, 'position' => (string)$positions[$i]];
            if ($id === null) {
                $key = 'new' . (count($plan['create']) + 1);
                $plan['create'][$key] = $place + $this->values($item, null, $columns) + self::DEFAULTS;
                $this->place((array)($item['children'] ?? []), $key, $level + 1, $rows, $explicit, $columns, $plan, $placed);
                continue;
            }
            $row = $rows[$id];
            $placed[$id] = true;
            $values = $this->values($item, $row, $columns);
            $change = array_filter($place + $values, static fn($value, $field): bool => $field === 'parent_id'
                ? (string)$value !== (string)((int)$row['parent_id'] ?: '') : $value !== $row[$field], ARRAY_FILTER_USE_BOTH);
            if ($change) {
                $plan['update'][$id] = $change;
            }
            $children = $item['children'] ?? null;
            if ($children === null) {
                $children = [];
                foreach ($rows as $childId => $child) {
                    if ((int)$child['parent_id'] === $id && !isset($explicit[$childId])) {
                        $children[] = ['node_id' => $childId];
                    }
                }
            }
            $this->place($children, $id, $level + 1, $rows, $explicit, $columns, $plan, $placed);
        }
    }

    /** Old numbers stay when they already give the wanted order. */
    private function positions(array $items, int|string|null $parent, array $rows): array
    {
        $old = [];
        $last = [-1, 0];
        foreach ($items as $item) {
            $row = isset($item['node_id']) ? $rows[$item['node_id']] : null;
            $rank = [(int)($row['position'] ?? 0), (int)($item['node_id'] ?? 0)];
            if ($row === null || (string)((int)$row['parent_id'] ?: '') !== (string)$parent || $rank <= $last) {
                return array_keys($items);
            }
            $old[] = $rank[0];
            $last = $rank;
        }
        return $old;
    }

    /** The given fields, checked and in the form the table holds them. */
    private function values(array $item, ?array $row, array $columns): array
    {
        if ($lacks = array_diff(array_intersect(array_keys($item), self::EDITABLE), $columns)) {
            throw new LocalizedException(__('The installed Snowdog Menu version has no %1.', implode(', ', $lacks)));
        }
        $out = [];
        foreach (array_intersect_key($item, array_flip(self::EDITABLE)) as $field => $value) {
            if ($field === 'customer_groups') {
                $out[$field] = $this->groups($value);
            } elseif (in_array($field, ['target', 'is_active', 'hide_if_empty'], true)) {
                if (!is_bool($value)) {
                    throw new LocalizedException(__('%1 must be true or false.', $field));
                }
                $out[$field] = (string)(int)$value;
                if ($field === 'target' && !$value && $row !== null && $row['target'] === null) {
                    unset($out[$field]);
                }
            } elseif ($value !== null && !is_scalar($value)) {
                throw new LocalizedException(__('%1 must be a text.', $field));
            } elseif ($row === null || (string)$value !== (string)$row[$field]) {
                $out[$field] = $value === null ? null : trim((string)$value);
            }
        }
        $title = $out['title'] ?? ($row['title'] ?? '');
        if ($title === '' && ($row === null || array_key_exists('title', $out))) {
            throw new LocalizedException(__('Every menu item needs a title.'));
        }
        $type = $out['type'] ?? ($row['type'] ?? '');
        if (($row === null || isset($out['type'])) && !in_array($type, SnowdogMenu::NODE_TYPES, true)) {
            throw new LocalizedException(__('"%1": type must be one of %2.', $title, implode(', ', SnowdogMenu::NODE_TYPES)));
        }
        if (mb_strlen((string)($out['classes'] ?? '')) > 255 || mb_strlen($title) > 255) {
            throw new LocalizedException(__('"%1": title and classes can have at most 255 characters.', mb_substr($title, 0, 60)));
        }
        // A broken old value must not block an edit that leaves it alone.
        if ($row === null || array_key_exists('content', $out) || $type !== $row['type']) {
            try {
                $out['content'] = $this->content->normalise($type, array_key_exists('content', $out) ? $out['content'] : ($row['content'] ?? null));
            } catch (LocalizedException $e) {
                throw new LocalizedException(__('"%1": %2', $title, $e->getMessage()));
            }
        }
        return $out;
    }

    /** @return int[] */
    private function groups(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || array_filter($value, static fn($id): bool => !is_int($id))) {
            throw new LocalizedException(__('customer_groups must be a list of customer group ids; an empty list shows the item to everyone.'));
        }
        $value = array_values(array_unique($value));
        sort($value);
        if ($value) {
            $connection = $this->resource->getConnection();
            if (!$connection->isTableExists($this->table(self::GROUPS))) {
                throw new LocalizedException(__('The installed Snowdog Menu version has no %1.', 'customer_groups'));
            }
            $known = array_map('intval', $connection->fetchCol($connection->select()->from($this->table('customer_group'), ['customer_group_id'])));
            if ($unknown = array_diff($value, $known)) {
                throw new LocalizedException(__('No customer group with id %1.', implode(', ', $unknown)));
            }
        }
        return $value;
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }
}
