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
use Magento\Catalog\Model\Product;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Catalog\ConfigurableVariants;
use Scandiweb\Mcp\Model\Tool\PriceContext;

class ProductGet implements RoleScopedToolInterface
{
    private const SKIP_ATTRIBUTES = ['custom_layout_update', 'custom_layout_update_file', 'options_container', 'required_options', 'has_options', 'url_path'];

    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly StockRegistryInterface $stockRegistry,
        private readonly PriceContext $priceContext,
        private readonly StoreManagerInterface $storeManager,
        private readonly AdminScope $adminScope,
        private readonly ConfigurableVariants $configurable
    ) {
    }

    public function toolName(): string
    {
        return 'catalog_product_get';
    }

    public function toolTitle(): string
    {
        return 'Get product details';
    }

    public function aiGuidance(): string
    {
        return 'Full details of one product by SKU: prices, stock, categories, descriptions (as plain text), images and custom attributes. Without store_id the values are the default scope (admin "All Store Views"); with store_id, that store view\'s values. When price scope is website, prices_by_website lists the price each website really uses, in its own currency. '
            . 'Configurable products also get configurable_options (attribute code, label, values) and variants (child id, sku, option values, status, price in the same scope; at most ' . ConfigurableVariants::MAX_VARIANTS . ', variants_truncated says when there are more).';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                'store_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Store view id for translated values (see store_info).'],
            ],
            'required' => ['sku'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Catalog::products';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $scope = $this->adminScope->current();
        if (isset($arguments['store_id']) && (int)$arguments['store_id'] !== 0 && !$scope->hasStore((int)$arguments['store_id'])) {
            return ToolOutcome::fail(sprintf('Store view %d is outside the store views your admin role may access (role scopes).', $arguments['store_id']));
        }
        try {
            $product = $this->productRepository->get($arguments['sku'], false, $arguments['store_id'] ?? 0, true);
        } catch (NoSuchEntityException) {
            return ToolOutcome::fail(sprintf('No product with SKU "%s".', $arguments['sku']));
        }
        $websiteIds = array_map('intval', (array)$product->getExtensionAttributes()?->getWebsiteIds());
        if (!$scope->hasAnyWebsite($websiteIds)) {
            return ToolOutcome::fail(sprintf('No product with SKU "%s" in the websites your admin role may access.', $arguments['sku']));
        }
        $attributes = [];
        foreach ($product->getCustomAttributes() as $attribute) {
            $code = $attribute->getAttributeCode();
            $value = $attribute->getValue();
            if (in_array($code, self::SKIP_ATTRIBUTES, true) || is_array($value) || is_object($value)) {
                continue;
            }
            $attributes[$code] = is_string($value) && str_contains($value, '<') ? $this->plain($value) : $value;
        }
        $stock = $this->stockRegistry->getStockItemBySku($product->getSku());
        $images = [];
        foreach ((array)$product->getMediaGalleryEntries() as $entry) {
            $images[] = ['id' => (int)$entry->getId(), 'file' => $entry->getFile(), 'position' => (int)$entry->getPosition(), 'label' => $entry->getLabel(), 'types' => $entry->getTypes(), 'disabled' => (bool)$entry->isDisabled()];
        }

        $configurable = $product instanceof Product ? $this->configurable->describe($product, (int)($arguments['store_id'] ?? 0)) : null;

        return ToolOutcome::ok([
            'id' => (int)$product->getId(),
            'sku' => $product->getSku(),
            'name' => $product->getName(),
            'type_id' => $product->getTypeId(),
            'attribute_set_id' => (int)$product->getAttributeSetId(),
            'status' => (int)$product->getStatus() === 1 ? 'enabled' : 'disabled',
            'visibility' => (int)$product->getVisibility(),
            'price' => $product->getPrice() !== null ? (float)$product->getPrice() : null,
            'special_price' => $product->getSpecialPrice() !== null ? (float)$product->getSpecialPrice() : null,
            'pricing' => $this->priceContext->describe(isset($arguments['store_id']) ? (int)$arguments['store_id'] : null),
            'prices_by_website' => $this->pricesByWebsite($product, $scope),
            'weight' => $product->getWeight() !== null ? (float)$product->getWeight() : null,
            'website_ids' => $scope->isRestricted() ? array_values(array_filter($websiteIds, fn($id) => $scope->hasWebsite($id))) : $websiteIds,
            'category_ids' => array_map('intval', (array)$product->getCategoryIds()),
            'stock' => ['qty' => (float)$stock->getQty(), 'is_in_stock' => (bool)$stock->getIsInStock(), 'manage_stock' => (bool)$stock->getManageStock()],
            'images' => $images,
            'attributes' => $attributes,
            'created_at' => $product->getCreatedAt(),
            'updated_at' => $product->getUpdatedAt(),
        ] + ($configurable ?? []));
    }

    // Without this an AI reads the default-scope price (often 0 or stale) as "the price".
    private function pricesByWebsite(\Magento\Catalog\Api\Data\ProductInterface $product, \Scandiweb\Mcp\Model\Acl\RoleScope $scope): ?array
    {
        if ($this->priceContext->scope() !== 'website') {
            return null;
        }
        $rows = [];
        foreach ((array)$product->getExtensionAttributes()?->getWebsiteIds() as $websiteId) {
            if (!$scope->hasWebsite((int)$websiteId)) {
                continue;
            }
            try {
                $website = $this->storeManager->getWebsite((int)$websiteId);
                $storeId = (int)$website->getDefaultStore()?->getId();
            } catch (\Exception) {
                continue;
            }
            if (!$storeId) {
                continue;
            }
            try {
                $p = $this->productRepository->get($product->getSku(), false, $storeId, true);
            } catch (NoSuchEntityException) {
                continue;
            }
            $date = fn($v) => $v ? substr((string)$v, 0, 10) : null;
            $rows[] = [
                'website' => $website->getCode(),
                'store_id' => $storeId,
                'currency' => (string)$website->getBaseCurrencyCode(),
                'price' => $p->getPrice() !== null ? (float)$p->getPrice() : null,
                'special_price' => is_numeric($p->getSpecialPrice()) ? (float)$p->getSpecialPrice() : null,
                'special_from_date' => $date($p->getSpecialFromDate()),
                'special_to_date' => $date($p->getSpecialToDate()),
            ];
        }
        return $rows;
    }

    private function plain(string $html): string
    {
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))) ?? '');
        return mb_strlen($text) > 2000 ? mb_substr($text, 0, 2000) . '…' : $text;
    }
}
