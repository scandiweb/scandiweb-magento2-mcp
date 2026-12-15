<?php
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
        return (int)$connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('admin_user'), ['is_active'])
                ->where('user_id = ?', $userId)
        ) === 1;
    }
}
