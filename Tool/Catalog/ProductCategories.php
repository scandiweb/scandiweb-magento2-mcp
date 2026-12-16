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
use Scandiweb\Mcp\Model\Change\Target\ProductCategoriesTarget;
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractProposeTool;

class ProductCategories extends AbstractProposeTool implements RoleScopedToolInterface
{
    public function __construct(
        ChangeService $changes,
        TargetPool $targets,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly ProductCategoriesTarget $target
    ) {
        parent::__construct($changes, $targets, $userContext, $config);
    }

    public function toolName(): string
    {
        return 'catalog_product_categories';
    }

    public function toolTitle(): string
    {
        return 'Propose adding or removing a product\'s categories';
    }

    public function aiGuidance(): string
    {
        return 'Proposes which categories a product is in: add and/or remove category ids (see catalog_category_tree), or set the whole list. '
            . 'Nothing changes until a human approves; Revert restores the exact previous list.';
    }

    protected function targetType(): string
    {
        return ProductCategoriesTarget::TYPE;
    }

    protected function refSchema(): array
    {
        return ['sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64]];
    }

    protected function ref(array $arguments): string
    {
        return $arguments['sku'];
    }

    public function argumentsSchema(): array
    {
        $ids = ['type' => 'array', 'maxItems' => 200, 'items' => ['type' => 'integer', 'minimum' => 1]];
        return [
            'type' => 'object',
            'properties' => [
                'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                'add' => $ids + ['description' => 'Category ids to add.'],
                'remove' => $ids + ['description' => 'Category ids to remove.'],
                'set' => $ids + ['description' => 'The complete new list instead of add/remove ([] = no category).'],
                'reason' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why, in one sentence. Shown to the approving admin.'],
            ],
            'required' => ['sku'],
            'additionalProperties' => false,
        ];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $hasDelta = isset($arguments['add']) || isset($arguments['remove']);
        if (isset($arguments['set']) === $hasDelta) {
            return ToolOutcome::fail('Give either set, or add and/or remove.');
        }
        if (isset($arguments['set'])) {
            $ids = $arguments['set'];
        } else {
            $current = ProductCategoriesTarget::split($this->target->load($arguments['sku'], null)['values']['category_ids']);
            $ids = array_diff(array_merge($current, $arguments['add'] ?? []), $arguments['remove'] ?? []);
        }
        $arguments['changes'] = ['category_ids' => ProductCategoriesTarget::join($ids)];
        unset($arguments['add'], $arguments['remove'], $arguments['set']);
        return parent::invoke($arguments);
    }
}
