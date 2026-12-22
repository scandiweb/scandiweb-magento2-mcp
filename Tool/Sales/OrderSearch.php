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
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Sales\Api\OrderRepositoryInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Tool\AbstractReadTool;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

class OrderSearch extends AbstractReadTool implements RoleScopedToolInterface
{
    public function __construct(
        SearchCriteriaBuilder $searchCriteriaBuilder,
        SortOrderBuilder $sortOrderBuilder,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly PiiMasker $pii,
        private readonly AdminScope $adminScope
    ) {
        parent::__construct($searchCriteriaBuilder, $sortOrderBuilder);
    }

    public function toolName(): string
    {
        return 'sales_order_search';
    }

    public function toolTitle(): string
    {
        return 'Search orders';
    }

    public function aiGuidance(): string
    {
        return 'Find orders by status, date range, order number, customer email or minimum total. Newest first. Dates are compared in UTC, as in sales_order_stats. '
            . 'Customer names and emails are hidden or masked unless the store and the admin role allow personal data; the customer_email filter is then refused. '
            . 'Use sales_order_get for items and addresses.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'status' => ['type' => 'string', 'maxLength' => 32, 'description' => 'e.g. pending, processing, complete, canceled, closed, holded'],
                'created_from' => ['type' => 'string', 'maxLength' => 19, 'format' => 'datetime', 'description' => 'YYYY-MM-DD, UTC'],
                'created_to' => ['type' => 'string', 'maxLength' => 19, 'format' => 'datetime', 'description' => 'YYYY-MM-DD (inclusive), UTC'],
                'increment_id' => ['type' => 'string', 'maxLength' => 50, 'description' => 'Order number shown to customers.'],
                'customer_email' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Exact email. Needs the personal data permission.'],
                'min_grand_total' => ['type' => 'number', 'minimum' => 0],
                'store_id' => ['type' => 'integer', 'minimum' => 0],
            ] + self::pagingSchema(),
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Sales::actions_view';
    }

    public function invoke(array $arguments): ToolOutcome
    {
        if (($arguments['customer_email'] ?? '') !== '' && !$this->pii->canSeePii()) {
            return ToolOutcome::fail($this->pii->isHidden() ? \Scandiweb\Mcp\Model\Privacy\CustomerDataGuard::REASON : 'Your admin role may not see personal data (' . PiiMasker::RESOURCE . '), so it cannot search orders by email address.');
        }
        $filters = [];
        foreach (['status', 'increment_id', 'customer_email', 'store_id'] as $field) {
            if (isset($arguments[$field]) && $arguments[$field] !== '') {
                $filters[] = [$field, $arguments[$field], 'eq'];
            }
        }
        if (!empty($arguments['created_from'])) {
            $filters[] = ['created_at', $arguments['created_from'], 'gteq'];
        }
        if (!empty($arguments['created_to'])) {
            $to = strlen($arguments['created_to']) === 10 ? $arguments['created_to'] . ' 23:59:59' : $arguments['created_to'];
            $filters[] = ['created_at', $to, 'lteq'];
        }
        if (isset($arguments['min_grand_total'])) {
            $filters[] = ['grand_total', $arguments['min_grand_total'], 'gteq'];
        }
        $scope = $this->adminScope->current();
        if ($scope->isRestricted()) {
            $filters[] = ['store_id', $scope->storeFilter(), 'in'];
        }
        $result = $this->orderRepository->getList($this->criteria($filters, $arguments, 'created_at'));
        $items = [];
        foreach ($result->getItems() as $order) {
            $items[] = [
                'id' => (int)$order->getEntityId(),
                'increment_id' => $order->getIncrementId(),
                'status' => $order->getStatus(),
                'state' => $order->getState(),
                'created_at' => $order->getCreatedAt(),
                'store_id' => (int)$order->getStoreId(),
                'grand_total' => (float)$order->getGrandTotal(),
                'currency' => $order->getOrderCurrencyCode(),
                'total_qty_ordered' => (float)$order->getTotalQtyOrdered(),
                'customer_email' => $this->pii->email($order->getCustomerEmail()),
                'customer_name' => $this->pii->name(trim($order->getCustomerFirstname() . ' ' . $order->getCustomerLastname())),
                'customer_is_guest' => (bool)$order->getCustomerIsGuest(),
            ];
        }
        return ToolOutcome::ok($this->paged($items, (int)$result->getTotalCount(), $arguments) + ['note' => 'created_at and the date filters are UTC.']);
    }
}
