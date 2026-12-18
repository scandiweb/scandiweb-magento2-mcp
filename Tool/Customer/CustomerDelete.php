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
use Scandiweb\Mcp\Model\Change\Target\CustomerDeleteTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Model\Tool\PiiMasker;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

/**
 * Delete a customer account, or one customer address (the target kind is set in di.xml).
 */
class CustomerDelete extends AbstractActionProposeTool
{
    public function __construct(
        ChangeService $changes,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly CustomerDeleteTarget $target,
        private readonly PiiMasker $pii,
        private readonly string $name = 'customer_delete'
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
        return $this->name === 'customer_delete' ? 'Propose deleting a customer account (cannot be undone)' : 'Propose deleting a customer address';
    }

    public function aiGuidance(): string
    {
        return $this->name === 'customer_delete'
            ? 'Proposes deleting a customer account (customer_id), like Delete Customer in the admin. CANNOT BE UNDONE. Orders stay but lose the '
                . 'link to the account. Needs the role permission Magento_Customer::delete. Nothing happens until a human approves.'
            : 'Proposes deleting one customer address (address_id from customer_get). Nothing happens until a human approves; Revert adds it again '
                . 'with a new id and its default flags.';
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
        $key = $this->name === 'customer_delete' ? 'customer_id' : 'address_id';
        return [
            'type' => 'object',
            'properties' => [$key => ['type' => 'integer', 'minimum' => 1], 'reason' => self::reasonProperty()],
            'required' => [$key],
            'additionalProperties' => false,
        ];
    }
}
