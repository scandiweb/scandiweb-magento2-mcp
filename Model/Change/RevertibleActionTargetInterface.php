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
 * An action that has a clean opposite (e.g. hold / unhold, create / delete), so Revert can run that opposite.
 */
interface RevertibleActionTargetInterface extends ActionTargetInterface
{
    public function isRevertible(array $payload): bool;

    /**
     * @return string[] ACL resources the reverting admin must have
     */
    public function getRevertAclResourcesFor(array $payload): array;

    /**
     * @param mixed $result what execute() returned (e.g. the id of what it created)
     * @return mixed an array with "note" is stored with the revert
     * @throws \Magento\Framework\Exception\LocalizedException when the opposite can no longer run cleanly
     */
    public function revertAction(array $payload, mixed $result = null): mixed;
}
