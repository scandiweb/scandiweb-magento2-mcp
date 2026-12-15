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
use Scandiweb\Mcp\Model\Change\Target\SnowdogMenuTarget;
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Compat\Environment;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractProposeTool;

class SnowdogMenuUpdate extends AbstractProposeTool implements RequirementsAwareToolInterface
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
        return 'snowdog_menu_update';
    }

    public function toolTitle(): string
    {
        return 'Propose a Snowdog menu change';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a change to a Snowdog menu: title, CSS class, enabled (disable instead of deleting). Nothing changes until a human approves; Revert puts the old values back.';
    }

    public function requirements(): array
    {
        return [Requirement::feature(Environment::SNOWDOG_MENU)];
    }

    protected function targetType(): string
    {
        return SnowdogMenuTarget::TYPE;
    }

    protected function refSchema(): array
    {
        return ['menu_id' => ['type' => 'integer', 'minimum' => 1]];
    }

    protected function ref(array $arguments): string
    {
        return (string)$arguments['menu_id'];
    }

    protected function storeId(array $arguments): ?int
    {
        return null;
    }
}
