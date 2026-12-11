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

use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Scandiweb\Mcp\Model\Config;

/**
 * The gate every endpoint of the module passes first: the enable switches and the
 * IP allowlist. Keeping it in one place is what makes "Enable MCP Server = No" and
 * "Enable OAuth = No" actually switch the endpoints off.
 */
class EndpointGuard
{
    public const STATUS_DISABLED   = 404;
    public const STATUS_IP_BLOCKED = 403;

    public function __construct(
        private Config $config,
        private IpAllowlist $ipAllowlist,
        private RemoteAddress $remoteAddress
    ) {
    }

    /**
     * @param bool $oauthEndpoint true for the OAuth and discovery endpoints, false for /mcp itself
     * @return int|null HTTP status to answer with, or null when the request may proceed
     */
    public function check(bool $oauthEndpoint = true): ?int
    {
        $enabled = $oauthEndpoint ? $this->config->isOauthEnabled() : $this->config->isEnabled();
        if (!$enabled) {
            return self::STATUS_DISABLED;
        }
        if (!$this->ipAllowlist->isAllowed($this->getClientIp())) {
            return self::STATUS_IP_BLOCKED;
        }

        return null;
    }

    public function getClientIp(): ?string
    {
        $ip = $this->remoteAddress->getRemoteAddress();

        return is_string($ip) && $ip !== '' ? $ip : null;
    }
}
