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
use Scandiweb\Mcp\Model\Content\SnowdogTree;

/**
 * All items of a Snowdog menu in one change, and a copy of a menu. The approver reads every difference; the plan and
 * the old rows travel in before_values ("_before"), so Revert restores the menu exactly, and only while nobody
 * changed it since.
 */
class SnowdogTreeTarget implements PreparingTargetInterface, RevertibleActionTargetInterface
{
    public const TYPE = 'snowdog_menu_tree';
    private const LABELS = ['type' => 'type', 'title' => 'title', 'content' => 'content', 'classes' => 'CSS classes', 'target' => 'open in new tab',
        'is_active' => 'enabled', 'hide_if_empty' => 'hide if empty', 'customer_groups' => 'customer groups'];

    public function __construct(
        private readonly SnowdogMenu $snowdog,
        private readonly SnowdogTree $tree,
        private readonly CatalogScope $scope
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

    /**
     * @return array{ref: string, label: string, payload: array, warnings: string[], before: array}
     */
    public function prepare(array $in): array
    {
        $menu = !empty($in['menu_id']) ? $this->snowdog->menu((int)$in['menu_id']) : $this->snowdog->menuByIdentifier((string)($in['menu_identifier'] ?? ''));
        return match ($in['action'] ?? '') {
            'items' => $this->prepareItems($menu, $in),
            'copy' => $this->prepareCopy($menu, $in),
            default => throw new LocalizedException(__('Unknown Snowdog menu action.')),
        };
    }

    private function prepareItems(object $menu, array $in): array
    {
        $menuId = (int)$menu->getId();
        $rows = $this->tree->rows($menuId);
        $plan = $this->tree->plan($rows, (array)($in['items'] ?? []), !empty($in['remove_missing']));
        if (!$plan['create'] && !$plan['update'] && !$plan['delete']) {
            throw new LocalizedException(__('Nothing would change: the menu is already like that.'));
        }
        [$lines, $counts] = $this->describe($rows, $plan);
        array_unshift($lines, sprintf('Menu "%s" (%s, #%d): %s.', $menu->getTitle(), $menu->getIdentifier(), $menuId, implode(', ', $counts)));
        $lines[] = 'Revert puts the whole menu back as it was, while nobody has changed it since.';
        $warnings = [];
        if (!$menu->getIsActive()) {
            $warnings[] = 'The menu itself is disabled, so customers do not see it until it is switched on.';
        }
        if ($plan['delete'] && count($plan['delete']) * 2 >= count($rows)) {
            $warnings[] = sprintf('Deletes %d of the %d items the menu has now.', count($plan['delete']), count($rows));
        }
        $touched = array_flip([...array_keys($plan['update']), ...$plan['delete']]);
        return $this->prepared('items', ['menu_id' => $menuId], $lines, $warnings, sprintf('Menu "%s": %s', $menu->getTitle(), implode(', ', $counts)),
            (string)$menuId, 'puts the whole menu back as it was', ['tree' => SnowdogTree::fingerprint($rows), 'plan' => $plan, 'rows' => array_intersect_key($rows, $touched)]);
    }

    private function prepareCopy(object $menu, array $in): array
    {
        $identifier = trim((string)($in['new_identifier'] ?? ''));
        if (!preg_match('/^[a-zA-Z0-9_-]+$/', $identifier)) {
            throw new LocalizedException(__('new_identifier (a-z, 0-9, "-", "_") is required.'));
        }
        $this->assertFree($identifier);
        $rows = $this->tree->rows((int)$menu->getId());
        $count = count(SnowdogTree::copyPlan($rows)['create']);
        $stores = isset($in['stores']) ? $this->scope->resolveStoreViews((array)$in['stores']) : array_map('intval', $this->snowdog->stores($menu));
        $params = ['menu_id' => (int)$menu->getId(), 'identifier' => $identifier, 'title' => trim((string)($in['title'] ?? '')) ?: $menu->getTitle() . ' (copy)',
            'css_class' => (string)$menu->getCssClass(), 'is_active' => (bool)($in['is_active'] ?? false), 'stores' => $stores];
        return $this->prepared('copy', $params, [
            sprintf('Copies menu "%s" (%s, #%d) with its %d items to a new menu "%s" (identifier %s), %s, in %s.', $menu->getTitle(), $menu->getIdentifier(), $menu->getId(),
                $count, $params['title'], $identifier, $params['is_active'] ? 'enabled' : 'disabled', $this->scope->names($stores, true)),
            'The original menu does not change. The copy shows only where the theme or a widget renders its identifier.',
            'Revert deletes the copy, while nobody has changed it.',
        ], [], sprintf('Copy menu "%s" to "%s"', $menu->getIdentifier(), $identifier), $identifier, 'deletes the copy', ['tree' => SnowdogTree::fingerprint($rows)]);
    }

    private function prepared(string $action, array $params, array $lines, array $warnings, string $label, string $ref, string $undo, array $before): array
    {
        return [
            'ref' => $ref,
            'label' => mb_substr($label, 0, 250),
            'payload' => ['action' => $action, 'params' => $params, 'what_happens' => $lines, 'warnings' => $warnings, 'undo' => $undo],
            'warnings' => $warnings,
            'before' => $before,
        ];
    }

    public function execute(array $payload): mixed
    {
        $p = (array)$payload['params'];
        $before = (array)($payload['_before'] ?? []);
        $menuId = (int)$p['menu_id'];
        $this->snowdog->menu($menuId);
        $rows = $this->tree->rows($menuId);
        if (SnowdogTree::fingerprint($rows) !== ($before['tree'] ?? '')) {
            throw new LocalizedException(__('The menu was changed after this was proposed. Nothing was applied; propose it again.'));
        }
        if ($payload['action'] === 'items') {
            $created = $this->tree->apply($menuId, (array)$before['plan']);
            return ['menu_id' => $menuId, 'created_node_ids' => $created, 'tree' => SnowdogTree::fingerprint($this->tree->rows($menuId))];
        }
        $this->assertFree($p['identifier']);
        $id = $this->tree->copy($p, $rows);
        return ['menu_id' => $id, 'menu' => $this->menuData($id), 'tree' => SnowdogTree::fingerprint($this->tree->rows($id))];
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        $menuId = (int)($result['menu_id'] ?? 0);
        try {
            $menu = $this->menuData($menuId);
        } catch (LocalizedException $e) {
            if ($payload['action'] === 'copy') {
                return ['note' => sprintf('Menu #%d was already deleted.', $menuId)];
            }
            throw $e;
        }
        $changed = SnowdogTree::fingerprint($this->tree->rows($menuId)) !== ($result['tree'] ?? '');
        if ($payload['action'] === 'items') {
            if ($changed) {
                throw new LocalizedException(__('The menu was changed after this was applied, so it is left as it is.'));
            }
            $before = (array)($payload['_before'] ?? []);
            $this->tree->restore($menuId, (array)$before['rows'], array_map('intval', (array)$result['created_node_ids']));
            if (SnowdogTree::fingerprint($this->tree->rows($menuId)) !== $before['tree']) {
                return ['note' => 'Put back, but the menu is not exactly as before; please check it.'];
            }
            return ['note' => sprintf('Menu #%d is back as it was.', $menuId)];
        }
        if ($changed || $menu != ($result['menu'] ?? null)) {
            throw new LocalizedException(__('Menu #%1 was changed after it was created. It is kept; disable it instead.', $menuId));
        }
        $this->snowdog->menuRepository()->deleteById($menuId);
        $this->snowdog->cleanCache($menuId);
        return ['note' => sprintf('Menu #%d deleted.', $menuId)];
    }

    private function menuData(int $id): array
    {
        $menu = $this->snowdog->menu($id);
        return SnowdogMenu::menuArray($menu, $this->snowdog->stores($menu));
    }

    private function assertFree(string $identifier): void
    {
        foreach ($this->snowdog->menus() as $menu) {
            if ((string)$menu->getIdentifier() === $identifier) {
                throw new LocalizedException(__('Menu #%1 already has identifier "%2".', $menu->getId(), $identifier));
            }
        }
    }

    /**
     * Every difference in words.
     *
     * @return array{0: string[], 1: string[]} lines, counts
     */
    private function describe(array $rows, array $plan): array
    {
        $title = static fn(int|string|null $id): string => $id === null || $id === '' ? '' : (string)(
            $plan['create'][$id]['title'] ?? $plan['update'][$id]['title'] ?? $rows[$id]['title'] ?? '#' . $id
        );
        $under = static fn(int|string|null $id): string => $id ? sprintf('under "%s"', $title($id)) : 'at the top level';
        $added = $changed = $moved = $deleted = $reordered = [];
        foreach ($plan['create'] as $item) {
            $extra = [];
            foreach (['classes', 'hide_if_empty', 'customer_groups'] as $field) {
                if (!empty($item[$field])) {
                    $extra[] = self::LABELS[$field] . ' ' . $this->show($field, $item[$field]);
                }
            }
            $added[] = sprintf('Adds "%s" (%s%s) %s%s%s%s.', $item['title'], $item['type'], ($item['content'] ?? '') !== '' ? ': ' . $item['content'] : '', $under($item['parent_id']),
                empty($item['is_active']) ? ', disabled' : '', empty($item['target']) ? '' : ', opens in a new tab', $extra ? ', ' . implode(', ', $extra) : '');
            $reordered[(string)$item['parent_id']] = $item['parent_id'];
        }
        foreach ($plan['update'] as $id => $change) {
            $row = $rows[$id];
            $parts = [];
            foreach (array_intersect_key(self::LABELS, $change) as $field => $label) {
                $parts[] = sprintf('%s %s → %s', $label, $this->show($field, $row[$field]), $this->show($field, $change[$field]));
            }
            if ($parts) {
                $changed[] = sprintf('Changes "%s" (#%d): %s.', $row['title'], $id, implode('; ', $parts));
            }
            if (array_key_exists('parent_id', $change)) {
                $moved[] = sprintf('Moves "%s" (#%d) from %s to %s, with the items kept below it.', $title($id), $id,
                    (int)$row['parent_id'] ? sprintf('under "%s"', $rows[(int)$row['parent_id']]['title'] ?? '#' . $row['parent_id']) : 'the top level',
                    $change['parent_id'] ? $under($change['parent_id']) : 'the top level');
            }
            if (isset($change['position'])) {
                $parent = array_key_exists('parent_id', $change) ? $change['parent_id'] : ((int)$row['parent_id'] ?: null);
                $reordered[(string)$parent] = $parent;
            }
        }
        foreach ($plan['delete'] as $id) {
            $deleted[] = sprintf('Deletes "%s" (#%d, %s%s).', $rows[$id]['title'], $id, $rows[$id]['type'], ($rows[$id]['content'] ?? '') !== '' ? ': ' . $rows[$id]['content'] : '');
        }
        $order = [];
        foreach ($reordered as $parent) {
            $order[] = sprintf('Order %s: %s.', $under($parent), implode(', ', array_map(static fn($id): string => '"' . $title($id) . '"', $this->children($rows, $plan, $parent))));
        }
        $counts = array_filter([
            $added ? count($added) . ' added' : '', $changed ? count($changed) . ' changed' : '', $moved ? count($moved) . ' moved' : '',
            $deleted ? count($deleted) . ' deleted' : '',
        ]) ?: ['new order'];
        return [[...$added, ...$changed, ...$moved, ...array_reverse($deleted), ...$order], array_values($counts)];
    }

    /** @return array<int|string> ids below this parent once the plan is done, in order */
    private function children(array $rows, array $plan, int|string|null $parent): array
    {
        $places = [];
        foreach (array_diff_key($rows, array_flip($plan['delete'])) as $id => $row) {
            $now = ($plan['update'][$id] ?? []) + $row;
            if ((string)($now['parent_id'] ?: '') === (string)$parent) {
                $places[$id] = (int)$now['position'];
            }
        }
        foreach ($plan['create'] as $id => $item) {
            if ((string)$item['parent_id'] === (string)$parent) {
                $places[$id] = (int)$item['position'];
            }
        }
        asort($places);
        return array_keys($places);
    }

    private function show(string $field, mixed $value): string
    {
        return match (true) {
            $field === 'customer_groups' => $value ? implode(', ', (array)$value) : 'everyone',
            in_array($field, ['target', 'is_active', 'hide_if_empty'], true) => $value ? 'yes' : 'no',
            default => $value === null || $value === '' ? '(empty)' : '"' . $value . '"',
        };
    }
}
