<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Sales\Api\Data\CreditmemoCreationArgumentsExtensionInterfaceFactory;
use Magento\Sales\Api\Data\CreditmemoCreationArgumentsInterfaceFactory;
use Magento\Sales\Api\Data\CreditmemoItemCreationInterfaceFactory;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\Data\OrderStatusHistoryInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentItemCreationInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentTrackCreationInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentTrackInterfaceFactory;
use Magento\Sales\Api\InvoiceOrderInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\RefundOrderInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Sales\Api\ShipmentTrackRepositoryInterface;
use Magento\Sales\Api\ShipOrderInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\CreditmemoDocumentFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\Target\OrderActionTarget;
use Scandiweb\Mcp\Model\Inventory\Msi;
use Scandiweb\Mcp\Model\Tool\PiiMasker;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsExtensionInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsInterfaceFactory;
use Magento\Sales\Model\Order\Shipment\CreationArguments;

class OrderActionTargetTest extends TestCase
{
    private OrderManagementInterface&MockObject $management;
    private ShipOrderInterface&MockObject $shipOrder;
    private OrderRepositoryInterface&MockObject $repository;
    private ?Msi $msi = null;
    private RefundOrderInterface&MockObject $refundOrder;
    private bool $autoReturn = false;
    private bool $salesInventory = true;

    private function order(array $can = [], array $items = []): Order&MockObject
    {
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->onlyMethods([
            'canHold', 'canUnhold', 'canCancel', 'canComment', 'canInvoice', 'canShip', 'canCreditmemo',
            'getIncrementId', 'getEntityId', 'getStatus', 'getOrderCurrencyCode', 'getStoreId', 'getAllVisibleItems', 'getHoldBeforeStatus', 'getStore',
        ])->getMock();
        $store = $this->createMock(\Magento\Store\Model\Store::class);
        $store->method('getWebsiteId')->willReturn(2);
        $order->method('getStore')->willReturn($store);
        foreach (['canHold', 'canUnhold', 'canCancel', 'canComment', 'canInvoice', 'canShip', 'canCreditmemo'] as $m) {
            $order->method($m)->willReturn($can[$m] ?? false);
        }
        $order->method('getIncrementId')->willReturn('100000042');
        $order->method('getEntityId')->willReturn(42);
        $order->method('getStatus')->willReturn('pending');
        $order->method('getOrderCurrencyCode')->willReturn('EUR');
        $order->method('getStoreId')->willReturn(1);
        $order->method('getHoldBeforeStatus')->willReturn('pending');
        $order->method('getAllVisibleItems')->willReturn(array_map(function (array $i) {
            $item = $this->getMockBuilder(Order\Item::class)->disableOriginalConstructor()
                ->onlyMethods(['getItemId', 'getSku', 'getQtyToShip', 'getQtyToRefund', 'getIsVirtual'])->getMock();
            $item->method('getItemId')->willReturn($i[0]);
            $item->method('getSku')->willReturn($i[1]);
            $item->method('getQtyToShip')->willReturn($i[2]);
            $item->method('getQtyToRefund')->willReturn($i[2]);
            $item->method('getIsVirtual')->willReturn(false);
            return $item;
        }, $items));
        return $order;
    }

    private function target(Order $order): OrderActionTarget
    {
        $modules = $this->createMock(ModuleManager::class);
        $modules->method('isEnabled')->willReturnCallback(fn() => $this->salesInventory);
        $this->repository = $this->createMock(OrderRepositoryInterface::class);
        $result = $this->createMock(OrderSearchResultInterface::class);
        $result->method('getItems')->willReturn([$order]);
        $this->repository->method('getList')->willReturn($result);
        $this->repository->method('get')->willReturn($order);
        $criteria = $this->createMock(SearchCriteriaBuilder::class);
        $criteria->method('addFilter')->willReturnSelf();
        $criteria->method('setPageSize')->willReturnSelf();
        $criteria->method('create')->willReturn($this->createMock(SearchCriteria::class));
        $this->management = $this->createMock(OrderManagementInterface::class);
        $this->shipOrder = $this->createMock(ShipOrderInterface::class);
        $this->refundOrder = $this->createMock(RefundOrderInterface::class);
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnCallback(fn($path) => $path === 'cataloginventory/item_options/auto_return' && $this->autoReturn);
        $documents = $this->createMock(CreditmemoDocumentFactory::class);
        $documents->method('createFromOrder')->willReturn($this->createMock(\Magento\Sales\Api\Data\CreditmemoInterface::class));
        $creditmemoArguments = $this->createMock(CreditmemoCreationArgumentsInterfaceFactory::class);
        $creditmemoArguments->method('create')->willReturnCallback(fn() => new \Magento\Sales\Model\Order\Creditmemo\CreationArguments());
        $creditmemoExtension = $this->createMock(CreditmemoCreationArgumentsExtensionInterfaceFactory::class);
        $creditmemoExtension->method('create')->willReturnCallback(fn() => new class implements \Magento\Sales\Api\Data\CreditmemoCreationArgumentsExtensionInterface {
            private ?array $items = null;

            public function getReturnToStockItems(): ?array
            {
                return $this->items;
            }

            public function setReturnToStockItems($returnToStockItems)
            {
                $this->items = $returnToStockItems;
                return $this;
            }
        });
        $items = $this->createMock(CreditmemoItemCreationInterfaceFactory::class);
        $items->method('create')->willReturnCallback(fn() => new \Magento\Sales\Model\Order\Creditmemo\ItemCreation());
        return new OrderActionTarget(
            $this->repository,
            $criteria,
            $this->management,
            $this->createMock(InvoiceOrderInterface::class),
            $this->shipOrder,
            $this->refundOrder,
            $this->createMock(ShipmentRepositoryInterface::class),
            $this->createMock(ShipmentTrackRepositoryInterface::class),
            $this->createMock(ShipmentTrackInterfaceFactory::class),
            $this->createMock(ShipmentItemCreationInterfaceFactory::class),
            $this->createMock(ShipmentTrackCreationInterfaceFactory::class),
            $items,
            $creditmemoArguments,
            $documents,
            $this->createMock(OrderStatusHistoryInterfaceFactory::class),
            $config,
            $this->createMock(PiiMasker::class),
            $this->msi ?? $this->createMock(Msi::class),
            $this->argumentsFactory(),
            $this->createMock(ShipmentCreationArgumentsExtensionInterfaceFactory::class),
            $creditmemoExtension,
            $modules,
            $this->createMock(\Magento\Sales\Model\Order\Email\Sender\OrderCommentSender::class)
        );
    }

    public function testAclFollowsMagentoAndNotifyNeedsEmailsResource(): void
    {
        $t = $this->target($this->order());
        $this->assertSame(['Magento_Sales::hold'], $t->requiredPermissionsFor(['action' => 'hold', 'params' => []]));
        $this->assertSame(['Magento_Sales::comment', 'Magento_Sales::emails'], $t->requiredPermissionsFor(['action' => 'comment', 'params' => ['notify_customer' => true]]));
        $this->expectException(LocalizedException::class);
        $t->requiredPermissionsFor(['action' => 'delete']);
    }

    public function testRefusedWhenMagentoSaysNo(): void
    {
        $this->expectExceptionMessageMatches('/canHold\(\) is false/');
        $this->target($this->order(['canHold' => false]))->prepare('hold', '100000042', []);
    }

    public function testHoldIsRevertibleAndProposalSaysWhatHappens(): void
    {
        $t = $this->target($this->order(['canHold' => true]));
        $p = $t->prepare('hold', '100000042', []);
        $this->assertSame('hold', $p['payload']['action']);
        $this->assertSame(42, $p['payload']['order_id']);
        $this->assertTrue($t->isRevertible($p['payload']));
        $this->assertSame(['Magento_Sales::unhold'], $t->getRevertAclResourcesFor($p['payload']));
        $this->assertStringContainsString('order #100000042', $p['label']);
    }

    public function testOneWayActionsSayTheyCannotBeUndone(): void
    {
        $t = $this->target($this->order(['canCancel' => true]));
        $p = $t->prepare('cancel', '100000042', []);
        $this->assertFalse($t->isRevertible($p['payload']));
        $this->assertContains('This cannot be undone.', $p['payload']['what_happens']);
    }

    public function testRevertOfHoldUnholdsOnlyWhileStillOnHold(): void
    {
        $t = $this->target($this->order(['canUnhold' => true]));
        $this->management->expects($this->once())->method('unHold')->with(42);
        $t->revertAction(['action' => 'hold', 'order_id' => 42]);

        $t = $this->target($this->order(['canUnhold' => false]));
        $this->management->expects($this->never())->method('unHold');
        $this->expectExceptionMessageMatches('/not on hold/');
        $t->revertAction(['action' => 'hold', 'order_id' => 42]);
    }

    public function testShipQtyIsCheckedAgainstWhatIsLeft(): void
    {
        $t = $this->target($this->order(['canShip' => true], [[7, 'TSHIRT', 3.0]]));
        $p = $t->prepare('ship', '100000042', ['items' => [['sku' => 'tshirt', 'qty' => 2]]]);
        $this->assertSame([7 => 2.0], $p['payload']['params']['items']);
        $this->expectExceptionMessageMatches('/at most 3/');
        $t->prepare('ship', '100000042', ['items' => [['sku' => 'TSHIRT', 'qty' => 4]]]);
    }

    public function testCancelThatMagentoDidNotDoFails(): void
    {
        $t = $this->target($this->order(['canCancel' => true]));
        $this->management->method('cancel')->willReturn(false);
        $this->expectException(LocalizedException::class);
        $t->execute(['action' => 'cancel', 'order_id' => 42, 'params' => []]);
    }

    public function testApprovalRechecksTheOrder(): void
    {
        $t = $this->target($this->order(['canInvoice' => false]));
        $this->expectExceptionMessageMatches('/nothing to invoice/');
        $t->execute(['action' => 'invoice', 'order_id' => 42, 'params' => []]);
    }

    private function argumentsFactory(): ShipmentCreationArgumentsInterfaceFactory
    {
        $factory = $this->createMock(ShipmentCreationArgumentsInterfaceFactory::class);
        $factory->method('create')->willReturnCallback(function () {
            $args = $this->getMockBuilder(CreationArguments::class)->disableOriginalConstructor()
                ->onlyMethods(['getExtensionAttributes', 'setExtensionAttributes'])->getMock();
            $ext = new \Magento\Sales\Api\Data\ShipmentCreationArgumentsExtension([]);
            $args->method('getExtensionAttributes')->willReturnCallback(fn() => $ext);
            return $args;
        });
        return $factory;
    }

    private function msiWith(array $sources): void
    {
        $this->msi = $this->createMock(Msi::class);
        $this->msi->method('isEnabled')->willReturn(true);
        $this->msi->method('sourcesForWebsite')->with(2)->willReturn($sources);
    }

    public function testShipOnSeveralSourcesAsksWhichOne(): void
    {
        $this->msiWith(['eu_main' => 'EU Main', 'gildan' => 'Gildan']);
        $t = $this->target($this->order(['canShip' => true], [[7, 'tshirt', 3]]));
        try {
            $t->prepare('ship', '100000042', []);
            $this->fail('expected a question');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('Which source ships it', $e->getMessage());
            $this->assertStringContainsString('eu_main (EU Main), gildan (Gildan)', $e->getMessage());
        }
        $p = $t->prepare('ship', '100000042', ['source_code' => 'gildan'])['payload'];
        $this->assertSame('gildan', $p['params']['source_code']);
        $this->assertContains('Ships from source gildan (Gildan); MSI deducts the stock there.', $p['what_happens']);
        $this->expectExceptionMessage('does not ship for this order');
        $t->prepare('ship', '100000042', ['source_code' => 'nope']);
    }

    public function testShipOnOneSourceUsesItAndPassesItToMagento(): void
    {
        $this->msiWith(['ie_main' => 'ROI Main']);
        $t = $this->target($this->order(['canShip' => true], [[7, 'tshirt', 3]]));
        $p = $t->prepare('ship', '100000042', [])['payload'];
        $this->assertSame('ie_main', $p['params']['source_code']);
        $this->shipOrder->expects($this->once())->method('execute')
            ->with(42, [], false, false, null, [], [], $this->callback(fn($a) => $a->getExtensionAttributes()->getSourceCode() === 'ie_main'))
            ->willReturn(5);
        $this->assertSame(['shipment_id' => 5], $t->execute($p));
    }

    public function testShipRefusedOnPartlyInstalledMsi(): void
    {
        $this->msi = $this->createMock(Msi::class);
        $this->msi->method('isPartial')->willReturn(true);
        $this->msi->method('partialReason')->willReturn('Multi-Source Inventory is only partly installed');
        $this->expectExceptionMessage('only partly installed');
        $this->target($this->order(['canShip' => true], [[7, 'tshirt', 3]]))->prepare('ship', '100000042', []);
    }

    public function testCreditmemoReturnsToStockByStoreSettingAndSaysSo(): void
    {
        $this->autoReturn = true;
        $t = $this->target($this->order(['canCreditmemo' => true], [[7, 'tshirt', 2.0]]));
        $p = $t->prepare('creditmemo', '100000042', [])['payload'];
        $this->assertTrue($p['params']['return_to_stock']);
        $this->assertContains('The refunded items go back to stock (salable quantity goes up).', $p['what_happens']);

        $this->autoReturn = false;
        $t = $this->target($this->order(['canCreditmemo' => true], [[7, 'tshirt', 2.0]]));
        $p = $t->prepare('creditmemo', '100000042', [])['payload'];
        $this->assertFalse($p['params']['return_to_stock']);
        $this->assertContains('The refunded items are not returned to stock; stock stays as it is.', $p['what_happens']);
        $this->refundOrder->expects($this->once())->method('execute')->with(42, [], false, false, null, null)->willReturn(9);
        $this->assertSame(['creditmemo_id' => 9], $t->execute($p));
    }

    public function testReturnToStockIsRefusedWhenTheStoreCannotDoIt(): void
    {
        $this->autoReturn = true;
        $this->salesInventory = false;
        $t = $this->target($this->order(['canCreditmemo' => true], [[7, 'tshirt', 2.0]]));
        $this->assertFalse($t->prepare('creditmemo', '100000042', [])['payload']['params']['return_to_stock']);
        $this->expectExceptionMessage('cannot return refunded items to stock');
        $t->prepare('creditmemo', '100000042', ['return_to_stock' => true]);
    }

    public function testCreditmemoWithReturnToStockListsRefundedItemsAndTheirChildren(): void
    {
        $order = $this->order(['canCreditmemo' => true], [[7, 'shirt', 2.0], [8, 'mug', 1.0]]);
        $child = $this->getMockBuilder(Order\Item::class)->disableOriginalConstructor()->onlyMethods(['getItemId', 'isDummy'])->getMock();
        $child->method('getItemId')->willReturn(70);
        $child->method('isDummy')->willReturn(true);
        $order->getAllVisibleItems()[0]->addChildItem($child);
        $t = $this->target($order);
        $p = $t->prepare('creditmemo', '100000042', ['items' => [['sku' => 'shirt', 'qty' => 1]], 'return_to_stock' => true])['payload'];
        $this->assertTrue($p['params']['return_to_stock']);
        $this->refundOrder->expects($this->once())->method('execute')
            ->with(42, $this->anything(), false, false, null, $this->callback(
                fn($a) => $a->getExtensionAttributes()->getReturnToStockItems() === [7, 70] && (float)$a->getShippingAmount() === 0.0
            ))->willReturn(9);
        $t->execute($p);
    }
}
