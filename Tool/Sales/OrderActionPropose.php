<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Sales;

use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\Target\OrderActionTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;

/**
 * Proposes one order action (configured per tool in di.xml). Nothing runs until an admin approves it.
 */
class OrderActionPropose implements RoleScopedToolInterface
{
    private const TOOLS = [
        'hold' => ['sales_order_hold', 'Put an order on hold while something is checked. Revertible: revert releases the hold.'],
        'unhold' => ['sales_order_unhold', 'Release an order from hold. Revertible: revert puts it on hold again.'],
        'cancel' => ['sales_order_cancel', 'Cancel an order that is not fully invoiced. Cannot be undone.'],
        'comment' => ['sales_order_comment_add', 'Add a comment to the order history and/or change the order status (within the order\'s current state), optionally emailing the customer. Cannot be undone; to go back, propose the previous status.'],
        'email' => ['sales_order_email_resend', 'Send the order confirmation email to the customer again. Cannot be undone.'],
        'invoice' => ['sales_order_invoice_create', 'Invoice everything not invoiced yet, or only the listed items (items[]). The payment is recorded as received offline; no card or gateway is charged. Cannot be undone.'],
        'ship' => ['sales_order_shipment_create', 'Create a shipment for all remaining items or the listed ones, optionally with tracking numbers. Cannot be undone.'],
        'track' => ['sales_shipment_track_add', 'Add a tracking number to an existing shipment of an order. Cannot be undone.'],
        'creditmemo' => ['sales_order_creditmemo_create', 'Create an offline credit memo (refund) for all refundable items or the listed ones. Records the refund in Magento only; no money is returned through the payment gateway. Cannot be undone.'],
    ];

    public function __construct(
        private readonly OrderActionTarget $target,
        private readonly ChangeService $changes,
        private readonly McpTokenUserContext $userContext,
        private readonly Config $config,
        private readonly AdminScope $adminScope,
        private readonly string $action = 'hold'
    ) {
    }

    public function toolName(): string
    {
        return self::TOOLS[$this->action][0];
    }

    public function toolTitle(): string
    {
        return 'Propose: ' . strtolower(OrderActionTarget::LABELS[$this->action]);
    }

    public function aiGuidance(): string
    {
        return self::TOOLS[$this->action][1]
            . ' Checked with Magento\'s own rules first (refused with the reason if not possible). Nothing runs until an admin approves it. '
            . 'Use sales_order_investigate to see the order\'s state first.';
    }

    public function argumentsSchema(): array
    {
        $notify = ['notify_customer' => ['type' => 'boolean', 'description' => 'Email the customer about it. Default false.']];
        $items = ['items' => ['type' => 'array', 'maxItems' => 200, 'description' => 'Only these items; omit for everything remaining.',
            'items' => ['type' => 'object', 'properties' => [
                'sku' => ['type' => 'string', 'maxLength' => 255],
                'item_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Order item id, when a SKU is on the order twice.'],
                'qty' => ['type' => 'number', 'exclusiveMinimum' => 0],
            ], 'required' => ['qty'], 'additionalProperties' => false]]];
        $track = [
            'carrier_code' => ['type' => 'string', 'maxLength' => 32, 'description' => 'Magento carrier code (ups, fedex, dhl, usps) or "custom". Default custom.'],
            'title' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Carrier name shown to the customer.'],
            'number' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
        ];
        $properties = match ($this->action) {
            'comment' => ['comment' => ['type' => 'string', 'maxLength' => 5000],
                'status' => ['type' => 'string', 'maxLength' => 64, 'description' => 'New order status (code or label), one of the statuses of the order\'s current state, like the admin "Status" dropdown. Optional.'],
                'visible_on_front' => ['type' => 'boolean', 'description' => 'Show it to the customer in their account. Default false.']] + $notify,
            'email' => [],
            'invoice' => $items + $notify,
            'ship' => $items + ['source_code' => ['type' => 'string', 'maxLength' => 255,
                'description' => 'Multi-Source Inventory: the source (warehouse) that ships and is deducted. Needed when the order\'s stock has several sources; the error lists them.'],
                'tracks' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'object', 'properties' => $track,
                'required' => ['number'], 'additionalProperties' => false]]] + $notify,
            'track' => ['shipment' => ['type' => 'string', 'maxLength' => 50, 'description' => 'Shipment number; needed only when the order has several.']] + $track,
            'creditmemo' => $items + ['shipping_amount' => ['type' => 'number', 'minimum' => 0,
                'description' => 'Shipping to refund. Default: all remaining shipping for a full refund, 0 when items are listed.'],
                'adjustment_refund' => ['type' => 'number', 'minimum' => 0, 'description' => 'Extra amount refunded on top (admin "Adjustment Refund").'],
                'adjustment_fee' => ['type' => 'number', 'minimum' => 0, 'description' => 'Amount kept back from the refund (admin "Adjustment Fee").'],
                'return_to_stock' => ['type' => 'boolean',
                'description' => 'Put the refunded items back in stock. Default: the store setting "Automatically Return Credit Memo Item to Stock".']] + $notify,
            default => [],
        };
        return [
            'type' => 'object',
            'properties' => ['increment_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 50, 'description' => 'Order number.'],
                'store_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Needed only when two stores use the same order number.']]
                + $properties
                + ['reason' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why, in one sentence. Shown to the approving admin.']],
            'required' => array_merge(['increment_id'], match ($this->action) {
                'track' => ['number'],
                default => [],
            }),
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return OrderActionTarget::ACL[$this->action];
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $params = $arguments;
        unset($params['increment_id'], $params['reason']);
        $scope = $this->adminScope->current();
        $prepared = $this->target->prepare($this->action, (string)$arguments['increment_id'], $params, $scope->isRestricted() ? $scope->storeIds() : null);
        $change = $this->changes->proposeAction(
            (array)$this->userContext->getIdentity(),
            $this->toolName(),
            OrderActionTarget::TYPE,
            $prepared['ref'],
            $prepared['label'],
            $prepared['payload'],
            $arguments['reason'] ?? null
        );
        $how = $this->config->isChatApprovalEnabled()
            ? 'Show the user what_happens. If the user explicitly confirms, call change_apply with this change_id; or the user can approve via review_url in Magento admin.'
            : 'Show the user what_happens and the review_url. An admin must open it and click Approve in Magento admin; you cannot apply it yourself.';
        return ToolOutcome::ok([
            'applied' => false,
            'what_happens' => $prepared['payload']['what_happens'],
            'undo' => $this->target->isRevertible($prepared['payload'])
                ? 'Can be reverted from the review page (runs the opposite action).'
                : 'Cannot be undone once approved.',
            'next_step' => $how,
        ] + $change);
    }
}
