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
 * A row target that can write many rows in fewer calls than one apply() per row.
 */
interface MultiApplyTargetInterface extends TargetInterface
{
    /**
     * @param array<string, array<string, mixed>> $valuesByRef ref => field => value
     */
    public function applyMany(array $valuesByRef, ?int $storeId): void;
}
