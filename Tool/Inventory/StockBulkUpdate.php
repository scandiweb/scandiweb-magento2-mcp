<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Inventory;

use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Model\Change\BatchTargetInterface;

/**
 * Proposes stock changes for up to 500 products; one approval, one Revert.
 */
class StockBulkUpdate extends StockUpdate
{
    public const TYPE = 'stock_bulk';

    public function toolName(): string
    {
        return 'inventory_stock_bulk_update';
    }

    public function toolTitle(): string
    {
        return 'Propose stock changes for many products';
    }

    public function aiGuidance(): string
    {
        return 'Proposes stock changes for up to ' . BatchTargetInterface::MAX_ROWS . ' products in one go, each item like inventory_stock_update '
            . '(qty, is_in_stock, manage_stock, sources[]). One approval applies all; one Revert restores all. If some products\' stock moved after approval, '
            . 'Revert is refused and lists them; the admin can then revert the others and leave those as they are.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'items' => ['type' => 'array', 'maxItems' => BatchTargetInterface::MAX_ROWS, 'items' => [
                    'type' => 'object',
                    'properties' => ['sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64]] + self::stockProperties(),
                    'required' => ['sku'],
                    'additionalProperties' => false,
                ]],
                'reason' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why, in one sentence. Shown to the approving admin.'],
            ],
            'required' => ['items'],
            'additionalProperties' => false,
        ];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        if ($denied = $this->deniedMsi()) {
            return $denied;
        }
        $rows = [];
        $errors = [];
        foreach ($arguments['items'] as $item) {
            try {
                $rows[] = ['ref' => (string)$item['sku'], 'changes' => $this->target->changesFromInput((string)$item['sku'], $item)];
            } catch (LocalizedException $e) {
                $errors[] = $e->getMessage();
            }
        }
        if ($errors) {
            return ToolOutcome::fail(sprintf('Nothing was proposed: %d of %d items are invalid. %s%s', count($errors), count($arguments['items']),
                implode(' ', array_slice($errors, 0, 20)), count($errors) > 20 ? sprintf(' … and %d more.', count($errors) - 20) : ''));
        }
        $change = $this->changes->proposeBatch(
            (array)$this->userContext->getIdentity(),
            $this->toolName(),
            self::TYPE,
            null,
            $rows,
            $arguments['reason'] ?? null
        );
        return ToolOutcome::ok(['applied' => false, 'undo' => 'One Revert on the review page restores every product.', 'next_step' => $this->nextStep()] + $change);
    }
}
