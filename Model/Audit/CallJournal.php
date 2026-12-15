<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Audit;

use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Config;

/**
 * One row in scandiweb_mcp_audit per tools/call: who, which tool, outcome, time taken, scrubbed arguments.
 */
class CallJournal
{
    private const TABLE = 'scandiweb_mcp_audit';
    private const TEXT_CAP = 4000;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly SensitiveDataScrubber $scrubber,
        private readonly Config $config,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Swallows its own failures, so a broken journal never breaks the call it describes.
     */
    public function record(
        ?array $identity,
        string $rpcMethod,
        ?string $tool,
        string $status,
        int $elapsedMs,
        array $arguments,
        ?string $error,
        ?string $ip
    ): void {
        if (!$this->config->isAuditEnabled()) {
            return;
        }
        $clip = static fn(?string $s, int $len): ?string => $s === null ? null : mb_substr($s, 0, $len);
        $row = [
            'client_id' => $identity['client_id'] ?? null,
            'admin_user_id' => $identity['admin_user_id'] ?? null,
            'method' => $clip($rpcMethod, 64),
            'tool' => $clip($tool, 128),
            'status' => $status,
            'duration_ms' => max(0, $elapsedMs),
            'arguments' => $clip((string)json_encode($this->scrubber->scrub($arguments), JSON_UNESCAPED_UNICODE), self::TEXT_CAP),
            'error' => $error === null ? null : $clip((string)$this->scrubber->scrub($error), self::TEXT_CAP),
            'ip' => $clip($ip, 45),
        ];
        try {
            $this->resource->getConnection()->insert($this->resource->getTableName(self::TABLE), $row);
        } catch (\Throwable $e) {
            $this->logger->error('AI connector: call journal row not saved: ' . $e->getMessage());
        }
    }
}
