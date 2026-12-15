<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change;

use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Acl\RoleScope;

/**
 * A target that knows which websites/store views a change touches. ChangeService asks it with the proposer's
 * role scope, again with the approver's (who may be another admin) and with the reverting admin's.
 * Called only for restricted roles; targets without it are refused for them.
 */
interface RoleScopedTargetInterface extends TargetInterface
{
    /**
     * @param array<string, mixed> $values field changes, or the action payload for action targets
     * @throws LocalizedException when the role may not make this change
     */
    public function assertInScope(RoleScope $scope, string $ref, ?int $storeId, array $values): void;
}
