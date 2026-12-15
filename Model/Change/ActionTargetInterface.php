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
 * A change that is an action (an API call), not a set of field values: no before/after snapshot,
 * so no conflict check and no automatic revert. The approver needs the ACL of the action itself.
 */
interface ActionTargetInterface extends TargetInterface
{
    /**
     * @return string[] ACL resources the approving admin must have for this payload
     */
    public function requiredPermissionsFor(array $payload): array;

    /**
     * Runs the action; returns its output (stored with the change).
     */
    public function execute(array $payload): mixed;
}
