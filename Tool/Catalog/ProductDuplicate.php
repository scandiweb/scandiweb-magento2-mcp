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
use Scandiweb\Mcp\Model\Change\Target\ProductCreateTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

class ProductDuplicate extends AbstractActionProposeTool implements RoleScopedToolInterface
{
    public function __construct(
        ChangeService $changes,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly ProductCreateTarget $target
    ) {
        parent::__construct($changes, $userContext, $config);
    }

    protected function target(): PreparingTargetInterface
    {
        return $this->target;
    }

    protected function input(array $arguments): array
    {
        return ['action' => 'duplicate'] + parent::input($arguments);
    }

    public function toolName(): string
    {
        return 'catalog_product_duplicate';
    }

    public function toolTitle(): string
    {
        return 'Propose duplicating a product';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a copy of a simple or virtual product under a new SKU, like "Save & Duplicate" in admin: attributes, prices, websites, '
            . 'categories, images, options and links are copied; the copy is disabled and gets its own URL key. Nothing is created until a '
            . 'human approves. Revert deletes the copy again while it is unchanged and nobody has ordered it.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'source_sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                'new_sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'description' => 'Name of the copy; default: the same name.'],
                'qty' => ['type' => 'number', 'minimum' => 0, 'description' => 'Stock of the copy; default 0.'],
                'reason' => self::reasonProperty(),
            ],
            'required' => ['source_sku', 'new_sku'],
            'additionalProperties' => false,
        ];
    }
}
