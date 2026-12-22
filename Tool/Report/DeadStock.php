<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Report;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Scandiweb\Mcp\Api\ConnectorToolInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Model\Report\SalesReport;

class DeadStock implements ConnectorToolInterface
{
    public function __construct(
        private readonly SalesReport $report,
        private readonly CollectionFactory $products
    ) {
    }

    public function toolName(): string
    {
        return 'report_dead_stock';
    }

    public function toolTitle(): string
    {
        return 'Products in stock that do not sell';
    }

    public function aiGuidance(): string
    {
        return 'Enabled simple products with stock that were not ordered in the last N days (default 180), most units first, with price and stock value at that price. Products created within the period are left out. Orders of all store views count, canceled ones do not. Quantity is the default stock record; with several MSI sources check inventory_stock_get.';
    }

    public function requiredPermission(): string
    {
        return SalesReport::BESTSELLERS_ACL;
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'days' => ['type' => 'integer', 'minimum' => 7, 'maximum' => 1825],
                'min_qty' => ['type' => 'number', 'minimum' => 0],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ],
            'additionalProperties' => false,
        ];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $days = (int)($arguments['days'] ?? 180);
        $since = gmdate('Y-m-d H:i:s', time() - $days * 86400);
        $sold = $this->report->connection()->select()
            ->from(['i' => $this->report->table('sales_order_item')], ['product_id'])
            ->join(['o' => $this->report->table('sales_order')], 'o.entity_id = i.order_id', [])
            ->where('o.created_at >= ?', $since)->where("o.state <> 'canceled'")->where('i.product_id IS NOT NULL')->group('i.product_id');
        $collection = $this->products->create();
        $collection->setStoreId(0)->addAttributeToSelect(['name', 'price'])
            ->addAttributeToFilter('type_id', 'simple')->addAttributeToFilter('status', Status::STATUS_ENABLED)->addAttributeToFilter('created_at', ['lt' => $since]);
        $collection->getSelect()
            ->join(['stock' => $this->report->table('cataloginventory_stock_item')], 'stock.product_id = e.entity_id AND stock.stock_id = 1', ['qty'])
            ->joinLeft(['sold' => $sold], 'sold.product_id = e.entity_id', [])
            ->where('sold.product_id IS NULL')->where('stock.qty > ?', (float)($arguments['min_qty'] ?? 0));
        $total = $collection->getSize();
        $collection->getSelect()->order('stock.qty DESC');
        $collection->setPageSize((int)($arguments['limit'] ?? 25))->setCurPage(1);
        $rows = [];
        foreach ($collection as $product) {
            $qty = (float)$product->getData('qty');
            $rows[] = ['sku' => $product->getSku(), 'name' => $product->getName(), 'qty' => $qty, 'price' => (float)$product->getPrice(),
                'stock_value' => round($qty * (float)$product->getPrice(), 2), 'created_at' => $product->getCreatedAt()];
        }
        return ToolOutcome::ok(['not_ordered_since' => $since . ' UTC', 'total_products' => $total, 'products' => $rows,
            'note' => 'Price and stock value use the All Store Views price in the default base currency.']);
    }
}
