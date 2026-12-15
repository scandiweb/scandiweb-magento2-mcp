<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Inventory;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Multi-Source Inventory, when the store has it. Many stores remove the MSI modules, so their classes are resolved
 * only after checking that the modules are enabled; a constructor dependency would break DI compile there.
 */
class Msi
{
    /** Every MSI module whose classes or tables these tools use. */
    private const MODULES = [
        'Magento_Inventory', 'Magento_InventoryApi', 'Magento_InventoryCatalog', 'Magento_InventoryCatalogApi',
        'Magento_InventorySales', 'Magento_InventorySalesApi', 'Magento_InventoryReservations', 'Magento_InventoryReservationsApi',
        'Magento_InventoryIndexer', 'Magento_InventoryLowQuantityNotification', 'Magento_InventoryShipping',
    ];
    private const TABLES = [
        'inventory_source', 'inventory_source_item', 'inventory_source_stock_link', 'inventory_stock',
        'inventory_stock_sales_channel', 'inventory_reservation', 'inventory_low_stock_notification_configuration',
    ];

    private ?array $missing = null;
    private ?array $sources = null;

    public function __construct(
        private readonly ModuleManager $moduleManager,
        private readonly ObjectManagerInterface $objectManager,
        private readonly StoreManagerInterface $storeManager,
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * MSI fully present: every module enabled and every table there.
     */
    public function isEnabled(): bool
    {
        return $this->missing() === [];
    }

    /**
     * Some MSI modules enabled but not all (or their tables gone). With none enabled the classic stock is used.
     * Partly present: stock reads and writes could hit the wrong data, so the stock tools are off.
     */
    public function isPartial(): bool
    {
        $anyEnabled = (bool)array_filter(self::MODULES, fn($m) => $this->moduleManager->isEnabled($m));
        return $anyEnabled && $this->missing() !== [];
    }

    public function partialReason(): string
    {
        return sprintf('Multi-Source Inventory is only partly installed on this store (missing: %s), so the stock tools are off. '
            . 'Enable all MSI modules or remove MSI completely.', implode(', ', $this->missing()));
    }

    /**
     * @return string[] missing MSI modules and tables
     */
    private function missing(): array
    {
        if ($this->missing === null) {
            $this->missing = array_values(array_filter(self::MODULES, fn($m) => !$this->moduleManager->isEnabled($m)));
            if (!interface_exists(\Magento\InventoryApi\Api\SourceItemsSaveInterface::class)) {
                $this->missing[] = 'Magento\InventoryApi classes';
            }
            $connection = $this->resource->getConnection();
            foreach (self::TABLES as $table) {
                if (!$connection->isTableExists($this->resource->getTableName($table))) {
                    $this->missing[] = $table;
                }
            }
        }
        return $this->missing;
    }

    public function defaultSourceCode(): string
    {
        return $this->isEnabled()
            ? $this->objectManager->get(\Magento\InventoryCatalogApi\Api\DefaultSourceProviderInterface::class)->getCode()
            : 'default';
    }

    /**
     * @return array<string, array{name: string, enabled: bool}> source_code => info
     */
    public function sources(): array
    {
        if ($this->sources === null) {
            $this->sources = [];
            if ($this->isEnabled()) {
                foreach ($this->objectManager->get(\Magento\InventoryApi\Api\SourceRepositoryInterface::class)->getList()->getItems() as $source) {
                    $this->sources[$source->getSourceCode()] = ['name' => (string)$source->getName(), 'enabled' => (bool)$source->isEnabled()];
                }
            }
        }
        return $this->sources;
    }

    /**
     * @return array<string, \Magento\InventoryApi\Api\Data\SourceItemInterface> source_code => source item
     */
    public function sourceItems(string $sku): array
    {
        if (!$this->isEnabled()) {
            return [];
        }
        $items = [];
        foreach ($this->objectManager->get(\Magento\InventoryApi\Api\GetSourceItemsBySkuInterface::class)->execute($sku) as $item) {
            $items[$item->getSourceCode()] = $item;
        }
        return $items;
    }

    /**
     * @param \Magento\InventoryApi\Api\Data\SourceItemInterface[] $items
     */
    public function saveSourceItems(array $items): void
    {
        if ($items) {
            $this->objectManager->get(\Magento\InventoryApi\Api\SourceItemsSaveInterface::class)->execute(array_values($items));
        }
    }

    /**
     * Salable quantity per website, the way checkout sees it (stock index + reservations - out-of-stock threshold).
     */
    public function salableByWebsite(string $sku): array
    {
        if (!$this->isEnabled()) {
            return [];
        }
        $resolver = $this->objectManager->get(\Magento\InventorySalesApi\Api\StockResolverInterface::class);
        $salableQty = $this->objectManager->get(\Magento\InventorySalesApi\Api\GetProductSalableQtyInterface::class);
        $isSalable = $this->objectManager->get(\Magento\InventorySalesApi\Api\IsProductSalableInterface::class);
        $rows = [];
        foreach ($this->storeManager->getWebsites() as $website) {
            $row = ['website' => $website->getCode()];
            try {
                $stock = $resolver->execute('website', (string)$website->getCode());
                $row['stock_id'] = (int)$stock->getStockId();
                $row['stock'] = (string)$stock->getName();
                $row['is_salable'] = $isSalable->execute($sku, (int)$stock->getStockId());
                $row['salable_qty'] = $salableQty->execute($sku, (int)$stock->getStockId());
            } catch (\Exception $e) {
                $row['note'] = $e->getMessage();
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Enabled sources of the stock that sells on this website, in priority order: code => name.
     *
     * @return array<string, string>
     */
    public function sourcesForWebsite(int $websiteId): array
    {
        if (!$this->isEnabled()) {
            return [];
        }
        $stockId = (int)$this->objectManager->get(\Magento\InventorySalesApi\Model\StockByWebsiteIdResolverInterface::class)->execute($websiteId)->getStockId();
        $sources = [];
        foreach ($this->objectManager->get(\Magento\InventoryApi\Api\GetSourcesAssignedToStockOrderedByPriorityInterface::class)->execute($stockId) as $source) {
            if ($source->isEnabled()) {
                $sources[$source->getSourceCode()] = (string)$source->getName();
            }
        }
        return $sources;
    }
}
