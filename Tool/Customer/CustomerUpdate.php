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
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Model\Change\Target\CustomerTarget;
use Scandiweb\Mcp\Model\Tool\PiiMasker;
use Scandiweb\Mcp\Tool\Change\AbstractProposeTool;

class CustomerUpdate extends AbstractProposeTool
{
    public function __construct(
        ChangeService $changes,
        TargetPool $targets,
        McpTokenUserContext $userContext,
        Config $config,
        protected readonly PiiMasker $pii
    ) {
        parent::__construct($changes, $targets, $userContext, $config);
    }

    public function toolName(): string
    {
        return 'customer_update';
    }

    public function toolTitle(): string
    {
        return 'Propose a customer account change';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a change to one customer account (customer_id from customer_search): first and last name, email, customer group '
            . '(group_id by id or name), date of birth, newsletter subscription (true/false). Addresses: customer_address_update / customer_address_add / customer_address_delete; deleting the account: customer_delete. Nothing changes until a '
            . 'human approves; Revert puts the old values back. Needs the role permission to see personal data.';
    }

    protected function targetType(): string
    {
        return CustomerTarget::TYPE;
    }

    protected function refSchema(): array
    {
        return ['customer_id' => ['type' => 'integer', 'minimum' => 1]];
    }

    protected function ref(array $arguments): string
    {
        return (string)$arguments['customer_id'];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        if (!$this->pii->canSeePii()) {
            return ToolOutcome::fail('Changing customer accounts needs the role permission "See unmasked customer data through AI".');
        }
        return parent::invoke($arguments);
    }
}
