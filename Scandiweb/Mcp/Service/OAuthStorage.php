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

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;

/**
 * Persistence for OAuth clients (dynamic registration) and single-use
 * authorization codes. Plain table access — no models needed for two small tables.
 */
class OAuthStorage
{
    private const T_CLIENT      = 'scandiweb_mcp_oauth_client';
    private const T_CODE        = 'scandiweb_mcp_oauth_code';
    private const XML_CODE_TTL  = 'scandiweb_mcp/oauth/authorization_code_lifetime';

    public function __construct(
        private ResourceConnection $resource,
        private ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * @param string[] $redirectUris
     * @return array{client_id:string,client_secret:?string}
     */
    public function createClient(?string $name, array $redirectUris): array
    {
        $clientId = 'mcp-' . bin2hex(random_bytes(10));
        $conn     = $this->resource->getConnection();
        $conn->insert($this->resource->getTableName(self::T_CLIENT), [
            'client_id'     => $clientId,
            'client_secret' => null, // public client (PKCE)
            'client_name'   => $name,
            'redirect_uris' => json_encode(array_values($redirectUris)),
        ]);

        return ['client_id' => $clientId, 'client_secret' => null];
    }

    /**
     * @return array<string,mixed>|null
     */
    public function getClient(string $clientId): ?array
    {
        $conn = $this->resource->getConnection();
        $row  = $conn->fetchRow(
            $conn->select()->from($this->resource->getTableName(self::T_CLIENT))->where('client_id = ?', $clientId)
        );
        if (!$row) {
            return null;
        }
        $row['redirect_uris'] = json_decode((string)$row['redirect_uris'], true) ?: [];

        return $row;
    }

    /**
     * @param array<string,mixed> $data
     */
    public function createAuthCode(array $data): string
    {
        $code = bin2hex(random_bytes(32));
        $conn = $this->resource->getConnection();
        $conn->insert($this->resource->getTableName(self::T_CODE), [
            'code'                  => $code,
            'client_id'             => $data['client_id'],
            'admin_id'              => (int)$data['admin_id'],
            'redirect_uri'          => $data['redirect_uri'],
            'scope'                 => $data['scope'] ?? null,
            'code_challenge'        => $data['code_challenge'] ?? null,
            'code_challenge_method' => $data['code_challenge_method'] ?? null,
            'resource'              => $data['resource'] ?? null,
            'expires_at'            => time() + $this->codeTtl(),
        ]);

        return $code;
    }

    private function codeTtl(): int
    {
        return (int)($this->scopeConfig->getValue(self::XML_CODE_TTL) ?: 600);
    }

    /**
     * Fetch and immediately delete an auth code (single use). Returns null if unknown.
     *
     * @return array<string,mixed>|null
     */
    public function consumeAuthCode(string $code): ?array
    {
        $conn  = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::T_CODE);
        $row   = $conn->fetchRow($conn->select()->from($table)->where('code = ?', $code));
        if (!$row) {
            return null;
        }
        $conn->delete($table, ['code = ?' => $code]);

        return $row;
    }
}
