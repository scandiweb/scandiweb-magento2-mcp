<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Tool;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Prices are meaningless without a currency, and with price scope "website" the same SKU
 * has a different price per website. Tools report both so the AI does not guess.
 */
class PriceContext
{
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function scope(): string
    {
        return (int)$this->scopeConfig->getValue(Store::XML_PATH_PRICE_SCOPE) === Store::PRICE_SCOPE_WEBSITE ? 'website' : 'global';
    }

    /**
     * Base currency in which prices of that store view (or the default scope, when null) are stored.
     */
    public function currency(?int $storeId = null): string
    {
        $store = $storeId === null ? $this->storeManager->getStore(Store::DEFAULT_STORE_ID) : $this->storeManager->getStore($storeId);
        return (string)$store->getBaseCurrencyCode();
    }

    public function describe(?int $storeId = null): array
    {
        return [
            'currency' => $this->currency($storeId),
            'price_scope' => $this->scope(),
            'price_from' => $storeId === null || $storeId === 0
                ? 'default scope'
                : sprintf('store view %d (%s)', $storeId, $this->storeManager->getStore($storeId)->getCode()),
        ];
    }

    /**
     * The store view a repository list uses in this request (it is not the default scope).
     */
    public function currentStoreId(): int
    {
        return (int)$this->storeManager->getStore()->getId();
    }
}
