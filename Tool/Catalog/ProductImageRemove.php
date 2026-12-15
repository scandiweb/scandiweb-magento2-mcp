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
use Scandiweb\Mcp\Model\Change\Target\ProductImageRemoveTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

class ProductImageRemove extends AbstractActionProposeTool implements RoleScopedToolInterface
{
    public function __construct(
        ChangeService $changes,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly ProductImageRemoveTarget $target
    ) {
        parent::__construct($changes, $userContext, $config);
    }

    protected function target(): PreparingTargetInterface
    {
        return $this->target;
    }

    public function toolName(): string
    {
        return 'catalog_product_image_remove';
    }

    public function toolTitle(): string
    {
        return 'Propose removing a product image';
    }

    public function aiGuidance(): string
    {
        return 'Proposes removing one image (entry_id from images[].id in catalog_product_get) from a product gallery. A copy of the file is '
            . 'kept, so Revert adds it back with the same label, position and roles. To only hide it, use catalog_product_image_update hidden=true.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                'entry_id' => ['type' => 'integer', 'minimum' => 1],
                'reason' => self::reasonProperty(),
            ],
            'required' => ['sku', 'entry_id'],
            'additionalProperties' => false,
        ];
    }
}
