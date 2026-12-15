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
use Scandiweb\Mcp\Model\Change\Target\ProductDeleteTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

class ProductDelete extends AbstractActionProposeTool implements RoleScopedToolInterface
{
    public function __construct(
        ChangeService $changes,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly ProductDeleteTarget $target
    ) {
        parent::__construct($changes, $userContext, $config);
    }

    protected function target(): PreparingTargetInterface
    {
        return $this->target;
    }

    public function toolName(): string
    {
        return 'catalog_product_delete';
    }

    public function toolTitle(): string
    {
        return 'Propose deleting a product (cannot be undone)';
    }

    public function aiGuidance(): string
    {
        return 'Proposes deleting one product from the whole store. CANNOT BE UNDONE: there is no Revert, only a record of the main fields. '
            . 'The approving admin needs Magento_Catalog::products (Catalog > Products), the same right Magento\'s own product delete needs. '
            . 'Warns when the product was ordered, is an option of another product, or is enabled. Prefer disabling it with '
            . 'catalog_product_update (enabled=false), which can be reverted.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                'reason' => self::reasonProperty(),
            ],
            'required' => ['sku'],
            'additionalProperties' => false,
        ];
    }
}
