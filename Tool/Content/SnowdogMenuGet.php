<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Content;

use Scandiweb\Mcp\Api\Data\Requirement;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RequirementsAwareToolInterface;
use Scandiweb\Mcp\Model\Compat\Environment;
use Scandiweb\Mcp\Model\Content\SnowdogMenu;

class SnowdogMenuGet implements RequirementsAwareToolInterface
{
    public function __construct(private readonly SnowdogMenu $snowdog)
    {
    }

    public function toolName(): string
    {
        return 'snowdog_menu_get';
    }

    public function toolTitle(): string
    {
        return 'Snowdog menus';
    }

    public function aiGuidance(): string
    {
        return 'Without arguments: every Snowdog menu (id, identifier, title, enabled, store views). With menu_id or identifier: that menu '
            . 'and its item tree (node ids, type, title, content, parent, position, customer_groups when limited), for the snowdog_menu_* change tools. '
            . 'To rebuild a menu or change many items at once use snowdog_menu_items_update; to start from a copy, snowdog_menu_copy.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'menu_id' => ['type' => 'integer', 'minimum' => 1],
                'identifier' => ['type' => 'string', 'maxLength' => 255],
            ],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return SnowdogMenu::ACL;
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function requirements(): array
    {
        return [Requirement::feature(Environment::SNOWDOG_MENU)];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        if (empty($arguments['menu_id']) && empty($arguments['identifier'])) {
            $menus = array_map(fn($m) => SnowdogMenu::menuArray($m, $this->snowdog->stores($m)), $this->snowdog->menus());
            return ToolOutcome::ok(['count' => count($menus), 'menus' => $menus]);
        }
        $menu = !empty($arguments['menu_id']) ? $this->snowdog->menu((int)$arguments['menu_id']) : $this->snowdog->menuByIdentifier((string)$arguments['identifier']);
        $byParent = [];
        $nodes = [];
        foreach ($this->snowdog->nodes((int)$menu->getId()) as $node) {
            $byParent[(int)$node->getParentId()][] = $node;
            $nodes[(int)$node->getId()] = $node;
        }
        $groups = $this->snowdog->customerGroups(array_keys($nodes));
        $lost = $nodes;
        $build = function (int $parentId) use (&$build, &$lost, $byParent, $groups): array {
            $children = $byParent[$parentId] ?? [];
            usort($children, fn($a, $b) => (int)$a->getPosition() <=> (int)$b->getPosition());
            $out = [];
            foreach ($children as $n) {
                $id = (int)$n->getId();
                unset($lost[$id]);
                $out[] = SnowdogMenu::nodeArray($n) + (isset($groups[$id]) ? ['customer_groups' => $groups[$id]] : []) + ['children' => $build($id)];
            }
            return $out;
        };
        $result = SnowdogMenu::menuArray($menu, $this->snowdog->stores($menu)) + ['nodes' => $build(0)];
        if ($lost) {
            $result['items_without_parent'] = ['note' => 'Their parent item no longer exists, so the shop does not show them.', 'nodes' => array_values(array_map([SnowdogMenu::class, 'nodeArray'], $lost))];
        }
        return ToolOutcome::ok($result);
    }
}
