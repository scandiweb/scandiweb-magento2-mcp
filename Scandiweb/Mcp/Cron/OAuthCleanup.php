<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Cron;

use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Service\AccessTokenStorage;
use Scandiweb\Mcp\Service\OAuthStorage;

/**
 * Hourly housekeeping for the OAuth tables: expired authorization codes, clients
 * that registered but were never authorized, and tokens that expired long ago.
 * Runs even when the server is disabled, so leftovers do not linger.
 */
class OAuthCleanup
{
    /** Expired tokens stay visible in the admin grid for this long before deletion. */
    private const EXPIRED_TOKEN_RETENTION = 30 * 86400;

    public function __construct(
        private OAuthStorage $storage,
        private AccessTokenStorage $accessTokens,
        private Config $config
    ) {
    }

    public function execute(): void
    {
        $this->storage->deleteExpiredAuthCodes();
        $this->storage->deleteStalePendingClients($this->config->getPendingClientLifetimeDays());
        $this->accessTokens->deleteExpired(self::EXPIRED_TOKEN_RETENTION);
    }
}
