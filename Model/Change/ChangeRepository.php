<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change;

use Magento\Framework\App\ResourceConnection;

class ChangeRepository
{
    private const TABLE = 'scandiweb_mcp_change';

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function insert(array $row): string
    {
        $row['uuid'] = bin2hex(random_bytes(16));
        $row['before_values'] = json_encode($row['before_values'], JSON_UNESCAPED_UNICODE);
        $row['after_values'] = json_encode($row['after_values'], JSON_UNESCAPED_UNICODE);
        $this->resource->getConnection()->insert($this->table(), $row);
        return $row['uuid'];
    }

    public function get(string $uuid): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $uuid)) {
            return null;
        }
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow($connection->select()->from($this->table())->where('uuid = ?', $uuid));
        return $row ? $this->hydrate($row) : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getList(?string $status = null, ?int $adminUserId = null, int $limit = 50, int $offset = 0): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->table())->order('entity_id DESC')->limit($limit, $offset);
        if ($status !== null) {
            $select->where('status = ?', $status);
        }
        if ($adminUserId !== null) {
            $select->where('admin_user_id = ?', $adminUserId);
        }
        return array_map(fn($r) => $this->hydrate($r), $connection->fetchAll($select));
    }

    /** @return array[] pending changes of one target (the same store view), newest first */
    public function pendingFor(string $type, string $ref, ?int $storeId): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->table())
            ->where('status = ?', 'pending')->where('target_type = ?', $type)->where('target_ref = ?', $ref)
            ->order('entity_id DESC')->limit(20);
        $storeId === null ? $select->where('store_id IS NULL') : $select->where('store_id = ?', $storeId);
        return array_map(fn($r) => $this->hydrate($r), $connection->fetchAll($select));
    }

    public function count(?string $status = null, ?int $adminUserId = null): int
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->table(), ['COUNT(*)']);
        if ($status !== null) {
            $select->where('status = ?', $status);
        }
        if ($adminUserId !== null) {
            $select->where('admin_user_id = ?', $adminUserId);
        }
        return (int)$connection->fetchOne($select);
    }

    /**
     * Atomic status transition: true only for the one caller that moves it from $from to $to.
     */
    public function transition(string $uuid, string $from, string $to, array $extra = []): bool
    {
        return $this->resource->getConnection()->update(
            $this->table(),
            ['status' => $to] + $extra,
            ['uuid = ?' => $uuid, 'status = ?' => $from]
        ) === 1;
    }

    public function update(string $uuid, array $data): void
    {
        $this->resource->getConnection()->update($this->table(), $data, ['uuid = ?' => $uuid]);
    }

    private function hydrate(array $row): array
    {
        $row['before_values'] = (array)json_decode((string)$row['before_values'], true);
        $row['after_values'] = (array)json_decode((string)$row['after_values'], true);
        $row['store_id'] = $row['store_id'] === null ? null : (int)$row['store_id'];
        $row['admin_user_id'] = (int)$row['admin_user_id'];
        $row['expires_at'] = (int)$row['expires_at'];
        return $row;
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
