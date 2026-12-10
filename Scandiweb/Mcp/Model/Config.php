<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * Single reader for every scandiweb_mcp/* setting, so each switch shown in the
 * admin is read in exactly one place and enforced by the code that uses it.
 */
class Config
{
    public const XML_ENABLED                 = 'scandiweb_mcp/general/enabled';
    public const XML_SERVER_NAME             = 'scandiweb_mcp/general/server_name';
    public const XML_ALLOWED_IPS             = 'scandiweb_mcp/security/allowed_ips';
    public const XML_ALLOW_ADMIN_TOKENS      = 'scandiweb_mcp/security/allow_admin_tokens';
    public const XML_OAUTH_ENABLED           = 'scandiweb_mcp/oauth/enabled';
    public const XML_REDIRECT_HOSTS          = 'scandiweb_mcp/oauth/allowed_redirect_hosts';
    public const XML_ALLOW_LOOPBACK          = 'scandiweb_mcp/oauth/allow_loopback_redirects';
    public const XML_CODE_TTL                = 'scandiweb_mcp/oauth/authorization_code_lifetime';
    public const XML_TOKEN_TTL               = 'scandiweb_mcp/oauth/access_token_lifetime';
    public const XML_REGISTRATION_RATE_LIMIT = 'scandiweb_mcp/oauth/registration_rate_limit';
    public const XML_MAX_PENDING_CLIENTS     = 'scandiweb_mcp/oauth/max_pending_clients';
    public const XML_PENDING_CLIENT_DAYS     = 'scandiweb_mcp/oauth/pending_client_lifetime_days';
    public const XML_LOGGING_ENABLED         = 'scandiweb_mcp/logging/enabled';
    public const XML_LOG_LEVEL               = 'scandiweb_mcp/logging/log_level';

    public function __construct(private ScopeConfigInterface $scopeConfig)
    {
    }

    /** Master switch: when off, every endpoint of the module answers 404. */
    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_ENABLED);
    }

    /** OAuth is available only when both the server and OAuth are enabled. */
    public function isOauthEnabled(): bool
    {
        return $this->isEnabled() && $this->scopeConfig->isSetFlag(self::XML_OAUTH_ENABLED);
    }

    /** Whether /mcp also accepts native Magento admin tokens (full REST credentials). */
    public function isAdminTokenAllowed(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_ALLOW_ADMIN_TOKENS);
    }

    public function getServerName(): string
    {
        return (string)($this->scopeConfig->getValue(self::XML_SERVER_NAME) ?: 'Magento MCP Server');
    }

    /**
     * @return string[] IP addresses and CIDR ranges; empty means "any IP".
     */
    public function getAllowedIps(): array
    {
        return $this->splitList((string)$this->scopeConfig->getValue(self::XML_ALLOWED_IPS));
    }

    /**
     * @return string[] lower-cased host names (optionally "*.example.com")
     */
    public function getAllowedRedirectHosts(): array
    {
        return array_map(
            'strtolower',
            $this->splitList((string)$this->scopeConfig->getValue(self::XML_REDIRECT_HOSTS))
        );
    }

    public function isLoopbackRedirectAllowed(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_ALLOW_LOOPBACK);
    }

    public function getAuthorizationCodeLifetime(): int
    {
        return $this->positiveInt(self::XML_CODE_TTL, 600);
    }

    public function getAccessTokenLifetime(): int
    {
        return $this->positiveInt(self::XML_TOKEN_TTL, 14400);
    }

    /** Client registrations allowed per IP per hour; 0 disables the limit. */
    public function getRegistrationRateLimit(): int
    {
        $value = $this->scopeConfig->getValue(self::XML_REGISTRATION_RATE_LIMIT);

        return $value === null || $value === '' ? 10 : max(0, (int)$value);
    }

    /** Upper bound on registered clients that no admin has authorized yet. */
    public function getMaxPendingClients(): int
    {
        return $this->positiveInt(self::XML_MAX_PENDING_CLIENTS, 500);
    }

    public function getPendingClientLifetimeDays(): int
    {
        return $this->positiveInt(self::XML_PENDING_CLIENT_DAYS, 7);
    }

    public function isLoggingEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_LOGGING_ENABLED);
    }

    public function getLogLevel(): string
    {
        return (string)$this->scopeConfig->getValue(self::XML_LOG_LEVEL);
    }

    public function getBaseUrl(): string
    {
        $url = $this->scopeConfig->getValue('web/secure/base_url')
            ?: $this->scopeConfig->getValue('web/unsecure/base_url');

        return rtrim((string)$url, '/') . '/';
    }

    private function positiveInt(string $path, int $default): int
    {
        $value = (int)$this->scopeConfig->getValue($path);

        return $value > 0 ? $value : $default;
    }

    /**
     * @return string[]
     */
    private function splitList(string $raw): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $raw) ?: [])));
    }
}
