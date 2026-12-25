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
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

class SnowdogMenuCopy extends AbstractActionProposeTool implements RequirementsAwareToolInterface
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
        return ['action' => 'copy'] + parent::input($arguments);
    }

    public function toolName(): string
    {
        return 'snowdog_menu_copy';
    }

    public function toolTitle(): string
    {
        return 'Propose a copy of a Snowdog menu';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a copy of a Snowdog menu with all its items under a new identifier, for example to prepare a seasonal menu. The copy is disabled unless is_active is true. '
            . 'Nothing is created until a human approves; Revert deletes the copy while it is unchanged.';
    }

    public function requirements(): array
    {
        return [Requirement::feature(Environment::SNOWDOG_MENU)];
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'menu_id' => ['type' => 'integer', 'minimum' => 1],
                'menu_identifier' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Alternative to menu_id.'],
                'new_identifier' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'title' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Default: the old title and "(copy)".'],
                'is_active' => ['type' => 'boolean', 'description' => 'Default false.'],
                'stores' => ['type' => 'array', 'maxItems' => 50, 'items' => ['description' => 'Store view code or id'], 'description' => 'Default: the same store views as the original.'],
                'reason' => self::reasonProperty(),
            ],
            'required' => ['new_identifier'],
            'additionalProperties' => false,
        ];
    }
}
