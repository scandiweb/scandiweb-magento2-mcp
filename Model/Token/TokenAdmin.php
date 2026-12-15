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
use Scandiweb\Mcp\Model\Clock;

/**
 * Token listing for the admin screen (hashes are never shown).
 */
class TokenAdmin
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Clock $clock
    ) {
    }

    /**
     * Live tokens: not revoked and still refreshable.
     */
    public function getActive(int $limit = 300): array
    {
        $connection = $this->resource->getConnection();
        return $connection->fetchAll(
            $connection->select()
                ->from(['t' => $this->resource->getTableName('scandiweb_mcp_token')], ['entity_id', 'client_id', 'admin_user_id', 'scope', 'created_at', 'expires_at', 'refresh_expires_at', 'last_used_at', 'family_id'])
                ->joinLeft(['u' => $this->resource->getTableName('admin_user')], 'u.user_id = t.admin_user_id', ['username'])
                ->where('t.revoked = ?', 0)
                ->where('t.refresh_expires_at > ?', $this->clock->now())
                ->where('t.refresh_used = ?', 0)
                ->order('t.entity_id DESC')
                ->limit($limit)
        );
    }

    /**
     * Revokes the whole login (all rotated tokens of that grant).
     */
    public function revokeFamily(int $entityId): bool
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('scandiweb_mcp_token');
        $family = $connection->fetchOne($connection->select()->from($table, ['family_id'])->where('entity_id = ?', $entityId));
        return $family !== false && $connection->update($table, ['revoked' => 1], ['family_id = ?' => $family]) > 0;
    }
}
