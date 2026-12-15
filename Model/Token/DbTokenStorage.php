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

class DbTokenStorage implements TokenStorageInterface
{
    private const TABLE = 'scandiweb_mcp_token';

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function insert(array $row): int
    {
        $connection = $this->resource->getConnection();
        $connection->insert($this->table(), $row);
        return (int)$connection->lastInsertId($this->table());
    }

    public function findByTokenHash(string $hash): ?array
    {
        return $this->findBy('token_hash', $hash);
    }

    public function findByRefreshHash(string $hash): ?array
    {
        return $this->findBy('refresh_hash', $hash);
    }

    public function markRefreshUsed(int $entityId): bool
    {
        return $this->resource->getConnection()->update(
            $this->table(),
            ['refresh_used' => 1],
            ['entity_id = ?' => $entityId, 'refresh_used = ?' => 0]
        ) === 1;
    }

    public function revoke(int $entityId): void
    {
        $this->resource->getConnection()->update($this->table(), ['revoked' => 1], ['entity_id = ?' => $entityId]);
    }

    public function revokeFamily(string $familyId): void
    {
        $this->resource->getConnection()->update($this->table(), ['revoked' => 1], ['family_id = ?' => $familyId]);
    }

    public function touch(int $entityId, int $time): void
    {
        $this->resource->getConnection()->update($this->table(), ['last_used_at' => $time], ['entity_id = ?' => $entityId]);
    }

    private function findBy(string $column, string $hash): ?array
    {
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow(
            $connection->select()->from($this->table())->where($column . ' = ?', $hash)->limit(1)
        );
        return $row ?: null;
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
