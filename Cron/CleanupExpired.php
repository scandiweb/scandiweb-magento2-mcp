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

class CleanupExpired
{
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
    }
}
