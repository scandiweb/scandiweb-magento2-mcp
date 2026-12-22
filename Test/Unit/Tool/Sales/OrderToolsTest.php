<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Tool\Sales;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Acl\RoleScope;
use Scandiweb\Mcp\Model\Change\Target\OrderActionTarget;
use Scandiweb\Mcp\Model\Tool\PiiMasker;
use Scandiweb\Mcp\Tool\Customer\CustomerSearch;
use Scandiweb\Mcp\Tool\Sales\OrderGet;
use Scandiweb\Mcp\Tool\Sales\OrderSearch;
use Scandiweb\Mcp\Tool\Sales\OrderStats;

class OrderToolsTest extends TestCase
{
    private function pii(bool $allowed): PiiMasker
    {
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn($allowed);
        return new PiiMasker($authorization, $this->createMock(\Scandiweb\Mcp\Model\Privacy\CustomerDataGuard::class));
    }

    private function scope(): AdminScope
    {
        $scope = $this->createMock(AdminScope::class);
        $scope->method('current')->willReturn(RoleScope::all());
        return $scope;
    }

    public function testOrderGetUsesTheSharedLookupWithStoreIdAndMasksComments(): void
    {
        $history = new \Magento\Framework\DataObject(['created_at' => '2026-12-01', 'status' => 'pending', 'comment' => 'Customer jane.doe@example.com called']);
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()
            ->onlyMethods(['getItems', 'getStatusHistories', 'getPayment', 'getBillingAddress', 'getShippingAddress', 'getCustomerEmail'])->getMock();
        $order->method('getItems')->willReturn([]);
        $order->method('getStatusHistories')->willReturn([$history]);
        $order->method('getCustomerEmail')->willReturn('jane.doe@example.com');
        $target = $this->createMock(OrderActionTarget::class);
        $target->expects($this->once())->method('orderByIncrement')->with('100000042', 2, null)->willReturn($order);

        $out = (new OrderGet($target, $this->pii(false), $this->scope()))->invoke(['increment_id' => '100000042', 'store_id' => 2])->payload();
        $this->assertSame('Customer j***@e***.com called', $out['status_history'][0]['comment']);
        $this->assertSame('j***@e***.com', $out['customer']['email']);
    }

    public function testEmailFiltersAreRefusedWithoutThePersonalDataPermission(): void
    {
        $orders = $this->createMock(OrderRepositoryInterface::class);
        $orders->expects($this->never())->method('getList');
        $search = new OrderSearch($this->createMock(SearchCriteriaBuilder::class), $this->createMock(SortOrderBuilder::class), $orders, $this->pii(false), $this->scope());
        $outcome = $search->invoke(['customer_email' => 'jane@example.com']);
        $this->assertTrue($outcome->failed());
        $this->assertStringContainsString('cannot search orders by email', (string)$outcome->failureText());

        $customers = $this->createMock(CustomerRepositoryInterface::class);
        $customers->expects($this->never())->method('getList');
        $search = new CustomerSearch($this->createMock(SearchCriteriaBuilder::class), $this->createMock(SortOrderBuilder::class), $customers, $this->pii(false), $this->scope());
        $outcome = $search->invoke(['email' => 'jane@example.com']);
        $this->assertTrue($outcome->failed());
        $this->assertStringContainsString('cannot search customers by email', (string)$outcome->failureText());
    }

    /**
     * @return array{0: OrderStats, 1: \ArrayObject}
     */
    private function stats(): array
    {
        $log = new \ArrayObject();
        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturnCallback(function () use ($log) {
            $filters = new \ArrayObject();
            $log[] = $filters;
            $collection = $this->createMock(Collection::class);
            $collection->method('addFieldToFilter')->willReturnCallback(function ($field, $condition) use ($filters, $collection) {
                $filters[] = [$field, $condition];
                return $collection;
            });
            $collection->method('getSize')->willReturnCallback(fn() => in_array(['main_table.state', 'canceled'], (array)$filters, true) ? 2 : 5);
            $select = $this->createMock(Select::class);
            foreach (['reset', 'columns', 'group', 'order', 'limit'] as $m) {
                $select->method($m)->willReturnSelf();
            }
            $collection->method('getSelect')->willReturn($select);
            $connection = $this->createMock(AdapterInterface::class);
            $connection->method('fetchAll')->willReturn([]);
            $collection->method('getConnection')->willReturn($connection);
            return $collection;
        });
        return [new OrderStats($factory, $this->createMock(StoreManagerInterface::class), $this->scope()), $log];
    }

    public function testOrderStatsLeavesCanceledOutUnlessAStatusIsGiven(): void
    {
        [$stats, $log] = $this->stats();
        $out = $stats->invoke([])->payload();
        $this->assertSame(5, $out['orders_total']);
        $this->assertSame(2, $out['canceled_orders']);
        $this->assertContains(['main_table.state', ['neq' => 'canceled']], (array)$log[0]);
        $this->assertStringContainsString('Canceled orders are excluded', $out['note']);

        [$stats, $log] = $this->stats();
        $out = $stats->invoke(['status' => 'canceled'])->payload();
        $this->assertArrayNotHasKey('canceled_orders', $out);
        $this->assertCount(1, $log);
        $this->assertSame([['main_table.status', 'canceled']], (array)$log[0]);
    }
}
