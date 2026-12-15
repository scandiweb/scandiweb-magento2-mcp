<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Cron;

use Magento\Framework\App\ResourceConnection;
use Scandiweb\Mcp\Model\Clock;
use Scandiweb\Mcp\Model\Config;

/**
 * Purges old audit rows and tokens, closes proposals past their expiry, and marks changes failed whose apply or
 * revert never finished (PHP died mid-way), so they do not look pending or in progress forever.
 */
class CleanupExpired
{
    private const STUCK_AFTER = 3600;
    private const STUCK = [
        'applying' => 'The store stopped while applying this change and never recorded the outcome. It may be applied fully, partly or not at all: check the values in the admin before proposing it again.',
        'reverting' => 'The store stopped while reverting this change and never recorded the outcome. It may be reverted fully, partly or not at all: check the values in the admin.',
    ];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly Clock $clock
    ) {
    }

    public function execute(): void
    {
        $connection = $this->resource->getConnection();
        $cutoff = gmdate('Y-m-d H:i:s', $this->clock->now() - $this->config->getAuditKeepDays() * 86400);
        $connection->delete($this->resource->getTableName('scandiweb_mcp_audit'), ['created_at < ?' => $cutoff]);
        $connection->delete(
            $this->resource->getTableName('scandiweb_mcp_token'),
            ['refresh_expires_at < ?' => $this->clock->now() - 86400]
        );
        $connection->delete(
            $this->resource->getTableName('scandiweb_mcp_auth_code'),
            ['expires_at < ?' => $this->clock->now() - 3600]
        );
        $changes = $this->resource->getTableName('scandiweb_mcp_change');
        $connection->update($changes, ['status' => 'expired'], ['status = ?' => 'pending', 'expires_at < ?' => $this->clock->now()]);
        foreach (self::STUCK as $status => $error) {
            $connection->update(
                $changes,
                ['status' => 'failed', 'error' => $error],
                ['status = ?' => $status, 'updated_at < ?' => gmdate('Y-m-d H:i:s', $this->clock->now() - self::STUCK_AFTER)]
            );
        }
    }
}
