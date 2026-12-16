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
use Scandiweb\Mcp\Model\Change\Target\ConfigurableCreateTarget;
use Scandiweb\Mcp\Model\Change\Target\ProductCreateTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

class ProductConfigurableCreate extends AbstractActionProposeTool
{
    public function __construct(
        ChangeService $changes,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly ConfigurableCreateTarget $target
    ) {
        parent::__construct($changes, $userContext, $config);
    }

    protected function target(): PreparingTargetInterface
    {
        return $this->target;
    }

    public function toolName(): string
    {
        return 'catalog_product_configurable_create';
    }

    public function toolTitle(): string
    {
        return 'Propose a new configurable product with its variants';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a configurable product (e.g. a T-shirt in colours and sizes) and its simple variants in one change. '
            . 'attributes = 1 to 3 global dropdown attributes of the attribute set (e.g. ["color", "size"]); each variant gives a value for each '
            . '(option label or id; the options must exist), and optionally its own sku, price, qty and weight. Shared fields work as in '
            . 'catalog_product_create. Nothing is created until a human approves; Revert deletes the product and its variants while none was changed or ordered.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 60],
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'price' => ['type' => 'number', 'minimum' => 0, 'description' => 'Price of every variant unless a variant gives its own.'],
                'attribute_set' => ['description' => 'Attribute set name or id; default: the store default set.'],
                'websites' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => ['description' => 'Website code or id'],
                    'description' => 'Website codes or ids, or ["all"]. Required when the store has more than one website.'],
                'enabled' => ['type' => 'boolean', 'description' => 'Default false, so it can be checked before it sells.'],
                'visibility' => ['type' => 'string', 'enum' => array_keys(ProductCreateTarget::VISIBILITY), 'description' => 'Of the parent; default catalog_search.'],
                'weight' => ['type' => 'number', 'minimum' => 0, 'description' => 'Weight of every variant unless a variant gives its own.'],
                'url_key' => ['type' => 'string', 'maxLength' => 255],
                'description' => ['type' => 'string', 'maxLength' => 65000, 'description' => 'HTML'],
                'short_description' => ['type' => 'string', 'maxLength' => 65000, 'description' => 'HTML'],
                'category_ids' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'integer', 'minimum' => 1]],
                'attributes' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 3, 'items' => ['type' => 'string', 'maxLength' => 64],
                    'description' => 'Attribute codes the variants differ by.'],
                'variants' => ['type' => 'array', 'minItems' => 1, 'maxItems' => ConfigurableCreateTarget::MAX_VARIANTS, 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'values' => ['type' => 'object', 'description' => 'attribute code => option label or id, for every attribute.'],
                        'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'Default: parent sku + option labels.'],
                        'price' => ['type' => 'number', 'minimum' => 0],
                        'qty' => ['type' => 'number', 'minimum' => 0, 'description' => 'Default 0 (out of stock).'],
                        'weight' => ['type' => 'number', 'minimum' => 0],
                    ],
                    'required' => ['values'],
                    'additionalProperties' => false,
                ]],
                'reason' => self::reasonProperty(),
            ],
            'required' => ['sku', 'name', 'price', 'attributes', 'variants'],
            'additionalProperties' => false,
        ];
    }
}
