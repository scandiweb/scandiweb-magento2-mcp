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
 * A target that warns about a proposed value with context the diff alone lacks (e.g. the All Store Views value a
 * store view inherits). Warnings never block; they go to the chat result and the review page.
 */
interface AdvisingTargetInterface extends TargetInterface
{
    /**
     * @param array<string, mixed> $before changed fields as they are now (null in a store view = inherited)
     * @param array<string, mixed> $after changed fields as proposed
     * @return string[]
     */
    public function advise(string $ref, ?int $storeId, array $before, array $after): array;
}
