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
 * Persistence for OAuth clients (dynamic registration) and single-use
 * authorization codes. Plain table access — no models needed for two small tables.
 *
 * Registration is unauthenticated, so everything it writes is bounded: the number
 * of clients nobody has authorized is capped (oldest evicted first) and a cron
 * job removes stale ones. Authorization codes are stored as SHA-256 hashes and
 * redeemed atomically, so a code works exactly once even under concurrency.
 */
class OAuthStorage
{
    public const T_CLIENT = 'scandiweb_mcp_oauth_client';
    public const T_CODE   = 'scandiweb_mcp_oauth_code';

    public const MAX_CLIENT_NAME_LENGTH = 100;

    /** A pending client this young is never evicted: its consent screen may be open. */
    private const PENDING_GRACE_SECONDS = 900;

    /** Pending clients may exceed the cap by this factor before registration is refused. */
    private const PENDING_HARD_CAP_FACTOR = 4;

    public function __construct(
        private ResourceConnection $resource,
        private Config $config
    ) {
    }

    // --- clients -----------------------------------------------------------

    /**
     * @param string[] $redirectUris already validated by {@see RedirectUriValidator}
     * @return array{client_id:string,client_name:?string}
     */
    public function createClient(?string $name, array $redirectUris): ?array
    {
        if (!$this->makeRoomForPendingClient()) {
            return null;
        }

        $clientId = 'mcp-' . bin2hex(random_bytes(10));
        $name     = $this->sanitiseClientName($name);
        $conn     = $this->resource->getConnection();
        $table    = $this->resource->getTableName(self::T_CLIENT);

        $conn->insert($table, [
            'client_id'     => $clientId,
            'client_secret' => null, // public client (PKCE)
            'client_name'   => $name,
            'redirect_uris' => json_encode(array_values($redirectUris)),
        ]);

        return ['client_id' => $clientId, 'client_name' => $name];
    }

    /**
     * @return array<string,mixed>|null
     */
    public function getClient(string $clientId): ?array
    {
        if ($clientId === '') {
            return null;
        }
        $conn = $this->resource->getConnection();
        $row  = $conn->fetchRow(
            $conn->select()->from($this->resource->getTableName(self::T_CLIENT))->where('client_id = ?', $clientId)
        );
        if (!$row) {
            return null;
        }
        $uris                 = json_decode((string)$row['redirect_uris'], true);
        $row['redirect_uris'] = is_array($uris) ? array_values(array_filter($uris, 'is_string')) : [];

        return $row;
    }

    /**
     * Record that an admin approved this client. Authorized clients are exempt
     * from the pending-client cap and from the stale-client cleanup.
     */
    public function markClientAuthorized(string $clientId): void
    {
        $this->resource->getConnection()->update(
            $this->resource->getTableName(self::T_CLIENT),
            ['authorized_at' => gmdate('Y-m-d H:i:s')],
            ['client_id = ?' => $clientId]
        );
    }

    /**
     * Delete a client and its outstanding authorization codes. The caller is
     * responsible for revoking the client's access tokens.
     */
    public function deleteClient(string $clientId): bool
    {
        $conn = $this->resource->getConnection();
        $conn->delete($this->resource->getTableName(self::T_CODE), ['client_id = ?' => $clientId]);

        return $conn->delete($this->resource->getTableName(self::T_CLIENT), ['client_id = ?' => $clientId]) > 0;
    }

    public function getClientIdByEntityId(int $entityId): ?string
    {
        $conn  = $this->resource->getConnection();
        $value = $conn->fetchOne(
            $conn->select()
                ->from($this->resource->getTableName(self::T_CLIENT), ['client_id'])
                ->where('entity_id = ?', $entityId)
        );

        return $value === false || $value === null ? null : (string)$value;
    }

    /**
     * Remove clients that were registered but never authorized within $days days.
     */
    public function deleteStalePendingClients(int $days): int
    {
        return (int)$this->resource->getConnection()->delete(
            $this->resource->getTableName(self::T_CLIENT),
            [
                'authorized_at IS NULL',
                'created_at < ?' => gmdate('Y-m-d H:i:s', time() - $days * 86400),
            ]
        );
    }

    // --- authorization codes -----------------------------------------------

    /**
     * Create a single-use code. Only its SHA-256 hash is stored; the returned
     * plaintext exists nowhere but in the redirect to the client.
     *
     * @param array<string,mixed> $data
     */
    public function createAuthCode(array $data): string
    {
        $code = bin2hex(random_bytes(32));
        $this->resource->getConnection()->insert($this->resource->getTableName(self::T_CODE), [
            'code'                  => $this->hashCode($code),
            'client_id'             => (string)$data['client_id'],
            'admin_id'              => (int)$data['admin_id'],
            'redirect_uri'          => (string)$data['redirect_uri'],
            'scope'                 => $data['scope'] ?? null,
            'code_challenge'        => (string)$data['code_challenge'],
            'code_challenge_method' => (string)$data['code_challenge_method'],
            'resource'              => $data['resource'] ?? null,
            'expires_at'            => time() + $this->config->getAuthorizationCodeLifetime(),
        ]);

        return $code;
    }

    /**
     * Redeem a code: returns its row exactly once and never for an expired code.
     *
     * The row is locked, deleted and committed in one transaction, so of two
     * concurrent requests carrying the same code only one gets a row back.
     *
     * @return array<string,mixed>|null
     */
    public function consumeAuthCode(string $code): ?array
    {
        if ($code === '') {
            return null;
        }

        $conn  = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::T_CODE);

        $conn->beginTransaction();
        try {
            $row = $conn->fetchRow(
                $conn->select()->from($table)->where('code = ?', $this->hashCode($code))->forUpdate(true)
            );
            $deleted = $row ? (int)$conn->delete($table, ['entity_id = ?' => (int)$row['entity_id']]) : 0;
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }

        if (!$row || $deleted !== 1) {
            return null;
        }
        if ((int)$row['expires_at'] < time()) {
            return null; // expired codes are deleted above and never honoured
        }

        return $row;
    }

    public function deleteExpiredAuthCodes(): int
    {
        return (int)$this->resource->getConnection()->delete(
            $this->resource->getTableName(self::T_CODE),
            ['expires_at < ?' => time()]
        );
    }

    // --- internals ---------------------------------------------------------

    private function hashCode(string $code): string
    {
        return hash('sha256', $code);
    }

    private function sanitiseClientName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        $name = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name));
        if ($name === '') {
            return null;
        }

        return function_exists('mb_substr')
            ? mb_substr($name, 0, self::MAX_CLIENT_NAME_LENGTH)
            : substr($name, 0, self::MAX_CLIENT_NAME_LENGTH);
    }

    /**
     * Bound the number of never-authorized clients before adding one.
     *
     * At the configured cap the oldest are dropped — but never one registered in
     * the last few minutes, because an admin may be looking at its consent screen
     * right now. If a burst of registrations leaves nothing old enough to drop,
     * the table is allowed to grow to a hard ceiling and registration is refused
     * beyond it, so unauthenticated requests can neither fill the table nor evict
     * a connection that is in progress.
     *
     * @return bool false when the registration must be refused
     */
    private function makeRoomForPendingClient(): bool
    {
        $conn  = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::T_CLIENT);
        $cap   = $this->config->getMaxPendingClients();

        $pending = (int)$conn->fetchOne(
            $conn->select()->from($table, ['COUNT(*)'])->where('authorized_at IS NULL')
        );
        if ($pending < $cap) {
            return true;
        }

        $ids = $conn->fetchCol(
            $conn->select()
                ->from($table, ['entity_id'])
                ->where('authorized_at IS NULL')
                ->where('created_at < ?', gmdate('Y-m-d H:i:s', time() - self::PENDING_GRACE_SECONDS))
                ->order('entity_id ASC')
                ->limit($pending - $cap + 1)
        );
        if ($ids) {
            $conn->delete($table, ['entity_id IN (?)' => $ids]);
        }

        return $pending - count($ids) < $cap * self::PENDING_HARD_CAP_FACTOR;
    }
}
