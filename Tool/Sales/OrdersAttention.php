<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Sales;

use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Clock;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

class OrdersAttention implements RoleScopedToolInterface
{
    private const BUCKETS = [
        'pending_too_long' => 'New/pending orders with no change for more than N days.',
        'processing_too_long' => 'Processing orders with no change for more than N days.',
        'on_hold' => 'Orders on hold.',
        'payment_review' => 'Orders waiting for payment review.',
        'paid_not_shipped' => 'Paid (processing) orders that still have physical items to ship.',
    ];

    public function __construct(
        private readonly CollectionFactory $collectionFactory,
        private readonly Clock $clock,
        private readonly PiiMasker $pii,
        private readonly AdminScope $adminScope
    ) {
    }

    public function toolName(): string
    {
        return 'sales_orders_attention';
    }

    public function toolTitle(): string
    {
        return 'Orders that need attention';
    }

    public function aiGuidance(): string
    {
        return 'Lists orders that look stuck, in groups: pending or processing with no change for more than N days, on hold, '
            . 'in payment review, and paid but not shipped. Each group has its total count and the oldest orders first. '
            . 'Use sales_order_investigate on one order for the details.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 365, 'description' => 'Stuck threshold in days. Default 3.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Orders listed per group. Default 10.'],
                'store_id' => ['type' => 'integer', 'minimum' => 0],
                'store_ids' => ['type' => 'array', 'maxItems' => 500, 'items' => ['type' => 'integer', 'minimum' => 0], 'description' => 'Only orders of these store views.'],
                'only' => ['type' => 'string', 'enum' => array_keys(self::BUCKETS), 'description' => 'Return just this group.'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Sales::actions_view';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $days = (int)($arguments['days'] ?? 3);
        $limit = (int)($arguments['limit'] ?? 10);
        $now = $this->clock->now();
        $cutoff = gmdate('Y-m-d H:i:s', $now - $days * 86400);
        $groups = [];
        $scope = $this->adminScope->current();
        foreach (self::BUCKETS as $bucket => $meaning) {
            if (isset($arguments['only']) && $arguments['only'] !== $bucket) {
                continue;
            }
            $collection = $this->collectionFactory->create();
            if (isset($arguments['store_id'])) {
                $collection->addFieldToFilter('main_table.store_id', (int)$arguments['store_id']);
            }
            if (isset($arguments['store_ids'])) {
                $collection->addFieldToFilter('main_table.store_id', ['in' => array_map('intval', $arguments['store_ids']) ?: [-1]]);
            }
            if ($scope->isRestricted()) {
                $collection->addFieldToFilter('main_table.store_id', ['in' => $scope->storeFilter()]);
            }
            $this->filter($collection, $bucket, $cutoff);
            $total = (int)$collection->getSize();
            $collection->setOrder('main_table.updated_at', 'ASC')->setPageSize($limit)->setCurPage(1);
            $orders = [];
            foreach ($collection as $order) {
                $updated = strtotime((string)$order->getUpdatedAt() . ' UTC') ?: $now;
                $orders[] = [
                    'increment_id' => $order->getIncrementId(),
                    'state' => $order->getState(),
                    'status' => $order->getStatus(),
                    'created_at' => $order->getCreatedAt(),
                    'last_change_at' => $order->getUpdatedAt(),
                    'days_since_change' => (int)floor(($now - $updated) / 86400),
                    'grand_total' => (float)$order->getGrandTotal(),
                    'paid' => (float)$order->getTotalPaid(),
                    'currency' => $order->getOrderCurrencyCode(),
                    'store_id' => (int)$order->getStoreId(),
                    'customer_name' => $this->pii->name(trim($order->getCustomerFirstname() . ' ' . $order->getCustomerLastname())),
                ];
            }
            $groups[$bucket] = ['meaning' => $meaning, 'total_count' => $total, 'orders' => $orders, 'has_more' => $total > count($orders)];
        }
        return ToolOutcome::ok([
            'days' => $days,
            'cutoff_utc' => $cutoff,
            'groups' => $groups,
            'note' => '"No change" means the order record was not updated (status, comment, invoice or shipment) since then.',
        ]);
    }

    private function filter(Collection $collection, string $bucket, string $cutoff): void
    {
        switch ($bucket) {
            case 'pending_too_long':
                $collection->addFieldToFilter('main_table.state', 'new')->addFieldToFilter('main_table.updated_at', ['lt' => $cutoff]);
                break;
            case 'processing_too_long':
                $collection->addFieldToFilter('main_table.state', 'processing')->addFieldToFilter('main_table.updated_at', ['lt' => $cutoff]);
                break;
            case 'on_hold':
                $collection->addFieldToFilter('main_table.state', 'holded');
                break;
            case 'payment_review':
                $collection->addFieldToFilter('main_table.state', 'payment_review');
                break;
            case 'paid_not_shipped':
                $items = $collection->getTable('sales_order_item');
                $collection->addFieldToFilter('main_table.state', 'processing')
                    ->addFieldToFilter('main_table.total_paid', ['gt' => 0]);
                $collection->getSelect()->where(
                    "EXISTS (SELECT 1 FROM {$items} AS i WHERE i.order_id = main_table.entity_id AND i.parent_item_id IS NULL"
                    . ' AND COALESCE(i.is_virtual, 0) = 0'
                    . ' AND COALESCE(i.qty_ordered, 0) - COALESCE(i.qty_shipped, 0) - COALESCE(i.qty_refunded, 0) - COALESCE(i.qty_canceled, 0) > 0)'
                );
                break;
        }
    }
}
