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
use Scandiweb\Mcp\Api\RequirementsAwareToolInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\Target\SnowdogTreeTarget;
use Scandiweb\Mcp\Model\Compat\Environment;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Content\SnowdogMenu;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

class SnowdogMenuItemsUpdate extends AbstractActionProposeTool implements RequirementsAwareToolInterface
{
    public function __construct(
        ChangeService $changes,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly SnowdogTreeTarget $target
    ) {
        parent::__construct($changes, $userContext, $config);
    }

    protected function target(): PreparingTargetInterface
    {
        return $this->target;
    }

    protected function input(array $arguments): array
    {
        return ['action' => 'items'] + parent::input($arguments);
    }

    public function toolName(): string
    {
        return 'snowdog_menu_items_update';
    }

    public function toolTitle(): string
    {
        return 'Propose changes to a whole Snowdog menu';
    }

    public function aiGuidance(): string
    {
        return 'Proposes the full item tree of a Snowdog menu in one change: add, edit, move, reorder and delete many items with one approval and one undo. '
            . 'Read the menu with snowdog_menu_get first and give all top-level items in the wanted order. An existing item is {"node_id": 12} plus only the fields to change; '
            . 'a new item has no node_id and needs type and title. "children" holds the items below in order; left out, the children stay as they are; [] means none. '
            . 'Existing items you leave out are refused unless remove_missing is true, which deletes them. Nothing changes until a human approves; Revert puts the whole menu back.';
    }

    public function requirements(): array
    {
        return [Requirement::feature(Environment::SNOWDOG_MENU)];
    }

    public function argumentsSchema(): array
    {
        $fields = [
            'node_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Existing item; leave out for a new one.'],
            'type' => ['type' => 'string', 'description' => implode(', ', SnowdogMenu::NODE_TYPES)],
            'title' => ['type' => 'string', 'maxLength' => 255],
            'content' => ['type' => ['string', 'null'], 'maxLength' => 2000, 'description' => 'Category/product id, CMS page/block id or identifier, or the URL.'],
            'classes' => ['type' => ['string', 'null'], 'maxLength' => 255, 'description' => 'CSS classes'],
            'target' => ['type' => 'boolean', 'description' => 'Open in a new tab.'],
            'is_active' => ['type' => 'boolean'],
            'hide_if_empty' => ['type' => 'boolean'],
            'customer_groups' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'integer', 'minimum' => 0], 'description' => 'Customer group ids that see the item; [] = everyone.'],
            'children' => ['type' => 'array', 'maxItems' => 500, 'items' => ['type' => 'object'], 'description' => 'Items below this one, with the same fields.'],
        ];
        return [
            'type' => 'object',
            'properties' => [
                'menu_id' => ['type' => 'integer', 'minimum' => 1],
                'menu_identifier' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Alternative to menu_id.'],
                'items' => ['type' => 'array', 'maxItems' => 500, 'items' => ['type' => 'object', 'properties' => $fields, 'additionalProperties' => false],
                    'description' => 'All top-level items in the wanted order.'],
                'remove_missing' => ['type' => 'boolean', 'description' => 'true = delete existing items that are not in the list. Default false.'],
                'reason' => self::reasonProperty(),
            ],
            'required' => ['items'],
            'additionalProperties' => false,
        ];
    }
}
