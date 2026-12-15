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

class ProductCreate extends AbstractActionProposeTool implements RoleScopedToolInterface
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
        return ['action' => 'create'] + parent::input($arguments);
    }

    public function toolName(): string
    {
        return 'catalog_product_create';
    }

    public function toolTitle(): string
    {
        return 'Propose a new simple product';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a new simple product: sku, name, price, attribute set, websites, enabled (default false), visibility, qty, '
            . 'weight, URL key, descriptions, category ids. Nothing is created until a human approves. Revert deletes it again while it is '
            . 'unchanged and nobody has ordered it. To copy an existing product use catalog_product_duplicate; other attributes: '
            . 'catalog_product_update after it exists.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'price' => ['type' => 'number', 'minimum' => 0, 'description' => 'Default-scope price.'],
                'attribute_set' => ['description' => 'Attribute set name or id; default: the store default set.'],
                'websites' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => ['description' => 'Website code or id'],
                    'description' => 'Website codes or ids, or ["all"]. Required when the store has more than one website.'],
                'enabled' => ['type' => 'boolean', 'description' => 'Default false, so it can be checked before it sells.'],
                'visibility' => ['type' => 'string', 'enum' => array_keys(ProductCreateTarget::VISIBILITY), 'description' => 'Default catalog_search.'],
                'qty' => ['type' => 'number', 'minimum' => 0, 'description' => 'Default 0 (out of stock). Goes to the default source.'],
                'weight' => ['type' => 'number', 'minimum' => 0],
                'url_key' => ['type' => 'string', 'maxLength' => 255],
                'description' => ['type' => 'string', 'maxLength' => 65000, 'description' => 'HTML'],
                'short_description' => ['type' => 'string', 'maxLength' => 65000, 'description' => 'HTML'],
                'category_ids' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'integer', 'minimum' => 1]],
                'reason' => self::reasonProperty(),
            ],
            'required' => ['sku', 'name', 'price'],
            'additionalProperties' => false,
        ];
    }
}
