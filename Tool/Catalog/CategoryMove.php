<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Catalog;

use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\Target\CategoryMoveTarget;
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractProposeTool;

class CategoryMove extends AbstractProposeTool implements RoleScopedToolInterface
{
    public function __construct(
        ChangeService $changes,
        TargetPool $targets,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly CategoryMoveTarget $target
    ) {
        parent::__construct($changes, $targets, $userContext, $config);
    }

    public function toolName(): string
    {
        return 'catalog_category_move';
    }

    public function toolTitle(): string
    {
        return 'Propose moving a category';
    }

    public function aiGuidance(): string
    {
        return 'Proposes moving a category under another parent and/or to another place among its siblings: after_id = the sibling it '
            . 'should come after, 0 = first, omitted = last. Moving changes its URL path; Magento rebuilds the URL rewrites. '
            . 'Nothing moves until a human approves; Revert moves it back to the same place.';
    }

    protected function targetType(): string
    {
        return CategoryMoveTarget::TYPE;
    }

    protected function refSchema(): array
    {
        return ['category_id' => ['type' => 'integer', 'minimum' => 1]];
    }

    protected function ref(array $arguments): string
    {
        return (string)$arguments['category_id'];
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'category_id' => ['type' => 'integer', 'minimum' => 1],
                'parent_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'New parent category id (the current one to only reorder).'],
                'after_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Sibling to come after; 0 = first; omit = last.'],
                'reason' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why, in one sentence. Shown to the approving admin.'],
            ],
            'required' => ['category_id', 'parent_id'],
            'additionalProperties' => false,
        ];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $parentId = (int)$arguments['parent_id'];
        $arguments['changes'] = [
            'parent_id' => $parentId,
            'after_id' => isset($arguments['after_id']) ? (int)$arguments['after_id'] : $this->target->lastChild($parentId, (int)$arguments['category_id']),
        ];
        return parent::invoke($arguments);
    }
}
