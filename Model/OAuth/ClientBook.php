<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\OAuth;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Exception\LocalizedException;

class ClientBook
{
    private const TABLE = 'scandiweb_mcp_client';
    private const MAX_ID_LENGTH = 64;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly RedirectMatcher $redirectMatcher,
        private readonly CimdResolver $cimd
    ) {
    }

    /**
     * The id we store: CIMD URLs become a short stable local id.
     */
    public function normaliseId(string $clientId): string
    {
        return $this->cimd->isCimdId($clientId) ? CimdResolver::localId($clientId) : $clientId;
    }

    /**
     * @param string[] $redirectUris
     * @param string[] $scopes
     */
    public function create(string $name, array $redirectUris, array $scopes, ?int $createdBy, ?string $clientId = null): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 255) {
            throw new LocalizedException(__('Client name is required (max 255 characters).'));
        }
        $redirectUris = array_values(array_unique(array_filter(array_map('trim', $redirectUris))));
        if (!$redirectUris) {
            throw new LocalizedException(__('At least one redirect URI is required.'));
        }
        foreach ($redirectUris as $uri) {
            if ($error = $this->redirectMatcher->validateForRegistration($uri)) {
                throw new LocalizedException(__('%1: %2', $uri, $error));
            }
        }
        $scopes = array_values(array_intersect(Urls::SCOPES, $scopes)) ?: ['mcp:read'];
        $clientId = $clientId !== null && trim($clientId) !== '' ? $this->validateCustomId(trim($clientId)) : 'smcp-client-' . bin2hex(random_bytes(12));

        try {
            $this->resource->getConnection()->insert($this->table(), [
                'client_id' => $clientId,
                'name' => $name,
                'redirect_uris' => json_encode($redirectUris, JSON_UNESCAPED_SLASHES),
                'allowed_scopes' => implode(' ', $scopes),
                'created_by' => $createdBy,
            ]);
        } catch (DuplicateException) {
            throw new LocalizedException(__('A client with client_id "%1" already exists.', $clientId));
        }
        return $clientId;
    }

    /**
     * A URL id would always be read as a metadata-URL (CIMD) client, and "cimd-" ids belong to those,
     * so a registered client with either could never sign in.
     */
    private function validateCustomId(string $clientId): string
    {
        if (str_contains($clientId, '://') || str_starts_with($clientId, 'cimd-')) {
            throw new LocalizedException(__('client_id cannot be a URL or start with "cimd-"; use a plain id such as "claude-desktop".'));
        }
        if (strlen($clientId) > self::MAX_ID_LENGTH || !preg_match('/^[A-Za-z0-9._~-]+$/', $clientId)) {
            throw new LocalizedException(__('client_id may use only letters, digits and . _ ~ - (max %1 characters).', self::MAX_ID_LENGTH));
        }
        $connection = $this->resource->getConnection();
        if ($connection->fetchOne($connection->select()->from($this->table(), ['client_id'])->where('client_id = ?', $clientId)) !== false) {
            throw new LocalizedException(__('A client with client_id "%1" already exists.', $clientId));
        }
        return $clientId;
    }

    /**
     * @return array{client_id: string, name: string, redirect_uris: string[], allowed_scopes: string[], revoked: int}|null
     */
    public function get(string $clientId): ?array
    {
        if ($this->cimd->isCimdId($clientId)) {
            return $this->getCimd($clientId);
        }
        if ($clientId === '' || strlen($clientId) > self::MAX_ID_LENGTH) {
            return null;
        }
        // Mirrored metadata-URL clients stop working when sign-in by metadata URL is switched off.
        if (str_starts_with($clientId, 'cimd-') && !$this->cimd->isEnabled()) {
            return null;
        }
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow($connection->select()->from($this->table())->where('client_id = ?', $clientId));
        return $row ? $this->hydrate($row) : null;
    }

    /**
     * A CIMD client is mirrored into our table on first use, so admins see it and can revoke it (a revoked one stays revoked).
     */
    private function getCimd(string $url): ?array
    {
        $localId = CimdResolver::localId($url);
        $connection = $this->resource->getConnection();
        $existing = $connection->fetchRow($connection->select()->from($this->table())->where('client_id = ?', $localId));
        if ($existing && (int)$existing['revoked'] === 1) {
            return $this->hydrate($existing);
        }
        $doc = $this->cimd->fetch($url);
        if ($doc === null) {
            return null;
        }
        $row = [
            'name' => $doc['name'] . ' (' . parse_url($url, PHP_URL_HOST) . ', CIMD)',
            'redirect_uris' => json_encode($doc['redirect_uris'], JSON_UNESCAPED_SLASHES),
        ];
        if ($existing) {
            $connection->update($this->table(), $row, ['client_id = ?' => $localId]);
        } else {
            $connection->insert($this->table(), $row + ['client_id' => $localId, 'allowed_scopes' => 'mcp:read mcp:write', 'created_by' => null]);
        }
        return $this->get($localId);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function allClients(): array
    {
        $connection = $this->resource->getConnection();
        return array_map(
            fn(array $row) => $this->hydrate($row),
            $connection->fetchAll($connection->select()->from($this->table())->order('entity_id DESC'))
        );
    }

    /**
     * Added scopes apply to new logins only; removed ones are dropped from existing connections at their next refresh.
     *
     * @param string[] $scopes
     */
    public function setScopes(string $clientId, array $scopes): bool
    {
        $scopes = array_values(array_intersect(Urls::SCOPES, $scopes)) ?: ['mcp:read'];
        return $this->resource->getConnection()->update(
            $this->table(),
            ['allowed_scopes' => implode(' ', $scopes)],
            ['client_id = ?' => $clientId, 'revoked = ?' => 0]
        ) > 0 || ($this->get($clientId)['allowed_scopes'] ?? null) === $scopes;
    }

    /**
     * Makes the client confidential (or rotates its secret). The plain secret is returned once and kept only as a hash.
     */
    public function issueSecret(string $clientId): string
    {
        $secret = 'smcp-secret-' . bin2hex(random_bytes(24));
        $updated = $this->resource->getConnection()->update(
            $this->table(),
            ['secret_hash' => hash('sha256', $secret)],
            ['client_id = ?' => $clientId, 'revoked = ?' => 0]
        );
        if ($updated < 1) {
            throw new LocalizedException(__('Unknown or revoked client "%1".', $clientId));
        }
        return $secret;
    }

    public function verifySecret(array $client, string $secret): bool
    {
        return $client['secret_hash'] !== '' && $secret !== '' && hash_equals($client['secret_hash'], hash('sha256', $secret));
    }

    public function revoke(string $clientId): bool
    {
        $connection = $this->resource->getConnection();
        $connection->update(
            $this->resource->getTableName('scandiweb_mcp_token'),
            ['revoked' => 1],
            ['client_id = ?' => $clientId]
        );
        return $connection->update($this->table(), ['revoked' => 1], ['client_id = ?' => $clientId]) > 0;
    }

    private function hydrate(array $row): array
    {
        return [
            'client_id' => (string)$row['client_id'],
            'name' => (string)$row['name'],
            'redirect_uris' => (array)json_decode((string)$row['redirect_uris'], true),
            'allowed_scopes' => array_values(array_filter(explode(' ', (string)$row['allowed_scopes']))),
            'revoked' => (int)$row['revoked'],
            'created_at' => (string)($row['created_at'] ?? ''),
            'secret_hash' => (string)($row['secret_hash'] ?? ''),
            'confidential' => (string)($row['secret_hash'] ?? '') !== '',
        ];
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
