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
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\Target\OrderAddressTarget;
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Model\Tool\PiiMasker;
use Scandiweb\Mcp\Tool\Change\AbstractProposeTool;

class OrderAddressUpdate extends AbstractProposeTool
{
    public function __construct(
        ChangeService $changes,
        TargetPool $targets,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly PiiMasker $pii,
        private readonly OrderAddressTarget $target
    ) {
        parent::__construct($changes, $targets, $userContext, $config);
    }

    public function toolName(): string
    {
        return 'sales_order_address_update';
    }

    public function toolTitle(): string
    {
        return 'Propose an order address change';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a change to the billing or shipping address of one order (increment_id, address_type), like Edit address on the admin '
            . 'order page: names, company, street (lines joined by new lines), city, region / region_id, postcode, country_id, telephone, email. '
            . 'Invoices, shipments and credit memos already made keep their address; the customer is not emailed. Nothing changes until a human '
            . 'approves; Revert puts the old values back. Needs the role permission to see personal data.';
    }

    protected function targetType(): string
    {
        return OrderAddressTarget::TYPE;
    }

    protected function refSchema(): array
    {
        return [
            'increment_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 50, 'description' => 'Order number, e.g. 000000123'],
            'address_type' => ['type' => 'string', 'enum' => ['billing', 'shipping']],
        ];
    }

    protected function ref(array $arguments): string
    {
        return (string)$this->target->idFor((string)$arguments['increment_id'], (string)$arguments['address_type']);
    }

    public function invoke(array $arguments): ToolOutcome
    {
        if (!$this->pii->canSeePii()) {
            return ToolOutcome::fail('Order addresses need the role permission "See unmasked customer data through AI".');
        }
        try {
            return parent::invoke($arguments);
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            return ToolOutcome::fail($e->getMessage());
        }
    }
}
