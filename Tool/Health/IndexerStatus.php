<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Health;

use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\ConnectorToolInterface;
use Scandiweb\Mcp\Model\Health\StoreHealth;

class IndexerStatus implements ConnectorToolInterface
{
    public function __construct(private readonly StoreHealth $health)
    {
    }

    public function toolName(): string
    {
        return 'health_indexer_status';
    }

    public function toolTitle(): string
    {
        return 'Indexer status';
    }

    public function aiGuidance(): string
    {
        return 'Each indexer: status (valid / invalid = "Reindex required" / working / suspended), mode (schedule = "Update by Schedule", realtime = "Update on Save"), '
            . 'last update, and for scheduled ones the changelog backlog waiting for cron (indexer_update_all_views). Like bin/magento indexer:status.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'indexers' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'string', 'maxLength' => 100], 'description' => 'Only these indexer ids; omit for all.'],
                'only_problems' => ['type' => 'boolean', 'description' => 'Only indexers that are not valid or have a backlog.'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return StoreHealth::INDEX_ACL;
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $rows = $this->health->indexers(isset($arguments['indexers']) ? array_map('strval', $arguments['indexers']) : null);
        $all = $rows;
        if (!empty($arguments['only_problems'])) {
            $rows = array_values(array_filter($rows, fn($r) => $r['status'] !== 'valid' || ($r['schedule']['backlog'] ?? 0) > 0));
        }
        return ToolOutcome::ok([
            'indexers' => $rows,
            'summary' => [
                'total' => count($all),
                'invalid' => array_column(array_filter($all, fn($r) => $r['status'] === 'invalid'), 'id'),
                'working' => array_column(array_filter($all, fn($r) => $r['status'] === 'working'), 'id'),
                'scheduled' => count(array_filter($all, fn($r) => $r['mode'] === 'schedule')),
                'realtime' => count(array_filter($all, fn($r) => $r['mode'] === 'realtime')),
            ],
            'note' => 'Invalid indexers are rebuilt by cron (indexer_reindex_all_invalid); backlogs are processed by cron (indexer_update_all_views). Both need cron running: see health_cron_status.',
        ]);
    }
}
