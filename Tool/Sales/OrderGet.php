<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Sales;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

class OrderGet implements RoleScopedToolInterface
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly PiiMasker $pii,
        private readonly AdminScope $adminScope
    ) {
    }

    public function toolName(): string
    {
        return 'sales_order_get';
    }

    public function toolTitle(): string
    {
        return 'Get order details';
    }

    public function aiGuidance(): string
    {
        return 'One order by its order number (increment_id): items, totals, payment and shipping method, addresses and status history. Personal data is masked unless the admin role may see it.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['increment_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 50]],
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
        if ($scope->isRestricted()) {
            $this->searchCriteriaBuilder->addFilter('store_id', $scope->storeFilter(), 'in');
        }
        $orders = $this->orderRepository->getList(
            $this->searchCriteriaBuilder->addFilter('increment_id', $arguments['increment_id'])->setPageSize(1)->create()
        )->getItems();
        $order = reset($orders);
        if (!$order) {
            return ToolOutcome::fail(sprintf('No order with number "%s".', $arguments['increment_id']));
        }
        $items = [];
        foreach ($order->getItems() as $item) {
            if ($item->getParentItemId()) {
                continue;
            }
            $items[] = [
                'sku' => $item->getSku(),
                'name' => $item->getName(),
                'qty_ordered' => (float)$item->getQtyOrdered(),
                'qty_shipped' => (float)$item->getQtyShipped(),
                'qty_refunded' => (float)$item->getQtyRefunded(),
                'price' => (float)$item->getPrice(),
                'row_total' => (float)$item->getRowTotal(),
                'discount' => (float)$item->getDiscountAmount(),
            ];
        }
        $history = [];
        foreach ((array)$order->getStatusHistories() as $entry) {
            $history[] = ['created_at' => $entry->getCreatedAt(), 'status' => $entry->getStatus(), 'comment' => $entry->getComment()];
        }
        $payment = $order->getPayment();

        return ToolOutcome::ok([
            'id' => (int)$order->getEntityId(),
            'increment_id' => $order->getIncrementId(),
            'status' => $order->getStatus(),
            'state' => $order->getState(),
            'created_at' => $order->getCreatedAt(),
            'store_id' => (int)$order->getStoreId(),
            'currency' => $order->getOrderCurrencyCode(),
            'totals' => [
                'subtotal' => (float)$order->getSubtotal(),
                'discount' => (float)$order->getDiscountAmount(),
                'shipping' => (float)$order->getShippingAmount(),
                'tax' => (float)$order->getTaxAmount(),
                'grand_total' => (float)$order->getGrandTotal(),
                'paid' => (float)$order->getTotalPaid(),
                'refunded' => (float)$order->getTotalRefunded(),
            ],
            'customer' => [
                'email' => $this->pii->email($order->getCustomerEmail()),
                'name' => $this->pii->name(trim($order->getCustomerFirstname() . ' ' . $order->getCustomerLastname())),
                'is_guest' => (bool)$order->getCustomerIsGuest(),
                'group_id' => (int)$order->getCustomerGroupId(),
            ],
            'payment_method' => $payment ? $payment->getMethod() : null,
            'shipping_method' => $order->getShippingDescription(),
            'billing_address' => $order->getBillingAddress() ? $this->address($order->getBillingAddress()) : null,
            'shipping_address' => $order->getShippingAddress() ? $this->address($order->getShippingAddress()) : null,
            'items' => $items,
            'status_history' => $history,
        ]);
    }

    private function address(OrderAddressInterface $address): array
    {
        return $this->pii->address([
            'name' => trim($address->getFirstname() . ' ' . $address->getLastname()),
            'company' => $address->getCompany(),
            'street' => $address->getStreet(),
            'city' => $address->getCity(),
            'region' => $address->getRegion(),
            'postcode' => $address->getPostcode(),
            'country_id' => $address->getCountryId(),
            'telephone' => $address->getTelephone(),
        ]);
    }
}
