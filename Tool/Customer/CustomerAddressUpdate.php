<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Customer;

use Scandiweb\Mcp\Model\Change\Target\CustomerAddressTarget;

class CustomerAddressUpdate extends CustomerUpdate
{
    public function toolName(): string
    {
        return 'customer_address_update';
    }

    public function toolTitle(): string
    {
        return 'Propose a customer address change';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a change to one existing customer address (address_id from customer_get): names, company, street (lines joined by '
            . 'new lines), city, region / region_id, postcode, country_id, telephone. Default billing/shipping: add a new address with '
            . 'customer_address_add. Nothing changes until a human approves; Revert puts the old values back.';
    }

    protected function targetType(): string
    {
        return CustomerAddressTarget::TYPE;
    }

    protected function refSchema(): array
    {
        return ['address_id' => ['type' => 'integer', 'minimum' => 1]];
    }

    protected function ref(array $arguments): string
    {
        return (string)$arguments['address_id'];
    }
}
