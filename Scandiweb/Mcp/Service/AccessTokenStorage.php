<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Service;

use Magento\Framework\App\ResourceConnection;
use Scandiweb\Mcp\Model\Config;

/**
 * Access tokens issued by this server's OAuth flow.
 *
 * A token is opaque random bytes and exists only for /mcp: it is not a Magento
 * admin token, Magento's Web API does not know it, and so a leaked one cannot be
 * used against /rest or /graphql. Only a SHA-256 hash is stored, together with the
 * admin user, the client, the expiry and a revoked flag.
 */
class AccessTokenStorage
{
    public const T_TOKEN = 'scandiweb_mcp_oauth_token';

    /** Marks a token as ours, so it is never tried as a native admin token (and vice versa). */
    public const PREFIX = 'mcpat_';

    private const TOUCH_INTERVAL = 60;
    private const MAX_SCOPE_LENGTH = 1000;

    public function __construct(
        private ResourceConnection $resource,
        private Config $config
    ) {
    }

    /**
     * @return array{token:string,expires_in:int}
     */
    public function issue(int $adminId, string $clientId, ?string $scope = null): array
    {
        $token    = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $lifetime = $this->config->getAccessTokenLifetime();

        $this->resource->getConnection()->insert($this->resource->getTableName(self::T_TOKEN), [
            'token_hash' => $this->hash($token),
            'client_id'  => $clientId,
            'admin_id'   => $adminId,
            'scope'      => $scope !== null && $scope !== '' ? substr($scope, 0, self::MAX_SCOPE_LENGTH) : null,
            'expires_at' => time() + $lifetime,
            'revoked'    => 0,
        ]);

        return ['token' => $token, 'expires_in' => $lifetime];
    }

    public function isOwnToken(string $token): bool
    {
        return str_starts_with($token, self::PREFIX);
    }

    /**
     * The token's row when it exists, is not revoked and has not expired.
     *
     * @return array<string,mixed>|null
     */
    public function findActive(string $token): ?array
    {
        if (!$this->isOwnToken($token)) {
            return null;
        }
        $conn = $this->resource->getConnection();
        // Joined to the client: a token whose client was deleted is dead, even one
        // issued in the instant between the delete and its revocation sweep.
        $row  = $conn->fetchRow(
            $conn->select()
                ->from(['t' => $this->resource->getTableName(self::T_TOKEN)])
                ->join(['c' => $this->resource->getTableName(OAuthStorage::T_CLIENT)], 'c.client_id = t.client_id', [])
                ->where('t.token_hash = ?', $this->hash($token))
        );
        if (!$row || (int)$row['revoked'] !== 0 || (int)$row['expires_at'] < time()) {
            return null;
        }

        return $row;
    }

    /**
     * Record use of a token (at most once a minute per token, to keep /mcp cheap).
     *
     * @param array<string,mixed> $row a row returned by findActive()
     */
    public function touch(array $row): void
    {
        $now = time();
        if ((int)($row['last_used_at'] ?? 0) > $now - self::TOUCH_INTERVAL) {
            return;
        }
        $this->resource->getConnection()->update(
            $this->resource->getTableName(self::T_TOKEN),
            ['last_used_at' => $now],
            ['entity_id = ?' => (int)$row['entity_id']]
        );
    }

    public function revoke(int $entityId): bool
    {
        return $this->resource->getConnection()->update(
            $this->resource->getTableName(self::T_TOKEN),
            ['revoked' => 1],
            ['entity_id = ?' => $entityId, 'revoked = ?' => 0]
        ) > 0;
    }

    public function revokeByClient(string $clientId): int
    {
        return (int)$this->resource->getConnection()->update(
            $this->resource->getTableName(self::T_TOKEN),
            ['revoked' => 1],
            ['client_id = ?' => $clientId, 'revoked = ?' => 0]
        );
    }

    /**
     * Delete tokens that expired more than $graceSeconds ago. They are kept for
     * that long so the admin grid still shows who held access recently.
     */
    public function deleteExpired(int $graceSeconds): int
    {
        return (int)$this->resource->getConnection()->delete(
            $this->resource->getTableName(self::T_TOKEN),
            ['expires_at < ?' => time() - $graceSeconds]
        );
    }

    private function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
