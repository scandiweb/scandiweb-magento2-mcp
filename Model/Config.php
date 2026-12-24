<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;

class Config
{
    private const PREFIX = 'scandiweb_mcp/';

    public function __construct(private readonly ScopeConfigInterface $scopeConfig)
    {
    }

    public function isCimdEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . 'security/cimd_enabled');
    }

    /**
     * @return string[]
     */
    public function getCimdHosts(): array
    {
        $raw = (string)$this->scopeConfig->getValue(self::PREFIX . 'security/cimd_hosts');
        return array_values(array_filter(array_map(fn($h) => strtolower(trim($h)), preg_split('/[\s,]+/', $raw) ?: [])));
    }

    /**
     * Hosts product images may be fetched from (https only); empty = adding images from a URL is off.
     *
     * @return string[]
     */
    public function getImageHosts(): array
    {
        $raw = (string)$this->scopeConfig->getValue(self::PREFIX . 'approval/image_hosts');
        return array_values(array_filter(array_map(fn($h) => strtolower(trim($h)), preg_split('/[\s,]+/', $raw) ?: [])));
    }

    public function isDcrEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . 'security/dcr_enabled');
    }

    public function isTelemetryEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . 'telemetry/enabled');
    }

    public function getTelemetryEndpoint(): string
    {
        return trim((string)$this->scopeConfig->getValue(self::PREFIX . 'telemetry/endpoint'));
    }

    /**
     * Already decrypted: config.xml declares the Encrypted backend, so Magento decrypts it on read.
     */
    public function getTelemetryKey(): string
    {
        return (string)$this->scopeConfig->getValue(self::PREFIX . 'telemetry/key');
    }

    public function isServerEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . 'endpoint/active');
    }

    /**
     * Store-wide switch for tools that propose changes; each token still needs the mcp:write scope too.
     */
    public function isWritingAllowed(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . 'endpoint/write_tools');
    }

    /**
     * Store-wide: customer data never reaches the AI, whatever the connected admin's role allows.
     */
    public function isCustomerDataHidden(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . 'privacy/hide_customer_data');
    }

    /**
     * Lets the AI client apply a proposed change when the user confirms in chat. Off: approval only in Magento admin.
     */
    public function isChatApprovalEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . 'approval/chat_enabled');
    }

    /**
     * Extra product attribute codes the AI may propose changes to (store-specific attributes such as ERP fields).
     *
     * @return string[]
     */
    public function getExtraProductAttributes(): array
    {
        $raw = (string)$this->scopeConfig->getValue(self::PREFIX . 'approval/extra_product_attributes');
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', $raw) ?: []))));
    }

    public function isAllProductAttributesAllowed(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . 'approval/all_product_attributes');
    }

    public function isApiBridgeEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . 'api_bridge/enabled');
    }

    /**
     * Lines like "GET *", "POST /V1/salesRules", "* /V1/coupons*" (method, then a glob on the route URL).
     *
     * @return string[]
     */
    public function getApiBridgeAllowedRoutes(): array
    {
        $raw = (string)$this->scopeConfig->getValue(self::PREFIX . 'api_bridge/allowed_routes');
        return array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $raw) ?: [])));
    }

    /**
     * Records without an API the AI may propose changes to: "Vendor_Module/Record" per line, * allowed.
     *
     * @return string[]
     */
    public function getWritableRecords(): array
    {
        $raw = (string)$this->scopeConfig->getValue(self::PREFIX . 'api_bridge/writable_records');
        return array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $raw) ?: [])));
    }

    public function getAccessTokenTtl(): int
    {
        return max(60, (int)$this->scopeConfig->getValue(self::PREFIX . 'security/access_token_ttl'));
    }

    public function getRefreshTokenTtl(): int
    {
        return max(3600, (int)$this->scopeConfig->getValue(self::PREFIX . 'security/refresh_token_ttl'));
    }

    /**
     * Browser origins (scheme://host[:port]) allowed to call the endpoint; one per line or comma-separated.
     *
     * @return string[]
     */
    public function getBrowserOrigins(): array
    {
        $lines = preg_split('/[\s,]+/', (string)$this->scopeConfig->getValue(self::PREFIX . 'security/browser_origins')) ?: [];
        return array_values(array_filter(array_map(static fn(string $o): string => rtrim($o, '/'), $lines)));
    }

    public function isThrottleEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . 'throttle/active');
    }

    public function getThrottleCallsPerMinute(): int
    {
        return max(1, (int)$this->scopeConfig->getValue(self::PREFIX . 'throttle/calls_per_minute'));
    }

    public function isAuditEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . 'audit/enabled');
    }

    public function getAuditKeepDays(): int
    {
        return max(1, (int)$this->scopeConfig->getValue(self::PREFIX . 'audit/keep_days'));
    }
}
