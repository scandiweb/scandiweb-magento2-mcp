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
use Scandiweb\Mcp\Model\Change\Target\SnowdogActionTarget;
use Scandiweb\Mcp\Model\Compat\Environment;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Content\SnowdogMenu;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

/**
 * One tool per action (menu_create, node_create, node_delete), set in di.xml.
 */
class SnowdogMenuAction extends AbstractActionProposeTool implements RequirementsAwareToolInterface
{
    private const TOOLS = [
        'menu_create' => ['snowdog_menu_create', 'Propose a new Snowdog menu',
            'Proposes a new, empty Snowdog menu (identifier, title, CSS class, enabled, store views). Nothing is created until a human approves; Revert deletes it while it is unchanged and empty.'],
        'node_create' => ['snowdog_menu_node_create', 'Propose a new Snowdog menu item',
            'Proposes a new item in a Snowdog menu: type (category = category id, product = product id, cms_page / cms_block = the page or block id or identifier (stored as the identifier, which Snowdog renders by; unknown pages/blocks are refused), custom_url = the URL, wrapper), title, content, parent node (0 = top level), position, CSS classes, open in new tab, enabled. Nothing is created until a human approves; Revert deletes it while it is unchanged and has no children.'],
        'node_delete' => ['snowdog_menu_node_delete', 'Propose deleting a Snowdog menu item',
            'Proposes deleting one Snowdog menu item that has no children. Revert creates it again with the same fields (new id). To only hide it, use snowdog_menu_node_update is_active=false.'],
    ];

    public function __construct(
        ChangeService $changes,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly SnowdogActionTarget $target,
        private readonly string $action = 'node_create'
    ) {
        parent::__construct($changes, $userContext, $config);
    }

    protected function target(): PreparingTargetInterface
    {
        return $this->target;
    }

    protected function input(array $arguments): array
    {
        return ['action' => $this->action] + parent::input($arguments);
    }

    public function toolName(): string
    {
        return self::TOOLS[$this->action][0];
    }

    public function toolTitle(): string
    {
        return self::TOOLS[$this->action][1];
    }

    public function aiGuidance(): string
    {
        return self::TOOLS[$this->action][2];
    }

    public function requirements(): array
    {
        return [Requirement::feature(Environment::SNOWDOG_MENU)];
    }

    public function argumentsSchema(): array
    {
        [$properties, $required] = match ($this->action) {
            'menu_create' => [[
                'identifier' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'css_class' => ['type' => 'string', 'maxLength' => 255],
                'is_active' => ['type' => 'boolean'],
                'stores' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => ['description' => 'Store view code or id'],
                    'description' => 'Default ["all"].'],
            ], ['identifier', 'title']],
            'node_create' => [[
                'menu_id' => ['type' => 'integer', 'minimum' => 1],
                'menu_identifier' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Alternative to menu_id.'],
                'type' => ['type' => 'string', 'enum' => SnowdogMenu::NODE_TYPES],
                'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'content' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Category/product id, CMS page/block id or identifier, or the URL.'],
                'parent_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Parent NODE id; 0 = top level.'],
                'position' => ['type' => 'integer', 'minimum' => 0],
                'classes' => ['type' => 'string', 'maxLength' => 255],
                'target' => ['type' => 'boolean', 'description' => 'Open in a new tab.'],
                'is_active' => ['type' => 'boolean'],
            ], ['type', 'title']],
            default => [['node_id' => ['type' => 'integer', 'minimum' => 1]], ['node_id']],
        };
        return [
            'type' => 'object',
            'properties' => $properties + ['reason' => self::reasonProperty()],
            'required' => $required,
            'additionalProperties' => false,
        ];
    }
}
