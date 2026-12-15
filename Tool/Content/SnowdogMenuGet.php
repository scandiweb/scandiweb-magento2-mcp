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
            . 'and its item tree (node ids, type, title, content, parent, position), for the snowdog_menu_* change tools.';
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
        foreach ($this->snowdog->nodes((int)$menu->getId()) as $node) {
            $byParent[(int)$node->getParentId()][] = $node;
        }
        $build = function (int $parentId) use (&$build, $byParent): array {
            $children = $byParent[$parentId] ?? [];
            usort($children, fn($a, $b) => (int)$a->getPosition() <=> (int)$b->getPosition());
            return array_map(fn($n) => SnowdogMenu::nodeArray($n) + ['children' => $build((int)$n->getId())], $children);
        };
        return ToolOutcome::ok(SnowdogMenu::menuArray($menu, $this->snowdog->stores($menu)) + ['nodes' => $build(0)]);
    }
}
