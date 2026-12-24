<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Observer;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * A password change, deactivation or lock of an admin ends that admin's AI connections, as it ends Magento's own admin tokens.
 */
class RevokeTokensOnAdminChange implements ObserverInterface
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function execute(Observer $observer): void
    {
        $user = $observer->getEvent()->getData('object') ?? $observer->getEvent()->getData('data_object');
        if (!$user || !$user->getId() || $user->isObjectNew()) {
            return;
        }
        // After a role edit Magento saves the admin with the password unset (Session::refreshAcl); that is not a password change.
        if (($user->getData('password') && $user->dataHasChangedFor('password')) || ($user->dataHasChangedFor('is_active') && !$user->getIsActive())
            || ($user->dataHasChangedFor('lock_expires') && $user->getLockExpires())) {
            self::revokeAll($this->resource, (int)$user->getId());
        }
    }

    public static function revokeAll(ResourceConnection $resource, int $adminUserId): void
    {
        $resource->getConnection()->update($resource->getTableName('scandiweb_mcp_token'), ['revoked' => 1], ['admin_user_id = ?' => $adminUserId]);
    }
}
