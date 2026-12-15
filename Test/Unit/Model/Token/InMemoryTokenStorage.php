<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Token;

use Scandiweb\Mcp\Model\Token\TokenStorageInterface;

class InMemoryTokenStorage implements TokenStorageInterface
{
    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    public function insert(array $row): int
    {
        $id = count($this->rows) + 1;
        $this->rows[$id] = $row + ['entity_id' => $id, 'revoked' => 0, 'refresh_used' => 0];
        return $id;
    }

    public function findByTokenHash(string $hash): ?array
    {
        foreach ($this->rows as $row) {
            if ($row['token_hash'] === $hash) {
                return $row;
            }
        }
        return null;
    }

    public function findByRefreshHash(string $hash): ?array
    {
        foreach ($this->rows as $row) {
            if ($row['refresh_hash'] === $hash) {
                return $row;
            }
        }
        return null;
    }

    public function markRefreshUsed(int $entityId): bool
    {
        if ((int)$this->rows[$entityId]['refresh_used'] !== 0) {
            return false;
        }
        $this->rows[$entityId]['refresh_used'] = 1;
        return true;
    }

    public function revoke(int $entityId): void
    {
        $this->rows[$entityId]['revoked'] = 1;
    }

    public function revokeFamily(string $familyId): void
    {
        foreach ($this->rows as $id => $row) {
            if ($row['family_id'] === $familyId) {
                $this->rows[$id]['revoked'] = 1;
            }
        }
    }

    public function touch(int $entityId, int $time): void
    {
        $this->rows[$entityId]['last_used_at'] = $time;
    }
}
