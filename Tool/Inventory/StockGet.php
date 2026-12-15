<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Inventory;

use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Scandiweb\Mcp\Api\OptionalToolInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Acl\ScopeRules;
use Scandiweb\Mcp\Model\Clock;
use Scandiweb\Mcp\Model\Inventory\Msi;
use Scandiweb\Mcp\Model\Inventory\StockData;

class StockGet implements RoleScopedToolInterface, OptionalToolInterface
{
    public function __construct(
        private readonly StockRegistryInterface $stockRegistry,
        private readonly Msi $msi,
        private readonly StockData $data,
        private readonly StockConfigurationInterface $stockConfiguration,
        private readonly Clock $clock,
        private readonly AdminScope $adminScope,
        private readonly ScopeRules $scopeRules,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    public function toolName(): string
    {
        return 'inventory_stock_get';
    }

    public function toolTitle(): string
    {
        return 'Stock of a product';
    }

    public function aiGuidance(): string
    {
        return 'Stock of one SKU: the classic stock item (qty, in stock, manage stock, notify threshold, backorders), '
            . 'with Multi-Source Inventory every assigned source (qty, status, notify threshold) and the salable quantity per website '
            . '(what checkout allows: stock minus open orders minus the out-of-stock threshold), plus units sold in the last 30 days.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64]],
            'required' => ['sku'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Catalog::products';
    }

    public function isOffered(): bool
    {
        return !$this->msi->isPartial();
    }

    public function notOfferedReason(): string
    {
        return $this->msi->partialReason();
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $sku = (string)$arguments['sku'];
        try {
            $item = $this->stockRegistry->getStockItemBySku($sku);
        } catch (NoSuchEntityException) {
            return ToolOutcome::fail(sprintf('No product with SKU "%s".', $sku));
        }
        $c = $this->data->connection();
        $type = (string)$c->fetchOne($c->select()->from($this->data->table('catalog_product_entity'), ['type_id'])->where('sku = ?', $sku)->limit(1));
        $scope = $this->adminScope->current();
        if ($scope->isRestricted() && !$this->scopeRules->canSeeProduct($scope, (int)$item->getProductId())) {
            return ToolOutcome::fail(sprintf('No product with SKU "%s" in the websites your admin role may access.', $sku));
        }
        $sourcesAllowed = $scope->isRestricted() ? $this->scopeRules->allowedSources($scope, false) : null;
        $result = [
            'sku' => $sku,
            'type_id' => $type,
            'default_source' => [
                'qty' => $item->getQty() !== null ? (float)$item->getQty() : null,
                'is_in_stock' => (bool)$item->getIsInStock(),
            ],
            'manage_stock' => [
                'setting' => $item->getUseConfigManageStock() ? 'config' : ((int)$item->getData('manage_stock') ? 'yes' : 'no'),
                'effective' => (bool)$item->getManageStock(),
            ],
            'notify_stock_qty' => (float)$item->getNotifyStockQty(),
            'min_qty' => (float)$item->getMinQty(),
            'backorders' => (int)$item->getBackorders(),
            'multi_source_inventory' => $this->msi->isEnabled(),
        ];
        if (!$this->stockConfiguration->isQty($type)) {
            $result['note_type'] = sprintf('A %s product has no quantity of its own; its child products hold the stock. Only its stock status applies.', $type);
        }
        if (!$result['manage_stock']['effective']) {
            $result['note'] = 'Stock is not managed for this product: the quantity does not limit what customers can buy.';
        }
        if ($this->msi->isEnabled()) {
            $notify = $c->fetchPairs($c->select()
                ->from($this->data->table('inventory_low_stock_notification_configuration'), ['source_code', 'notify_stock_qty'])
                ->where('sku = ?', $sku));
            $sources = $this->msi->sources();
            $result['sources'] = [];
            foreach ($this->msi->sourceItems($sku) as $code => $sourceItem) {
                if ($sourcesAllowed !== null && !in_array($code, $sourcesAllowed, true)) {
                    continue;
                }
                $result['sources'][] = [
                    'source_code' => $code,
                    'name' => $sources[$code]['name'] ?? $code,
                    'source_enabled' => $sources[$code]['enabled'] ?? null,
                    'qty' => (float)$sourceItem->getQuantity(),
                    'in_stock' => (int)$sourceItem->getStatus() === 1,
                    'notify_stock_qty' => isset($notify[$code]) ? (float)$notify[$code] : null,
                ];
            }
            $websiteCodes = $this->websiteCodes($scope);
            $result['salable_by_website'] = array_values(array_filter(
                $this->msi->salableByWebsite($sku),
                fn($row) => $sourcesAllowed === null || in_array((string)$row['website'], $websiteCodes, true)
            ));
        }
        $sold = $this->data->connection()->fetchAll($this->data->soldSelect(
            gmdate('Y-m-d H:i:s', $this->clock->now() - 30 * 86400), true, $sku, $scope->isRestricted() ? $scope->storeIds() : null
        ));
        $result['sold_last_30_days'] = array_sum(array_map(fn($r) => (float)$r['sold'], $sold));
        return ToolOutcome::ok($result);
    }

    /** @return string[] */
    private function websiteCodes(\Scandiweb\Mcp\Model\Acl\RoleScope $scope): array
    {
        $codes = [];
        foreach ($this->storeManager->getWebsites() as $website) {
            if ($scope->hasWebsite((int)$website->getId())) {
                $codes[] = (string)$website->getCode();
            }
        }
        return $codes;
    }
}
