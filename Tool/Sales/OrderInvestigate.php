<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Sales;

use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Change\Target\OrderActionTarget;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

class OrderInvestigate implements RoleScopedToolInterface
{
    private const MAX_ROWS = 50;

    public function __construct(
        private readonly OrderActionTarget $target,
        private readonly PiiMasker $pii,
        private readonly AdminScope $adminScope
    ) {
    }

    public function toolName(): string
    {
        return 'sales_order_investigate';
    }

    public function toolTitle(): string
    {
        return 'Investigate one order';
    }

    public function aiGuidance(): string
    {
        return 'Everything about one order in one call: per-item ordered/invoiced/shipped/refunded/canceled quantities, invoices, shipments with tracking, '
            . 'credit memos and the status history, plus flags (not invoiced, not shipped, partially refunded, on hold, ...) and which actions '
            . 'Magento allows now (can_hold, can_invoice, can_ship, ...). Personal data is masked unless the admin role may see it.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'increment_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 50, 'description' => 'Order number.'],
                'store_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Needed only when two stores use the same order number.'],
            ],
            'required' => ['increment_id'],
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
        $scope = $this->adminScope->current();
        $order = $this->target->orderByIncrement(
            $arguments['increment_id'],
            isset($arguments['store_id']) ? (int)$arguments['store_id'] : null,
            $scope->isRestricted() ? $scope->storeIds() : null
        );

        $items = [];
        $sum = ['ordered' => 0.0, 'invoiced' => 0.0, 'shipped' => 0.0, 'refunded' => 0.0, 'canceled' => 0.0, 'to_invoice' => 0.0, 'to_ship' => 0.0];
        foreach ($order->getAllVisibleItems() as $item) {
            $row = [
                'item_id' => (int)$item->getItemId(),
                'sku' => $item->getSku(),
                'name' => $item->getName(),
                'type' => $item->getProductType(),
                'ordered' => (float)$item->getQtyOrdered(),
                'invoiced' => (float)$item->getQtyInvoiced(),
                'shipped' => (float)$item->getQtyShipped(),
                'refunded' => (float)$item->getQtyRefunded(),
                'canceled' => (float)$item->getQtyCanceled(),
                'to_invoice' => (float)$item->getQtyToInvoice(),
                'to_ship' => $item->getIsVirtual() ? 0.0 : (float)$item->getQtyToShip(),
                'to_refund' => (float)$item->getQtyToRefund(),
                'row_total' => (float)$item->getRowTotal(),
            ];
            foreach (array_keys($sum) as $k) {
                $sum[$k] += $row[$k];
            }
            if (count($items) < self::MAX_ROWS * 4) {
                $items[] = $row;
            }
        }

        $invoices = [];
        foreach ($order->getInvoiceCollection() as $invoice) {
            $invoices[] = [
                'increment_id' => $invoice->getIncrementId(),
                'state' => match ((int)$invoice->getState()) {
                    Invoice::STATE_OPEN => 'open (not paid)',
                    Invoice::STATE_PAID => 'paid',
                    Invoice::STATE_CANCELED => 'canceled',
                    default => (string)$invoice->getState(),
                },
                'grand_total' => (float)$invoice->getGrandTotal(),
                'created_at' => $invoice->getCreatedAt(),
            ];
        }
        $tracks = [];
        foreach ($order->getTracksCollection() as $track) {
            $tracks[(int)$track->getParentId()][] = ['carrier_code' => $track->getCarrierCode(), 'title' => $track->getTitle(), 'number' => $track->getTrackNumber()];
        }
        $shipments = [];
        foreach ($order->getShipmentsCollection() as $shipment) {
            $shipments[] = [
                'increment_id' => $shipment->getIncrementId(),
                'total_qty' => (float)$shipment->getTotalQty(),
                'created_at' => $shipment->getCreatedAt(),
                'tracking' => $tracks[(int)$shipment->getEntityId()] ?? [],
            ];
        }
        $creditmemos = [];
        foreach ($order->getCreditmemosCollection() as $memo) {
            $creditmemos[] = [
                'increment_id' => $memo->getIncrementId(),
                'state' => match ((int)$memo->getState()) {
                    Creditmemo::STATE_OPEN => 'open',
                    Creditmemo::STATE_REFUNDED => 'refunded',
                    Creditmemo::STATE_CANCELED => 'canceled',
                    default => (string)$memo->getState(),
                },
                'grand_total' => (float)$memo->getGrandTotal(),
                'shipping' => (float)$memo->getShippingAmount(),
                'adjustment' => (float)$memo->getAdjustment(),
                'online' => $memo->getTransactionId() !== null,
                'created_at' => $memo->getCreatedAt(),
            ];
        }
        $history = [];
        foreach ($order->getStatusHistoryCollection() as $entry) {
            if (count($history) >= self::MAX_ROWS) {
                break;
            }
            $history[] = [
                'created_at' => $entry->getCreatedAt(),
                'status' => $entry->getStatus(),
                'comment' => $this->pii->comment((string)$entry->getComment()),
                'customer_notified' => (int)$entry->getIsCustomerNotified() === 1,
                'visible_on_front' => (bool)$entry->getIsVisibleOnFront(),
            ];
        }

        $grand = (float)$order->getGrandTotal();
        $invoiced = (float)$order->getTotalInvoiced();
        $refunded = (float)$order->getTotalRefunded();
        $physical = !$order->getIsVirtual();
        $flags = array_keys(array_filter([
            'canceled' => $order->getState() === Order::STATE_CANCELED,
            'on_hold' => $order->getState() === Order::STATE_HOLDED,
            'payment_review' => $order->getState() === Order::STATE_PAYMENT_REVIEW,
            'not_invoiced' => $invoiced <= 0 && $order->getState() !== Order::STATE_CANCELED,
            'partially_invoiced' => $invoiced > 0 && $sum['to_invoice'] > 0 && $order->getState() !== Order::STATE_CANCELED,
            'invoice_unpaid' => (bool)array_filter($invoices, fn($i) => $i['state'] === 'open (not paid)'),
            'not_shipped' => $physical && $sum['shipped'] <= 0 && $sum['to_ship'] > 0,
            'partially_shipped' => $physical && $sum['shipped'] > 0 && $sum['to_ship'] > 0,
            'paid_not_shipped' => $physical && (float)$order->getTotalPaid() > 0 && $sum['to_ship'] > 0,
            'complete_without_shipment' => $physical && $order->getState() === Order::STATE_COMPLETE && !$shipments,
            'partially_refunded' => $refunded > 0 && $refunded + 0.005 < $invoiced,
            'fully_refunded' => $refunded > 0 && $refunded + 0.005 >= $invoiced,
        ]));
        $payment = $order->getPayment();

        return ToolOutcome::ok([
            'increment_id' => $order->getIncrementId(),
            'state' => $order->getState(),
            'status' => $order->getStatus(),
            'created_at' => $order->getCreatedAt(),
            'last_change_at' => $order->getUpdatedAt(),
            'store_id' => (int)$order->getStoreId(),
            'currency' => $order->getOrderCurrencyCode(),
            'flags' => $flags,
            'allowed_actions' => [
                'can_hold' => (bool)$order->canHold(),
                'can_unhold' => (bool)$order->canUnhold(),
                'can_cancel' => (bool)$order->canCancel(),
                'can_invoice' => (bool)$order->canInvoice(),
                'can_ship' => (bool)$order->canShip(),
                'can_creditmemo' => (bool)$order->canCreditmemo(),
                'can_comment' => (bool)$order->canComment(),
            ],
            'totals' => [
                'grand_total' => $grand,
                'invoiced' => $invoiced,
                'paid' => (float)$order->getTotalPaid(),
                'refunded' => $refunded,
                'canceled' => (float)$order->getTotalCanceled(),
                'due' => (float)$order->getTotalDue(),
                'shipping' => (float)$order->getShippingAmount(),
            ],
            'customer' => [
                'name' => $this->pii->name(trim($order->getCustomerFirstname() . ' ' . $order->getCustomerLastname())),
                'email' => $this->pii->email($order->getCustomerEmail()),
                'is_guest' => (bool)$order->getCustomerIsGuest(),
            ],
            'shipping_address' => $order->getShippingAddress() ? $this->pii->address([
                'name' => trim($order->getShippingAddress()->getFirstname() . ' ' . $order->getShippingAddress()->getLastname()),
                'company' => $order->getShippingAddress()->getCompany(),
                'street' => $order->getShippingAddress()->getStreet(),
                'city' => $order->getShippingAddress()->getCity(),
                'region' => $order->getShippingAddress()->getRegion(),
                'postcode' => $order->getShippingAddress()->getPostcode(),
                'country_id' => $order->getShippingAddress()->getCountryId(),
                'telephone' => $order->getShippingAddress()->getTelephone(),
            ]) : null,
            'payment_method' => $payment?->getMethod(),
            'shipping_method' => $order->getShippingDescription(),
            'items' => $items,
            'invoices' => $invoices,
            'shipments' => $shipments,
            'creditmemos' => $creditmemos,
            'status_history' => $history,
        ]);
    }
}
