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
use Scandiweb\Mcp\Model\Change\Target\SnowdogNodeTarget;
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Compat\Environment;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractProposeTool;

class SnowdogNodeUpdate extends AbstractProposeTool implements RequirementsAwareToolInterface
{
    public function __construct(
        ChangeService $changes,
        TargetPool $targets,
        McpTokenUserContext $userContext,
        Config $config
    ) {
        parent::__construct($changes, $targets, $userContext, $config);
    }

    public function toolName(): string
    {
        return 'snowdog_menu_node_update';
    }

    public function toolTitle(): string
    {
        return 'Propose a Snowdog menu item change';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a change to one Snowdog menu item (node_id from snowdog_menu_get): title, content (category/product id, CMS page/block identifier or id, stored as the identifier, or the URL, by the item type), '
            . 'CSS classes, open in new tab, enabled, position, parent_id (moves it with its children; 0 = top level). '
            . 'Nothing changes until a human approves; Revert puts the old values back.';
    }

    public function requirements(): array
    {
        return [Requirement::feature(Environment::SNOWDOG_MENU)];
    }

    protected function targetType(): string
    {
        return SnowdogNodeTarget::TYPE;
    }

    protected function refSchema(): array
    {
        return ['node_id' => ['type' => 'integer', 'minimum' => 1]];
    }

    protected function ref(array $arguments): string
    {
        return (string)$arguments['node_id'];
    }

    protected function storeId(array $arguments): ?int
    {
        return null;
    }
}
