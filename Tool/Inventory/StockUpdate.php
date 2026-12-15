<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Inventory;

use Magento\Framework\AuthorizationInterface;
use Scandiweb\Mcp\Api\OptionalToolInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\Target\StockTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Inventory\Msi;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;

/**
 * Proposes a stock change for one product (classic stock item / default source, and MSI source items).
 */
class StockUpdate implements RoleScopedToolInterface, OptionalToolInterface
{
    public function __construct(
        protected readonly ChangeService $changes,
        protected readonly StockTarget $target,
        protected readonly Msi $msi,
        protected readonly AuthorizationInterface $authorization,
        protected readonly McpTokenUserContext $userContext,
        protected readonly Config $config
    ) {
    }

    public function toolName(): string
    {
        return 'inventory_stock_update';
    }

    public function toolTitle(): string
    {
        return 'Propose a stock change';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a stock change for one product: qty and is_in_stock of the default source (the classic stock item), manage_stock, '
            . 'and with Multi-Source Inventory the qty / in_stock of other sources already assigned to the product (sources[]). '
            . 'Read inventory_stock_get first. Nothing changes until a human approves; Revert puts the old values back unless the stock moved in the meantime '
            . '(e.g. a shipment deducted it), in which case Revert is refused and names the field.';
    }

    public static function stockProperties(): array
    {
        return [
            'qty' => ['type' => 'number', 'description' => 'Quantity in the default source (classic stock).'],
            'is_in_stock' => ['type' => 'boolean', 'description' => 'Stock status in the default source.'],
            'manage_stock' => ['type' => 'string', 'enum' => ['yes', 'no', 'config'], 'description' => '"config" = use the store setting.'],
            'sources' => ['type' => 'array', 'maxItems' => 50, 'description' => 'MSI sources already assigned to the product.', 'items' => [
                'type' => 'object',
                'properties' => [
                    'source_code' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                    'qty' => ['type' => 'number'],
                    'in_stock' => ['type' => 'boolean'],
                ],
                'required' => ['source_code'],
                'additionalProperties' => false,
            ]],
        ];
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64]]
                + self::stockProperties()
                + ['reason' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why, in one sentence. Shown to the approving admin.']],
            'required' => ['sku'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return $this->target->requiredPermission();
    }

    public function isOffered(): bool
    {
        return !$this->msi->isPartial();
    }

    public function notOfferedReason(): string
    {
        return $this->msi->partialReason();
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        if ($denied = $this->deniedMsi()) {
            return $denied;
        }
        $change = $this->changes->propose(
            (array)$this->userContext->getIdentity(),
            $this->toolName(),
            StockTarget::TYPE,
            (string)$arguments['sku'],
            null,
            $this->target->changesFromInput((string)$arguments['sku'], $arguments),
            $arguments['reason'] ?? null
        );
        return ToolOutcome::ok(['applied' => false, 'next_step' => $this->nextStep()] + $change);
    }

    protected function deniedMsi(): ?ToolOutcome
    {
        if ($this->msi->isEnabled() && !$this->authorization->isAllowed(StockTarget::MSI_ACL)) {
            return ToolOutcome::fail(sprintf('Your admin role does not have access to %s (Stores > Inventory > Source Item Assigning), which stock changes need on this store.', StockTarget::MSI_ACL));
        }
        return null;
    }

    protected function nextStep(): string
    {
        return $this->config->isChatApprovalEnabled()
            ? 'Show the user the diff. If the user explicitly confirms, call change_apply with this change_id; or the user can open review_url and approve in Magento admin.'
            : 'Show the user the diff and the review_url. An admin must open it and click Approve in Magento admin; you cannot apply it yourself.';
    }
}
