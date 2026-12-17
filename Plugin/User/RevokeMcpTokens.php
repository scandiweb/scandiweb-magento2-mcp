<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Plugin\User;

use Magento\Framework\App\ResourceConnection;
use Magento\Integration\Api\AdminTokenServiceInterface;
use Scandiweb\Mcp\Observer\RevokeTokensOnAdminChange;

/**
 * "Invalidate access tokens" on an admin user (and anything else that revokes an admin's tokens) also ends their AI connections.
 */
class RevokeMcpTokens
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function afterRevokeAdminAccessToken(AdminTokenServiceInterface $subject, $result, $adminId)
    {
        RevokeTokensOnAdminChange::revokeAll($this->resource, (int)$adminId);
        return $result;
    }
}
