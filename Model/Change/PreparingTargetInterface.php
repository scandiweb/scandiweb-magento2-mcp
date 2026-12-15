<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change;

/**
 * An action target that validates the tool input itself and builds what the approver sees.
 */
interface PreparingTargetInterface extends ActionTargetInterface
{
    /**
     * @return array{ref: string, label: string, payload: array, warnings: string[]}
     *   payload has "what_happens" (string[]) and, when revertible, "undo" (short text)
     * @throws \Magento\Framework\Exception\LocalizedException on invalid input
     */
    public function prepare(array $in): array;
}
