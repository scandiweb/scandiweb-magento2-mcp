<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Token;

use Scandiweb\Mcp\Model\Clock;
use Scandiweb\Mcp\Model\Config;

class TokenService
{
    public const PREFIX = 'smcp_';
    private const REFRESH_PREFIX = 'smcpr_';

    public function __construct(
        private readonly TokenStorageInterface $storage,
        private readonly Config $config,
        private readonly Clock $clock
    ) {
    }

    /**
     * @return array{access_token: string, refresh_token: string, token_type: string, expires_in: int, scope: string}
     */
    public function issue(string $clientId, int $adminUserId, string $scope, ?string $familyId = null): array
    {
        $access = self::PREFIX . $this->random();
        $refresh = self::REFRESH_PREFIX . $this->random();
        $now = $this->clock->now();
        $ttl = $this->config->getAccessTokenTtl();

        $this->storage->insert([
            'token_hash' => $this->hash($access),
            'refresh_hash' => $this->hash($refresh),
            'family_id' => $familyId ?? bin2hex(random_bytes(16)),
            'client_id' => $clientId,
            'admin_user_id' => $adminUserId,
            'scope' => $scope,
            'expires_at' => $now + $ttl,
            'refresh_expires_at' => $now + $this->config->getRefreshTokenTtl(),
        ]);

        return [
            'access_token' => $access,
            'refresh_token' => $refresh,
            'token_type' => 'Bearer',
            'expires_in' => $ttl,
            'scope' => $scope,
        ];
    }

    /**
     * @return array{admin_user_id: int, client_id: string, scope: string, token_id: int}|null
     */
    public function verify(string $bearer): ?array
    {
        if (!str_starts_with($bearer, self::PREFIX)) {
            return null;
        }
        $row = $this->storage->findByTokenHash($this->hash($bearer));
        if ($row === null || (int)$row['revoked'] === 1 || (int)$row['expires_at'] <= $this->clock->now()) {
            return null;
        }
        $this->storage->touch((int)$row['entity_id'], $this->clock->now());

        return [
            'admin_user_id' => (int)$row['admin_user_id'],
            'client_id' => (string)$row['client_id'],
            'scope' => (string)$row['scope'],
            'token_id' => (int)$row['entity_id'],
        ];
    }

    /**
     * Rotates: the presented refresh token works once. A second use means it leaked,
     * so the whole family (every token descended from the same grant) is revoked.
     * The new token keeps only the scopes the client is still allowed, so lowering a client's
     * scopes reaches existing connections at their next refresh; with none left the family is revoked.
     *
     * @param string[] $allowedScopes the client's current allowed scopes
     */
    public function refresh(string $refreshToken, string $clientId, array $allowedScopes): ?array
    {
        if (!str_starts_with($refreshToken, self::REFRESH_PREFIX)) {
            return null;
        }
        $row = $this->storage->findByRefreshHash($this->hash($refreshToken));
        if ($row === null || !hash_equals((string)$row['client_id'], $clientId)) {
            return null;
        }
        if ((int)$row['refresh_used'] === 1 || !$this->storage->markRefreshUsed((int)$row['entity_id'])) {
            $this->storage->revokeFamily((string)$row['family_id']);
            return null;
        }
        if ((int)$row['revoked'] === 1 || (int)$row['refresh_expires_at'] <= $this->clock->now()) {
            return null;
        }
        $scope = implode(' ', array_intersect(explode(' ', (string)$row['scope']), $allowedScopes));
        if ($scope === '') {
            $this->storage->revokeFamily((string)$row['family_id']);
            return null;
        }
        $this->storage->revoke((int)$row['entity_id']);

        return $this->issue($clientId, (int)$row['admin_user_id'], $scope, (string)$row['family_id']);
    }

    public function revoke(int $entityId): void
    {
        $this->storage->revoke($entityId);
    }

    private function random(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
