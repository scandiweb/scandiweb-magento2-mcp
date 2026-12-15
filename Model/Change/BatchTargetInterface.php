<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change;

/**
 * Many rows of one row target (e.g. 500 products) in one proposal: one approval applies them all,
 * one Revert puts every row back. Each row is checked for conflicts on its own.
 */
interface BatchTargetInterface extends ScopedAclTargetInterface
{
    public const MAX_ROWS = 500;

    public function getRowTarget(): TargetInterface;

    /** Human name of one row's reference, e.g. "SKU". */
    public function getRefLabel(): string;

    /** Short noun for the rows, e.g. "products". */
    public function getRowNoun(): string;

    /**
     * @param array<string, array<string, mixed>> $valuesByRef ref => field => value
     */
    public function applyRows(array $valuesByRef, ?int $storeId): void;
}
