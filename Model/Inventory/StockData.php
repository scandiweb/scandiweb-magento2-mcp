<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Inventory;

use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Catalog\Model\Product;

/**
 * SQL building blocks for stock reports: units sold recently, products with their name/status, stock management.
 */
class StockData
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly MetadataPool $metadataPool,
        private readonly EavConfig $eavConfig,
        private readonly StockConfigurationInterface $stockConfiguration,
        private readonly Msi $msi
    ) {
    }

    public function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    public function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }

    /**
     * Net units sold per product (ordered - canceled - refunded) in orders created since $sinceUtc, canceled orders excluded,
     * under the product's catalog SKU: an order line keeps the SKU as ordered, which carries custom option suffixes.
     * Parent rows of configurable/bundle items are skipped: their child rows are the products that hold stock. With MSI, per stock.
     */
    /**
     * @param int[]|null $storeIds role scopes: only orders of these store views
     */
    public function soldSelect(string $sinceUtc, bool $byStock, ?string $sku = null, ?array $storeIds = null): Select
    {
        $c = $this->connection();
        $select = $c->select()
            ->from(['soi' => $this->table('sales_order_item')], ['sold' => new \Zend_Db_Expr('SUM(soi.qty_ordered - IFNULL(soi.qty_canceled, 0) - IFNULL(soi.qty_refunded, 0))')])
            ->join(['so' => $this->table('sales_order')], 'so.entity_id = soi.order_id', [])
            ->join(['sp' => $this->table('catalog_product_entity')], 'sp.entity_id = soi.product_id', ['sku' => 'sp.sku'])
            ->where('so.created_at >= ?', $sinceUtc)
            ->where("so.state <> 'canceled'")
            ->where("soi.product_type NOT IN ('configurable', 'bundle')")
            ->group('sp.entity_id');
        if ($c->tableColumnExists($this->table('catalog_product_entity'), 'created_in')) {
            $now = time();
            $select->where('sp.created_in <= ?', $now)->where('sp.updated_in > ?', $now);
        }
        if ($sku !== null) {
            $select->where('sp.sku = ?', $sku);
        }
        if ($storeIds !== null) {
            $select->where('so.store_id IN (?)', $storeIds ?: [-1]);
        }
        if ($byStock && $this->msi->isEnabled()) {
            $select->join(['st' => $this->table('store')], 'st.store_id = so.store_id', [])
                ->join(['w' => $this->table('store_website')], 'w.website_id = st.website_id', [])
                ->join(['sc' => $this->table('inventory_stock_sales_channel')], "sc.type = 'website' AND sc.code = w.code", ['stock_id' => 'sc.stock_id'])
                ->group('sc.stock_id');
        }
        return $select;
    }

    /**
     * Joins the product (current version on Adobe Commerce staging), its admin name and status, and whether stock is managed.
     * Only enabled products of types that hold a quantity. $on joins "pe" to the outer select, e.g. "pe.sku = si.sku".
     */
    /**
     * @param int[]|null $websiteIds role scopes: only products in these websites
     */
    public function joinProduct(Select $select, string $on, bool $managedOnly, ?array $websiteIds = null): void
    {
        $c = $this->connection();
        $link = $this->metadataPool->getMetadata(ProductInterface::class)->getLinkField();
        $name = (int)$this->eavConfig->getAttribute(Product::ENTITY, 'name')->getId();
        $status = (int)$this->eavConfig->getAttribute(Product::ENTITY, 'status')->getId();
        $select->join(['pe' => $this->table('catalog_product_entity')], $on, ['product_id' => 'pe.entity_id', 'type_id' => 'pe.type_id'])
            ->where('pe.type_id IN (?)', array_keys($this->stockConfiguration->getIsQtyTypeIds(true)))
            ->joinLeft(['pn' => $this->table('catalog_product_entity_varchar')], "pn.$link = pe.$link AND pn.store_id = 0 AND pn.attribute_id = $name", ['name' => 'pn.value'])
            ->join(['ps' => $this->table('catalog_product_entity_int')], "ps.$link = pe.$link AND ps.store_id = 0 AND ps.attribute_id = $status AND ps.value = 1", [])
            ->joinLeft(['csi' => $this->table('cataloginventory_stock_item')], 'csi.product_id = pe.entity_id AND csi.website_id = 0', []);
        if ($c->tableColumnExists($this->table('catalog_product_entity'), 'created_in')) {
            $now = time();
            $select->where('pe.created_in <= ?', $now)->where('pe.updated_in > ?', $now);
        }
        $managed = sprintf('IF(csi.use_config_manage_stock = 0, csi.manage_stock, %d)', (int)$this->stockConfiguration->getManageStock());
        $select->columns(['stock_managed' => new \Zend_Db_Expr($managed)]);
        if ($managedOnly) {
            $select->where("$managed = 1");
        }
        if ($websiteIds !== null) {
            $select->where('EXISTS ?', $c->select()->from(['pw' => $this->table('catalog_product_website')], [new \Zend_Db_Expr('1')])
                ->where('pw.product_id = pe.entity_id')->where('pw.website_id IN (?)', $websiteIds ?: [-1]));
        }
    }
}
