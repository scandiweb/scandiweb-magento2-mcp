<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Sales\Api\Data\CreditmemoCreationArgumentsExtensionInterfaceFactory;
use Magento\Sales\Api\Data\CreditmemoCreationArgumentsInterfaceFactory;
use Magento\Sales\Api\Data\CreditmemoItemCreationInterfaceFactory;
use Magento\Sales\Api\Data\OrderStatusHistoryInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentItemCreationInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsExtensionInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsInterfaceFactory;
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
use Magento\Store\Model\ScopeInterface;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;
use Scandiweb\Mcp\Model\Inventory\Msi;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

/**
 * One-way order actions (hold, cancel, invoice, ship, refund, ...). Each is checked with Magento's own can*()
 * when proposed and again when approved, and runs through the Magento sales service contracts.
 * Only hold and unhold can be reverted (by running the opposite).
 */
class OrderActionTarget implements RevertibleActionTargetInterface
{
    public const TYPE = 'sales_order_action';

    /** Magento's own ACL for each action (the same resources the admin order page uses). */
    public const ACL = [
        'hold' => 'Magento_Sales::hold',
        'unhold' => 'Magento_Sales::unhold',
        'cancel' => 'Magento_Sales::cancel',
        'comment' => 'Magento_Sales::comment',
        'email' => 'Magento_Sales::email',
        'invoice' => 'Magento_Sales::invoice',
        'ship' => 'Magento_Sales::ship',
        'track' => 'Magento_Sales::shipment',
        'creditmemo' => 'Magento_Sales::creditmemo',
    ];
    public const LABELS = [
        'hold' => 'Put order on hold',
        'unhold' => 'Release order from hold',
        'cancel' => 'Cancel order',
        'comment' => 'Add order comment',
        'email' => 'Resend order confirmation email',
        'invoice' => 'Create invoice',
        'ship' => 'Create shipment',
        'track' => 'Add shipment tracking',
        'creditmemo' => 'Create offline credit memo (refund)',
    ];
    private const NOTIFY_ACL = 'Magento_Sales::emails';
    private const AUTO_RETURN = 'cataloginventory/item_options/auto_return';

    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly OrderManagementInterface $orderManagement,
        private readonly InvoiceOrderInterface $invoiceOrder,
        private readonly ShipOrderInterface $shipOrder,
        private readonly RefundOrderInterface $refundOrder,
        private readonly ShipmentRepositoryInterface $shipmentRepository,
        private readonly ShipmentTrackRepositoryInterface $trackRepository,
        private readonly ShipmentTrackInterfaceFactory $trackFactory,
        private readonly ShipmentItemCreationInterfaceFactory $shipmentItemFactory,
        private readonly ShipmentTrackCreationInterfaceFactory $trackCreationFactory,
        private readonly CreditmemoItemCreationInterfaceFactory $creditmemoItemFactory,
        private readonly CreditmemoCreationArgumentsInterfaceFactory $creditmemoArgumentsFactory,
        private readonly CreditmemoDocumentFactory $creditmemoDocumentFactory,
        private readonly OrderStatusHistoryInterfaceFactory $historyFactory,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly PiiMasker $pii,
        private readonly Msi $msi,
        private readonly ShipmentCreationArgumentsInterfaceFactory $shipmentArgumentsFactory,
        private readonly ShipmentCreationArgumentsExtensionInterfaceFactory $shipmentArgumentsExtensionFactory,
        private readonly CreditmemoCreationArgumentsExtensionInterfaceFactory $creditmemoArgumentsExtensionFactory,
        private readonly ModuleManager $moduleManager,
        private readonly \Magento\Sales\Model\Order\Email\Sender\OrderCommentSender $commentSender
    ) {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return 'Magento_Sales::actions_view';
    }

    public function getFields(): array
    {
        return ['action' => 'text', 'order_id' => 'number', 'increment_id' => 'text', 'params' => 'text', 'what_happens' => 'text'];
    }

    public function load(string $ref, ?int $storeId): array
    {
        return ['label' => $ref, 'values' => []];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $this->execute($values);
    }

    public function requiredPermissionsFor(array $payload): array
    {
        $action = (string)($payload['action'] ?? '');
        $acl = [self::ACL[$action] ?? throw new LocalizedException(__('Unknown order action %1.', $action))];
        if (!empty($payload['params']['notify_customer'])) {
            $acl[] = self::NOTIFY_ACL;
        }
        return array_values(array_unique($acl));
    }

    public function isRevertible(array $payload): bool
    {
        return in_array($payload['action'] ?? null, ['hold', 'unhold'], true);
    }

    public function getRevertAclResourcesFor(array $payload): array
    {
        return [($payload['action'] ?? '') === 'hold' ? self::ACL['unhold'] : self::ACL['hold']];
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        $order = $this->orderById((int)$payload['order_id']);
        $opposite = $payload['action'] === 'hold' ? 'unhold' : 'hold';
        $this->assertPossible($opposite, $order);
        $opposite === 'unhold' ? $this->orderManagement->unHold($order->getEntityId()) : $this->orderManagement->hold($order->getEntityId());
        return ['reverted_with' => $opposite];
    }

    /**
     * Validates the action against the order as it is now and builds the payload shown to the approver.
     *
     * @return array{ref: string, label: string, payload: array}
     */
    /**
     * @param int[]|null $allowedStoreIds see orderByIncrement()
     */
    public function prepare(string $action, string $incrementId, array $params, ?array $allowedStoreIds = null): array
    {
        if (!isset(self::ACL[$action])) {
            throw new LocalizedException(__('Unknown order action %1.', $action));
        }
        $order = $this->orderByIncrement($incrementId, isset($params['store_id']) ? (int)$params['store_id'] : null, $allowedStoreIds);
        unset($params['store_id']);
        $this->assertPossible($action, $order);
        $notify = !empty($params['notify_customer']);
        $clean = ['notify_customer' => $notify];
        $currency = (string)$order->getOrderCurrencyCode();
        $lines = [];
        switch ($action) {
            case 'hold':
                $lines[] = sprintf('The order goes on hold (now: %s). While on hold it cannot be invoiced, shipped or refunded.', $order->getStatus());
                $lines[] = 'Revert releases the hold again.';
                break;
            case 'unhold':
                $lines[] = sprintf('The hold is released; the order goes back to status "%s".', (string)$order->getHoldBeforeStatus());
                $lines[] = 'Revert puts the order on hold again.';
                break;
            case 'cancel':
                $lines[] = sprintf('The order is canceled (now: %s). Items not yet invoiced are canceled.', $order->getStatus());
                if ((float)$order->getTotalInvoiced() > 0) {
                    $lines[] = sprintf('Already invoiced (%s %s) stays invoiced; only the rest is canceled.', $this->money($order->getTotalInvoiced()), $currency);
                }
                break;
            case 'comment':
                $comment = trim(strip_tags((string)($params['comment'] ?? '')));
                $status = $this->status($order, (string)($params['status'] ?? ''));
                if ($comment === '' && $status === null) {
                    throw new LocalizedException(__('Give a comment, a new status, or both.'));
                }
                $clean['comment'] = $comment;
                $clean['visible_on_front'] = !empty($params['visible_on_front']);
                if ($status !== null) {
                    $clean['status'] = $status;
                    $lines[] = sprintf('Changes the order status from "%s" to "%s" (the order state "%s" stays).', $order->getStatusLabel() ?: $order->getStatus(),
                        $order->getConfig()->getStatusLabel($status) ?: $status, $order->getState());
                }
                $lines[] = $comment !== '' ? 'Adds this comment to the order history: "' . $comment . '"' : 'Adds a history entry without a comment.';
                $lines[] = $clean['visible_on_front'] ? 'The customer can see it in their account.' : 'Not shown to the customer in their account.';
                if ($notify) {
                    $this->assertEmailEnabled($order, 'sales_email/order_comment/enabled', 'Order comment emails');
                }
                break;
            case 'email':
                $this->assertEmailEnabled($order, 'sales_email/order/enabled', 'Order emails');
                $lines[] = sprintf('Sends the order confirmation email again to %s.', (string)$this->pii->email($order->getCustomerEmail()));
                $notify = true;
                $clean = [];
                break;
            case 'invoice':
                [$qtys, $described] = $this->resolveItems($order, (array)($params['items'] ?? []), 'invoice');
                $clean['items'] = $qtys;
                $lines[] = $qtys ? 'Creates an invoice for: ' . $described . '.' : 'Creates one invoice for everything not invoiced yet: ' . $described . '.';
                if (!$qtys) {
                    $lines[] = sprintf('Amount: about %s %s.', $this->money((float)$order->getGrandTotal() - (float)$order->getTotalInvoiced()), $currency);
                } else {
                    $lines[] = 'Shipping, tax and discounts are split by Magento as in the admin "Invoice" page for these quantities.';
                }
                $lines[] = sprintf('The payment is recorded as received offline (payment method: %s). No card or payment gateway is charged.', $order->getPayment()?->getMethod());
                break;
            case 'ship':
                [$qtys, $described] = $this->resolveItems($order, (array)($params['items'] ?? []), 'ship');
                $clean['items'] = $qtys;
                $clean['tracks'] = $this->cleanTracks((array)($params['tracks'] ?? []));
                $lines[] = 'Creates a shipment for: ' . $described . '.';
                if ($source = $this->shipSource($order, isset($params['source_code']) ? (string)$params['source_code'] : null)) {
                    $clean['source_code'] = $source[0];
                    $lines[] = sprintf('Ships from source %s (%s); MSI deducts the stock there.', $source[0], $source[1]);
                }
                foreach ($clean['tracks'] as $t) {
                    $lines[] = sprintf('Tracking: %s %s (%s).', $t['title'], $t['number'], $t['carrier_code']);
                }
                break;
            case 'track':
                $shipment = $this->shipmentFor($order, isset($params['shipment']) ? (string)$params['shipment'] : null);
                [$clean['track']] = $this->cleanTracks([$params]) ?: throw new LocalizedException(__('A tracking number is required.'));
                $clean['shipment_id'] = (int)$shipment->getEntityId();
                $clean['notify_customer'] = false;
                $notify = false;
                $lines[] = sprintf('Adds tracking %s %s (%s) to shipment #%s.', $clean['track']['title'], $clean['track']['number'], $clean['track']['carrier_code'], $shipment->getIncrementId());
                $lines[] = 'The customer is not emailed by this action.';
                break;
            case 'creditmemo':
                [$qtys, $described] = $this->resolveItems($order, (array)($params['items'] ?? []), 'refund');
                $clean['items'] = $qtys;
                if (isset($params['shipping_amount'])) {
                    $clean['shipping_amount'] = (float)$params['shipping_amount'];
                } elseif ($qtys) {
                    $clean['shipping_amount'] = 0.0;
                }
                foreach (['adjustment_refund' => 'adjustment_positive', 'adjustment_fee' => 'adjustment_negative'] as $in => $key) {
                    if (isset($params[$in]) && (float)$params[$in] > 0) {
                        $clean[$key] = round((float)$params[$in], 4);
                    }
                }
                $clean['return_to_stock'] = isset($params['return_to_stock'])
                    ? (bool)$params['return_to_stock']
                    : $this->canReturnToStock() && $this->scopeConfig->isSetFlag(self::AUTO_RETURN, ScopeInterface::SCOPE_STORE, $order->getStoreId());
                if ($clean['return_to_stock'] && !$this->canReturnToStock()) {
                    throw new LocalizedException(__('This store cannot return refunded items to stock (Magento_SalesInventory is off). Propose the refund with return_to_stock false.'));
                }
                $preview = $this->creditmemoDocumentFactory->createFromOrder($order, $this->creditmemoItems($qtys), null, false, $this->creditmemoArguments($clean));
                // Same rule as Magento's TotalsValidator, which otherwise refuses the credit memo only at approval.
                $paid = round((float)$order->getBaseTotalPaid(), 2);
                $refunded = round((float)$order->getBaseTotalRefunded(), 2);
                if (round($refunded + (float)$preview->getBaseGrandTotal(), 2) > $paid) {
                    throw new LocalizedException(__('This credit memo would refund %1, but only %2 is left to refund on order #%3 (paid %4, refunded so far %5). Lower the quantities, shipping or adjustment refund.',
                        $this->money($preview->getBaseGrandTotal()), $this->money(max(0, $paid - $refunded)), $order->getIncrementId(), $this->money($paid), $this->money($refunded)));
                }
                $lines[] = 'Creates a credit memo for: ' . $described . '.';
                $lines[] = sprintf('Refund total: %s %s (shipping refunded: %s%s%s).', $this->money($preview->getGrandTotal()), $currency, $this->money($preview->getShippingAmount()),
                    isset($clean['adjustment_positive']) ? ', adjustment refund: ' . $this->money($clean['adjustment_positive']) : '',
                    isset($clean['adjustment_negative']) ? ', adjustment fee kept: ' . $this->money($clean['adjustment_negative']) : '');
                $lines[] = $clean['return_to_stock']
                    ? 'The refunded items go back to stock (salable quantity goes up).'
                    : 'The refunded items are not returned to stock; stock stays as it is.';
                $lines[] = 'Offline refund: Magento records the refund only. No money goes back through the payment gateway; refund it there by hand if needed.';
                break;
        }
        if ($action !== 'track' && $action !== 'email') {
            $lines[] = $notify ? 'The customer is emailed about it.' : 'The customer is not emailed.';
        }
        if (!$this->isRevertible(['action' => $action])) {
            $lines[] = 'This cannot be undone.';
        }
        return [
            'ref' => (string)$order->getIncrementId(),
            'label' => sprintf('%s — order #%s', self::LABELS[$action], $order->getIncrementId()),
            'payload' => [
                'action' => $action,
                'order_id' => (int)$order->getEntityId(),
                'increment_id' => (string)$order->getIncrementId(),
                'params' => $clean,
                'what_happens' => $lines,
            ],
        ];
    }

    public function execute(array $payload): mixed
    {
        $action = (string)$payload['action'];
        $p = (array)($payload['params'] ?? []);
        $order = $this->orderById((int)$payload['order_id']);
        $this->assertPossible($action, $order);
        $id = (int)$order->getEntityId();
        $notify = !empty($p['notify_customer']);
        switch ($action) {
            case 'hold':
                $this->orderManagement->hold($id);
                break;
            case 'unhold':
                $this->orderManagement->unHold($id);
                break;
            case 'cancel':
                if (!$this->orderManagement->cancel($id)) {
                    throw new LocalizedException(__('Magento did not cancel order #%1.', $order->getIncrementId()));
                }
                break;
            case 'comment':
                if (!empty($p['status'])) {
                    // OrderManagement::addComment refuses a status change; the admin's own path is addCommentToStatusHistory + save.
                    $this->status($order, (string)$p['status']);
                    $history = $order->addCommentToStatusHistory((string)$p['comment'], (string)$p['status'], !empty($p['visible_on_front']));
                    $history->setIsCustomerNotified($notify ? 1 : 0);
                    $this->orderRepository->save($order);
                    if ($notify) {
                        try {
                            $this->commentSender->send($order, true, (string)$p['comment']);
                        } catch (\Throwable $e) {
                            return ['done' => 'comment', 'status' => (string)$p['status'], 'email_sent' => false,
                                'warning' => 'The status and comment were saved, but the email to the customer failed: ' . $e->getMessage()];
                        }
                    }
                    break;
                }
                $history = $this->historyFactory->create();
                $history->setComment((string)$p['comment'])
                    ->setStatus($order->getStatus())
                    ->setEntityName('order')
                    ->setIsCustomerNotified($notify ? 1 : 0)
                    ->setIsVisibleOnFront(!empty($p['visible_on_front']) ? 1 : 0);
                try {
                    $this->orderManagement->addComment($id, $history);
                } catch (\Magento\Framework\Exception\MailException $e) {
                    // addComment() saves the comment before it sends the email, so the comment is already there.
                    return ['done' => 'comment', 'email_sent' => false, 'warning' => 'The comment was added, but the email to the customer failed: ' . $e->getMessage()];
                }
                break;
            case 'email':
                if (!$this->orderManagement->notify($id)) {
                    throw new LocalizedException(__('Magento did not send the order email (sending is off or the mail server refused it).'));
                }
                break;
            case 'invoice':
                $items = [];
                foreach ((array)($p['items'] ?? []) as $itemId => $qty) {
                    $items[] = self::item(new \Magento\Sales\Model\Order\Invoice\ItemCreation(), (int)$itemId, (float)$qty);
                }
                return ['invoice_id' => (int)$this->invoiceOrder->execute($id, false, $items, $notify)];
            case 'ship':
                $tracks = [];
                foreach ((array)($p['tracks'] ?? []) as $t) {
                    $tracks[] = $this->trackCreationFactory->create()->setCarrierCode($t['carrier_code'])->setTitle($t['title'])->setTrackNumber($t['number']);
                }
                $items = [];
                foreach ((array)($p['items'] ?? []) as $itemId => $qty) {
                    $items[] = self::item($this->shipmentItemFactory->create(), (int)$itemId, (float)$qty);
                }
                $arguments = null;
                if (!empty($p['source_code']) && $this->msi->isEnabled()) {
                    // Without it MSI deducts multi-source stores from the default source, not the warehouse that ships.
                    $arguments = $this->shipmentArgumentsFactory->create();
                    $extension = $arguments->getExtensionAttributes() ?? $this->shipmentArgumentsExtensionFactory->create();
                    $extension->setSourceCode((string)$p['source_code']);
                    $arguments->setExtensionAttributes($extension);
                }
                return ['shipment_id' => (int)$this->shipOrder->execute($id, $items, $notify, false, null, $tracks, [], $arguments)];
            case 'track':
                $t = $p['track'];
                $track = $this->trackFactory->create();
                $track->setOrderId($id)->setParentId((int)$p['shipment_id'])
                    ->setCarrierCode($t['carrier_code'])->setTitle($t['title'])->setTrackNumber($t['number']);
                return ['track_id' => (int)$this->trackRepository->save($track)->getEntityId()];
            case 'creditmemo':
                return ['creditmemo_id' => (int)$this->refundOrder->execute($id, $this->creditmemoItems((array)($p['items'] ?? [])), $notify, false, null, $this->creditmemoArguments($p, $order))];
        }
        return ['done' => $action];
    }

    /**
     * The MSI source a shipment deducts from: the one given (must sell for the order's website), the only source
     * of that website's stock, or a refusal listing the choices. Null without MSI.
     *
     * @return array{0: string, 1: string}|null code, name
     */
    private function shipSource(Order $order, ?string $given): ?array
    {
        if ($this->msi->isPartial()) {
            throw new LocalizedException(__($this->msi->partialReason()));
        }
        if (!$this->msi->isEnabled()) {
            if ($given !== null) {
                throw new LocalizedException(__('This store has no Multi-Source Inventory; leave source_code out.'));
            }
            return null;
        }
        $sources = $this->msi->sourcesForWebsite((int)$order->getStore()->getWebsiteId());
        $list = implode(', ', array_map(fn($c, $n) => sprintf('%s (%s)', $c, $n), array_keys($sources), $sources));
        if ($given !== null) {
            return isset($sources[$given]) ? [$given, $sources[$given]]
                : throw new LocalizedException(__('Source "%1" does not ship for this order\'s website. Sources: %2', $given, $list ?: 'none'));
        }
        if (count($sources) === 1) {
            return [array_key_first($sources), reset($sources)];
        }
        throw new LocalizedException($sources
            ? __('Which source ships it? This order\'s stock has %1 sources; pass source_code: %2', count($sources), $list)
            : __('No enabled source is assigned to the stock of this order\'s website.'));
    }

    private function assertPossible(string $action, Order $order): void
    {
        $no = fn(string $why) => throw new LocalizedException(__('Order #%1 (status %2): %3', $order->getIncrementId(), $order->getStatus(), $why));
        match ($action) {
            'hold' => $order->canHold() ?: $no('it cannot be put on hold (Magento canHold() is false; it may be on hold already, in payment review, canceled, complete or closed).'),
            'unhold' => $order->canUnhold() ?: $no('it is not on hold.'),
            'cancel' => $order->canCancel() ?: $no('it cannot be canceled (Magento canCancel() is false; it may be fully invoiced, on hold, in payment review, complete or closed).'),
            'comment' => $order->canComment() ?: $no('comments are not allowed on this order.'),
            'invoice' => $order->canInvoice() ?: $no('there is nothing to invoice (Magento canInvoice() is false; it may be invoiced already, on hold, in payment review or canceled).'),
            'ship' => $order->canShip() ?: $no('there is nothing to ship (Magento canShip() is false; it may be shipped already, virtual, on hold or canceled).'),
            'creditmemo' => $order->canCreditmemo() ?: $no('there is nothing to refund (Magento canCreditmemo() is false; it may not be invoiced yet, be refunded already or be on hold).'),
            'email' => $order->getCustomerEmail() ?: $no('it has no customer email.'),
            default => true,
        };
    }

    /**
     * @return array{0: array<int, float>, 1: string} order item id => qty, and a readable list
     */
    private function resolveItems(Order $order, array $requested, string $mode): array
    {
        $available = [];
        foreach ($order->getAllVisibleItems() as $item) {
            $qty = (float)match ($mode) {
                'ship' => $item->getQtyToShip(),
                'invoice' => $item->getQtyToInvoice(),
                default => $item->getQtyToRefund(),
            };
            if ($mode === 'ship' && $item->getIsVirtual()) {
                $qty = 0.0;
            }
            $available[(int)$item->getItemId()] = ['sku' => (string)$item->getSku(), 'qty' => $qty];
        }
        if (!$requested) {
            $all = array_filter($available, fn($a) => $a['qty'] > 0);
            return [[], implode(', ', array_map(fn($a) => $a['sku'] . ' × ' . $this->qty($a['qty']), $all)) . ' (everything remaining)'];
        }
        $qtys = [];
        $described = [];
        foreach ($requested as $row) {
            $row = (array)$row;
            $itemId = isset($row['item_id']) ? (int)$row['item_id'] : null;
            if ($itemId === null) {
                $matches = array_keys(array_filter($available, fn($a) => strcasecmp($a['sku'], (string)($row['sku'] ?? '')) === 0));
                if (count($matches) !== 1) {
                    throw new LocalizedException(__(
                        $matches ? 'SKU %1 is on the order more than once; give item_id instead.' : 'SKU %1 is not on order #%2.',
                        $row['sku'] ?? '',
                        $order->getIncrementId()
                    ));
                }
                $itemId = $matches[0];
            }
            $qty = (float)($row['qty'] ?? 0);
            if (!isset($available[$itemId])) {
                throw new LocalizedException(__('Item %1 is not on order #%2.', $itemId, $order->getIncrementId()));
            }
            if ($qty <= 0 || $qty > $available[$itemId]['qty'] + 0.0001) {
                throw new LocalizedException(__('%1: qty must be more than 0 and at most %2 (what is left to %3).', $available[$itemId]['sku'], $this->qty($available[$itemId]['qty']), $mode));
            }
            $qtys[$itemId] = ($qtys[$itemId] ?? 0) + $qty;
            $described[] = $available[$itemId]['sku'] . ' × ' . $this->qty($qty);
        }
        return [$qtys, implode(', ', $described)];
    }

    private function cleanTracks(array $tracks): array
    {
        $clean = [];
        foreach ($tracks as $t) {
            $t = (array)$t;
            $number = trim((string)($t['number'] ?? ''));
            if ($number === '') {
                continue;
            }
            $carrier = strtolower(trim((string)($t['carrier_code'] ?? 'custom'))) ?: 'custom';
            if (!preg_match('/^[a-z0-9_]{1,32}$/', $carrier)) {
                throw new LocalizedException(__('Invalid carrier code %1.', $carrier));
            }
            $clean[] = ['carrier_code' => $carrier, 'title' => mb_substr(trim((string)($t['title'] ?? '')) ?: $carrier, 0, 255), 'number' => mb_substr($number, 0, 255)];
        }
        return $clean;
    }

    private function shipmentFor(Order $order, ?string $shipmentNumber): \Magento\Sales\Model\Order\Shipment
    {
        $shipments = [];
        foreach ($order->getShipmentsCollection() as $shipment) {
            $shipments[(string)$shipment->getIncrementId()] = $shipment;
        }
        if (!$shipments) {
            throw new LocalizedException(__('Order #%1 has no shipment yet. Create one first.', $order->getIncrementId()));
        }
        if ($shipmentNumber === null) {
            if (count($shipments) > 1) {
                throw new LocalizedException(__('Order #%1 has %2 shipments (%3); say which one.', $order->getIncrementId(), count($shipments), implode(', ', array_keys($shipments))));
            }
            return reset($shipments);
        }
        return $shipments[$shipmentNumber] ?? throw new LocalizedException(__('Shipment #%1 is not part of order #%2.', $shipmentNumber, $order->getIncrementId()));
    }

    private function creditmemoItems(array $qtys): array
    {
        $items = [];
        foreach ($qtys as $itemId => $qty) {
            $items[] = self::item($this->creditmemoItemFactory->create(), (int)$itemId, (float)$qty);
        }
        return $items;
    }

    /**
     * RefundOrder returns stock only for the order items listed in return_to_stock_items; the store's auto-return
     * setting is applied by the admin form alone. Children are listed too, since MSI returns the child, not the parent.
     */
    private function creditmemoArguments(array $params, ?Order $order = null): ?\Magento\Sales\Api\Data\CreditmemoCreationArgumentsInterface
    {
        $returnIds = $order !== null && !empty($params['return_to_stock']) ? $this->returnToStockIds($order, (array)($params['items'] ?? [])) : [];
        if (!isset($params['shipping_amount']) && !isset($params['adjustment_positive']) && !isset($params['adjustment_negative']) && !$returnIds) {
            return null;
        }
        $arguments = $this->creditmemoArgumentsFactory->create();
        if (isset($params['shipping_amount'])) {
            $arguments->setShippingAmount((float)$params['shipping_amount']);
        }
        if (isset($params['adjustment_positive'])) {
            $arguments->setAdjustmentPositive((float)$params['adjustment_positive']);
        }
        if (isset($params['adjustment_negative'])) {
            $arguments->setAdjustmentNegative((float)$params['adjustment_negative']);
        }
        if ($returnIds) {
            $extension = $arguments->getExtensionAttributes() ?? $this->creditmemoArgumentsExtensionFactory->create();
            $extension->setReturnToStockItems($returnIds);
            $arguments->setExtensionAttributes($extension);
        }
        return $arguments;
    }

    private function canReturnToStock(): bool
    {
        return $this->moduleManager->isEnabled('Magento_SalesInventory');
    }

    /**
     * @param array<int, float> $qtys refunded visible item id => qty; empty means everything left to refund
     * @return int[]
     */
    private function returnToStockIds(Order $order, array $qtys): array
    {
        $ids = [];
        foreach ($order->getAllVisibleItems() as $item) {
            if ($qtys ? isset($qtys[(int)$item->getItemId()]) : (float)$item->getQtyToRefund() > 0) {
                $ids[(int)$item->getItemId()] = true;
                foreach ($item->getChildrenItems() as $child) {
                    if ($child->isDummy() || (float)$child->getQtyToRefund() > 0) {
                        $ids[(int)$child->getItemId()] = true;
                    }
                }
            }
        }
        return array_keys($ids);
    }

    private function assertEmailEnabled(Order $order, string $path, string $what): void
    {
        if (!$this->scopeConfig->isSetFlag($path, ScopeInterface::SCOPE_STORE, $order->getStoreId())) {
            throw new LocalizedException(__('%1 are switched off for this store (%2), so nothing would be sent.', $what, $path));
        }
    }

    /**
     * Order numbers are unique per store only, so a second store may reuse one.
     */
    /**
     * @param int[]|null $allowedStoreIds role scopes: only orders of these store views exist for the caller
     */
    public function orderByIncrement(string $incrementId, ?int $storeId = null, ?array $allowedStoreIds = null): Order
    {
        $this->searchCriteriaBuilder->addFilter('increment_id', $incrementId);
        if ($storeId !== null) {
            $this->searchCriteriaBuilder->addFilter('store_id', $storeId);
        }
        if ($allowedStoreIds !== null) {
            $this->searchCriteriaBuilder->addFilter('store_id', $allowedStoreIds ?: [-1], 'in');
        }
        $orders = $this->orderRepository->getList($this->searchCriteriaBuilder->setPageSize(10)->create())->getItems();
        if (count($orders) > 1) {
            $stores = array_map(fn($o) => (int)$o->getStoreId(), $orders);
            throw new LocalizedException(__('Order number %1 exists in several stores (store_id %2); give store_id.', $incrementId, implode(', ', $stores)));
        }
        return reset($orders) ?: throw new LocalizedException(__('No order with number "%1"%2.', $incrementId, $storeId !== null ? ' in store ' . $storeId : ''));
    }

    /**
     * A status the order may take in its current state (the admin's "Status" dropdown), by code or label; null when none
     * is given or it is the current one.
     */
    private function status(Order $order, string $given): ?string
    {
        $given = trim($given);
        if ($given === '') {
            return null;
        }
        $allowed = (array)$order->getConfig()->getStateStatuses($order->getState());
        $code = isset($allowed[$given]) ? $given : array_search(mb_strtolower($given), array_map(fn($l) => mb_strtolower((string)$l), $allowed), true);
        if ($code === false) {
            throw new LocalizedException(__('Status "%1" does not belong to this order\'s state "%2". Possible: %3.', $given, $order->getState(),
                implode(', ', array_map(fn($c, $l) => "$l ($c)", array_keys($allowed), $allowed))));
        }
        if ((string)$code === (string)$order->getStatus()) {
            throw new LocalizedException(__('The order already has status "%1".', $code));
        }
        return (string)$code;
    }

    private function orderById(int $id): Order
    {
        return $this->orderRepository->get($id);
    }

    private function money(mixed $amount): string
    {
        return number_format((float)$amount, 2, '.', '');
    }

    private function qty(mixed $qty): string
    {
        return rtrim(rtrim(number_format((float)$qty, 4, '.', ''), '0'), '.');
    }

    /** Magento's invoice ItemCreation setters return nothing, so they cannot be chained. */
    private static function item(object $item, int $orderItemId, float $qty): object
    {
        $item->setOrderItemId($orderItemId);
        $item->setQty($qty);
        return $item;
    }
}
