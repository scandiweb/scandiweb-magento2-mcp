<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Customer;

use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\Target\CustomerCreateTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Model\Tool\PiiMasker;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

/**
 * Create a customer, or add an address to one (the target kind is set in di.xml).
 */
class CustomerCreate extends AbstractActionProposeTool
{
    public function __construct(
        ChangeService $changes,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly CustomerCreateTarget $target,
        private readonly PiiMasker $pii,
        private readonly string $name = 'customer_create'
    ) {
        parent::__construct($changes, $userContext, $config);
    }

    protected function target(): PreparingTargetInterface
    {
        return $this->target;
    }

    public function toolName(): string
    {
        return $this->name;
    }

    public function toolTitle(): string
    {
        return $this->name === 'customer_create' ? 'Propose a new customer account' : 'Propose adding a customer address';
    }

    public function aiGuidance(): string
    {
        return $this->name === 'customer_create'
            ? 'Proposes a new customer account like "Add New Customer" in the admin: first and last name, email, website (needed when the store has several), '
                . 'group (id or name), date of birth and optionally an address that becomes the default billing and shipping address. No password and '
                . 'no welcome email are sent. Nothing is created until a human approves; Revert deletes the account while it is unchanged and has no orders.'
            : 'Proposes adding an address to a customer (customer_id), optionally as the default billing and/or shipping address. '
                . 'Nothing is added until a human approves; Revert deletes the address again while it is unchanged.';
    }

    public function invoke(array $arguments): ToolOutcome
    {
        if (!$this->pii->canSeePii()) {
            return ToolOutcome::fail('Customer accounts need the role permission "See unmasked customer data through AI".');
        }
        return parent::invoke($arguments);
    }

    public function argumentsSchema(): array
    {
        $address = ['type' => 'object', 'properties' => [
            'firstname' => ['type' => 'string', 'maxLength' => 255], 'lastname' => ['type' => 'string', 'maxLength' => 255],
            'company' => ['type' => 'string', 'maxLength' => 255],
            'street' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 4, 'items' => ['type' => 'string', 'maxLength' => 255]],
            'city' => ['type' => 'string', 'maxLength' => 255], 'region' => ['type' => 'string', 'maxLength' => 255],
            'region_id' => ['type' => 'integer', 'minimum' => 1], 'postcode' => ['type' => 'string', 'maxLength' => 32],
            'country_id' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 2], 'telephone' => ['type' => 'string', 'maxLength' => 64],
        ], 'required' => ['street', 'city', 'country_id', 'telephone'], 'additionalProperties' => false];
        $properties = $this->name === 'customer_create'
            ? [
                'firstname' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'lastname' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'email' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 255],
                'website' => ['description' => 'Website code or id.'],
                'group' => ['description' => 'Customer group id or name; default: the store default group.'],
                'dob' => ['type' => 'string', 'format' => 'date', 'maxLength' => 10],
                'address' => $address,
            ]
            : [
                'customer_id' => ['type' => 'integer', 'minimum' => 1],
                'address' => $address,
                'default_billing' => ['type' => 'boolean'],
                'default_shipping' => ['type' => 'boolean'],
            ];
        return [
            'type' => 'object',
            'properties' => $properties + ['reason' => self::reasonProperty()],
            'required' => $this->name === 'customer_create' ? ['firstname', 'lastname', 'email'] : ['customer_id', 'address'],
            'additionalProperties' => false,
        ];
    }
}
