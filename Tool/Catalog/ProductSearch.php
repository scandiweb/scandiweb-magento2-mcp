<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Catalog;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrderBuilder;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Tool\AbstractReadTool;
use Scandiweb\Mcp\Model\Tool\PriceContext;

class ProductSearch extends AbstractReadTool implements RoleScopedToolInterface
{
    public function __construct(
        SearchCriteriaBuilder $searchCriteriaBuilder,
        SortOrderBuilder $sortOrderBuilder,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly PriceContext $priceContext,
        private readonly AdminScope $adminScope,
        private readonly CatalogScope $catalogScope
    ) {
        parent::__construct($searchCriteriaBuilder, $sortOrderBuilder);
    }

    public function toolName(): string
    {
        return 'catalog_product_search';
    }

    public function toolTitle(): string
    {
        return 'Search products';
    }

    public function aiGuidance(): string
    {
        return 'Find products by name or SKU fragment, type, status, price range or last update. Returns a page of products with SKU, name, price and status. Like catalog_product_get: without store_id names, status and prices are the default scope (admin "All Store Views"), with store_id that store view\'s values ("pricing" says which, and the currency); for every website\'s own price use catalog_product_get. For counts (how many enabled/disabled/by type) use catalog_product_stats instead of paging.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Part of the product name.'],
                'sku' => ['type' => 'string', 'maxLength' => 64, 'description' => 'Part of the SKU.'],
                'type_id' => ['type' => 'string', 'enum' => ['simple', 'configurable', 'virtual', 'bundle', 'grouped', 'downloadable', 'giftcard']],
                'status' => ['type' => 'string', 'enum' => ['enabled', 'disabled']],
                'visibility' => ['type' => 'string', 'enum' => ['visible', 'not_visible', 'catalog', 'search', 'catalog_search'],
                    'description' => 'visible = shown in the catalog and/or search (leaves out hidden variants of configurable products).'],
                'price_from' => ['type' => 'number', 'minimum' => 0],
                'price_to' => ['type' => 'number', 'minimum' => 0],
                'store_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Store view id for its own names and prices (see store_info); default the default scope.'],
                'updated_after' => ['type' => 'string', 'maxLength' => 19, 'format' => 'datetime', 'description' => 'YYYY-MM-DD or YYYY-MM-DD HH:MM:SS'],
            ] + self::pagingSchema(),
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Catalog::products';
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $filters = [];
        if (!empty($arguments['name'])) {
            $filters[] = ['name', self::like($arguments['name']), 'like'];
        }
        if (!empty($arguments['sku'])) {
            $filters[] = ['sku', self::like($arguments['sku']), 'like'];
        }
        if (!empty($arguments['type_id'])) {
            $filters[] = ['type_id', $arguments['type_id'], 'eq'];
        }
        if (!empty($arguments['status'])) {
            $filters[] = ['status', $arguments['status'] === 'enabled' ? 1 : 2, 'eq'];
        }
        if (!empty($arguments['visibility'])) {
            $filters[] = $arguments['visibility'] === 'visible'
                ? ['visibility', [2, 3, 4], 'in']
                : ['visibility', \Scandiweb\Mcp\Model\Change\Target\ProductTarget::VISIBILITY[$arguments['visibility']], 'eq'];
        }
        if (isset($arguments['price_from'])) {
            $filters[] = ['price', $arguments['price_from'], 'gteq'];
        }
        if (isset($arguments['price_to'])) {
            $filters[] = ['price', $arguments['price_to'], 'lteq'];
        }
        if (!empty($arguments['updated_after'])) {
            $filters[] = ['updated_at', $arguments['updated_after'], 'gteq'];
        }
        $scope = $this->adminScope->current();
        $storeId = (int)($arguments['store_id'] ?? 0);
        if ($storeId !== 0 && !$scope->hasStore($storeId)) {
            return ToolOutcome::fail(sprintf('Store view %d is outside the store views your admin role may access (role scopes).', $storeId));
        }
        if (!$this->catalogScope->storeViewExists($storeId)) {
            return ToolOutcome::fail(sprintf('No store view with id %d.', $storeId));
        }
        if ($scope->isRestricted()) {
            $filters[] = ['website_id', implode(',', $scope->websiteFilter()), 'eq'];
        }
        // The repository list reads the request's store view (the default one over REST); get() reads the given one.
        $criteria = $this->criteria($filters, $arguments, 'updated_at');
        $result = $this->catalogScope->run(fn() => $this->productRepository->getList($criteria), $storeId);
        $items = [];
        foreach ($result->getItems() as $product) {
            $items[] = [
                'id' => (int)$product->getId(),
                'sku' => $product->getSku(),
                'name' => $product->getName(),
                'type_id' => $product->getTypeId(),
                'status' => (int)$product->getStatus() === 1 ? 'enabled' : 'disabled',
                'visibility' => (int)$product->getVisibility(),
                'price' => $product->getPrice() !== null ? (float)$product->getPrice() : null,
                'updated_at' => $product->getUpdatedAt(),
            ];
        }
        return ToolOutcome::ok(['pricing' => $this->priceContext->describe($storeId)] + $this->paged($items, (int)$result->getTotalCount(), $arguments));
    }
}
