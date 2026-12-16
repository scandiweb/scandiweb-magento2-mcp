<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Catalog;

use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\Target\CategoryDeleteTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

class CategoryDelete extends AbstractActionProposeTool
{
    public function __construct(
        ChangeService $changes,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly CategoryDeleteTarget $target
    ) {
        parent::__construct($changes, $userContext, $config);
    }

    protected function target(): PreparingTargetInterface
    {
        return $this->target;
    }

    public function toolName(): string
    {
        return 'catalog_category_delete';
    }

    public function toolTitle(): string
    {
        return 'Propose deleting a category (cannot be undone)';
    }

    public function aiGuidance(): string
    {
        return 'Proposes deleting one category and all its subcategories. CANNOT BE UNDONE: there is no Revert. Products stay but lose '
            . 'their links to these categories. Root categories are refused. Prefer disabling it with catalog_category_update (is_active=false), which can be reverted.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'category_id' => ['type' => 'integer', 'minimum' => 1],
                'reason' => self::reasonProperty(),
            ],
            'required' => ['category_id'],
            'additionalProperties' => false,
        ];
    }
}
