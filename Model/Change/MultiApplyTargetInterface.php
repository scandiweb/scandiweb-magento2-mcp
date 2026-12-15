<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change;

/**
 * A row target that can write many rows in fewer calls than one apply() per row.
 */
interface MultiApplyTargetInterface extends TargetInterface
{
    /**
     * @param array<string, array<string, mixed>> $valuesByRef ref => field => value
     */
    public function applyMany(array $valuesByRef, ?int $storeId): void;
}
