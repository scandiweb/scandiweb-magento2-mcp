<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\OAuth;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Exception\LocalizedException;

/**
 * RFC 7591 client registration, for AI apps that set themselves up from the MCP address alone (Microsoft Copilot Studio).
 * A registered client still needs an admin login and the consent screen for every connection, like a metadata-URL client.
 */
class DynamicRegistration
{
    public const ID_PREFIX = 'smcp-dcr-';
    private const ALL_PER_HOUR = 60;
    private const PER_IP_PER_HOUR = 10;

    public function __construct(
        private readonly ClientBook $clients,
        private readonly CacheInterface $cache
    ) {
    }

    /**
     * @return array{status: int, body: array}
     */
    public function register(array $metadata, string $ip): array
    {
        if ($this->tooMany($ip)) {
            return ['status' => 429, 'body' => ['error' => 'slow_down', 'error_description' => 'Too many registrations from this address; try again later.']];
        }
        $uris = $metadata['redirect_uris'] ?? null;
        if (!is_array($uris) || !$uris || count($uris) > 10 || array_filter($uris, static fn($u) => !is_string($u))) {
            return self::invalid('invalid_redirect_uri', 'redirect_uris must be a list of 1 to 10 URLs.');
        }
        $method = (string)($metadata['token_endpoint_auth_method'] ?? 'client_secret_basic');
        if (!in_array($method, ['none', 'client_secret_post', 'client_secret_basic'], true)) {
            return self::invalid('invalid_client_metadata', 'token_endpoint_auth_method must be none, client_secret_post or client_secret_basic.');
        }
        foreach ((array)($metadata['grant_types'] ?? ['authorization_code']) as $grant) {
            if (!in_array($grant, ['authorization_code', 'refresh_token'], true)) {
                return self::invalid('invalid_client_metadata', 'Only authorization_code and refresh_token are supported.');
            }
        }
        $name = trim(mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', (string)($metadata['client_name'] ?? '')) ?? '', 0, 80)) ?: 'AI client';
        $id = self::ID_PREFIX . bin2hex(random_bytes(12));
        try {
            $this->clients->create($name . ' (self-registered)', $uris, Urls::SCOPES, null, $id);
        } catch (LocalizedException $e) {
            return self::invalid('invalid_redirect_uri', $e->getMessage());
        }
        $body = [
            'client_id' => $id,
            'client_id_issued_at' => time(),
            'client_name' => $name,
            'redirect_uris' => array_values($uris),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $method,
            'scope' => implode(' ', Urls::SCOPES),
        ];
        if ($method !== 'none') {
            $body['client_secret'] = $this->clients->issueSecret($id);
            $body['client_secret_expires_at'] = 0;
        }
        return ['status' => 201, 'body' => $body];
    }

    private function tooMany(string $ip): bool
    {
        $hour = intdiv(time(), 3600);
        $key = 'scandiweb_mcp_dcr_' . hash('sha256', $ip) . '_' . $hour;
        $count = (int)$this->cache->load($key) + 1;
        $this->cache->save((string)$count, $key, [], 3700);
        // A store-wide cap too: rotating addresses must not fill the clients table.
        $allKey = 'scandiweb_mcp_dcr_all_' . $hour;
        $all = (int)$this->cache->load($allKey) + 1;
        $this->cache->save((string)$all, $allKey, [], 3700);
        return $count > self::PER_IP_PER_HOUR || $all > self::ALL_PER_HOUR;
    }

    private static function invalid(string $error, string $description): array
    {
        return ['status' => 400, 'body' => ['error' => $error, 'error_description' => $description]];
    }
}
