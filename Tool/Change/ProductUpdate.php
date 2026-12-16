<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Change;

use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;

class ProductUpdate extends AbstractProposeTool implements RoleScopedToolInterface
{
    public function toolName(): string
    {
        return 'catalog_product_update';
    }

    public function toolTitle(): string
    {
        return 'Propose a product change';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a change to one product (name, URL key, price, special price and dates (null removes them), enabled, visibility (not_visible, catalog, search, catalog_search), descriptions, meta, plus any extra attributes this store allowed; see the input schema for the exact list). '
            . 'URL keys only without store_id; the old URL then 301-redirects if the store\'s permanent-redirect setting is on. '
            . 'Nothing is changed until a human approves it. With store_id the values are for that store view '
            . '(prices for its website when price scope is website); without it, the default scope, which a website with its own '
            . 'price overrides. To change what customers of a website pay, pass that website\'s store_id (see prices_by_website in catalog_product_get).';
    }

    protected function targetType(): string
    {
        return 'product';
    }

    protected function refSchema(): array
    {
        return [
            'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
            'store_id' => ['type' => 'integer', 'minimum' => 0],
        ];
    }

    protected function requiredRefs(): array
    {
        return ['sku'];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        if (!empty($arguments['store_id']) && array_key_exists('url_key', (array)($arguments['changes'] ?? []))) {
            return ToolOutcome::fail('URL keys can only be changed for All Store Views (leave out store_id); Magento rebuilds the URL rewrites then.');
        }
        return parent::invoke($arguments);
    }

    protected function ref(array $arguments): string
    {
        return $arguments['sku'];
    }
}
