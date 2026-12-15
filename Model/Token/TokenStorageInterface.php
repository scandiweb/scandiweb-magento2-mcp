<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Token;

interface TokenStorageInterface
{
    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): int;

    /**
     * @return array<string, mixed>|null
     */
    public function findByTokenHash(string $hash): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function findByRefreshHash(string $hash): ?array;

    /**
     * Must be atomic: true only for the single caller that flips refresh_used 0 -> 1.
     */
    public function markRefreshUsed(int $entityId): bool;

    public function revoke(int $entityId): void;

    public function revokeFamily(string $familyId): void;

    public function touch(int $entityId, int $time): void;
}
