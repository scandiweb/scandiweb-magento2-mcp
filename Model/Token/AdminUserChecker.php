<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Token;

use Magento\Framework\App\ResourceConnection;

class AdminUserChecker
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function isActive(int $userId): bool
    {
        $connection = $this->resource->getConnection();
        // A locked admin (too many failed logins, or locked by another admin) may not use the connector either.
        return (int)$connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('admin_user'), ['is_active'])
                ->where('user_id = ?', $userId)
                ->where('lock_expires IS NULL OR lock_expires < UTC_TIMESTAMP()')
        ) === 1;
    }
}
