<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Catalog;

use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\Target\CategoryCreateTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

class CategoryCreate extends AbstractActionProposeTool implements RoleScopedToolInterface
{
    public function __construct(
        ChangeService $changes,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly CategoryCreateTarget $target
    ) {
        parent::__construct($changes, $userContext, $config);
    }

    protected function target(): PreparingTargetInterface
    {
        return $this->target;
    }

    public function toolName(): string
    {
        return 'catalog_category_create';
    }

    public function toolTitle(): string
    {
        return 'Propose a new category';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a new category under parent_id (see catalog_category_tree), in All Store Views: name, enabled, in menu, '
            . 'description, URL key, meta, position. No products are assigned. Nothing is created until a human approves. '
            . 'Revert deletes it again while it is unchanged, empty and has no subcategories. '
            . 'Per-store-view names and texts: catalog_category_update with store_id after it exists.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'parent_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Parent category id. A store root category (e.g. 2) for a top-level menu category.'],
                'is_active' => ['type' => 'boolean', 'description' => 'Default true.'],
                'include_in_menu' => ['type' => 'boolean', 'description' => 'Default true.'],
                'description' => ['type' => 'string', 'maxLength' => 65000, 'description' => 'HTML'],
                'url_key' => ['type' => 'string', 'maxLength' => 255, 'description' => 'a-z, 0-9, "-", "_". Default: made from the name.'],
                'meta_title' => ['type' => 'string', 'maxLength' => 255],
                'meta_keywords' => ['type' => 'string', 'maxLength' => 2000],
                'meta_description' => ['type' => 'string', 'maxLength' => 2000],
                'position' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Sort order among its siblings. Default: last.'],
                'reason' => self::reasonProperty(),
            ],
            'required' => ['name', 'parent_id'],
            'additionalProperties' => false,
        ];
    }
}
