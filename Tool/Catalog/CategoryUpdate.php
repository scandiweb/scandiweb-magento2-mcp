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
use Scandiweb\Mcp\Model\Change\Target\CategoryTarget;
use Scandiweb\Mcp\Tool\Change\AbstractProposeTool;

class CategoryUpdate extends AbstractProposeTool implements RoleScopedToolInterface
{
    public function toolName(): string
    {
        return 'catalog_category_update';
    }

    public function toolTitle(): string
    {
        return 'Propose a category change';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a change to one category: name, enabled, in menu, description, URL key, meta. Without store_id the values are '
            . 'for All Store Views; with store_id only for that store view: "before" null there means the store view uses the All Store Views value, and an empty value '
            . 'switches back to it ("Use Default Value"). URL keys only for All Store Views. '
            . 'Nothing is changed until a human approves; Revert puts the old values back. To move it, use catalog_category_move.';
    }

    protected function targetType(): string
    {
        return CategoryTarget::TYPE;
    }

    protected function refSchema(): array
    {
        return [
            'category_id' => ['type' => 'integer', 'minimum' => 1],
            'store_id' => ['type' => 'integer', 'minimum' => 0],
        ];
    }

    protected function requiredRefs(): array
    {
        return ['category_id'];
    }

    public function invoke(array $arguments): \Scandiweb\Mcp\Api\Data\ToolOutcome
    {
        if (!empty($arguments['store_id']) && array_key_exists('url_key', (array)($arguments['changes'] ?? []))) {
            return \Scandiweb\Mcp\Api\Data\ToolOutcome::fail('URL keys can only be changed for All Store Views (leave out store_id); Magento rebuilds the URL rewrites then.');
        }
        return parent::invoke($arguments);
    }

    protected function ref(array $arguments): string
    {
        return (string)$arguments['category_id'];
    }
}
