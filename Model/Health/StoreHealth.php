<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Health;

use Magento\Cron\Model\ConfigInterface as CronConfig;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Indexer\ConfigInterface as IndexerConfig;
use Magento\Framework\Indexer\IndexerInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Mview\View\ChangelogTableNotExistsException;
use Magento\Framework\Mview\ViewInterface;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

/**
 * Cache, indexer and cron state, read through Magento's @api interfaces; cron through cron_schedule (no API exists).
 */
class StoreHealth
{
    public const CACHE_ACL = 'Magento_Backend::cache';
    public const CACHE_FLUSH_ACL = 'Magento_Backend::refresh_cache_type';
    public const INDEX_ACL = 'Magento_Indexer::index';
    public const INVALIDATE_ACL = 'Magento_Indexer::invalidate';
    // No core ACL for cron; System > Tools is where cache and index management live.
    public const TOOLS_ACL = 'Magento_Backend::tools';
    public const LOGS_ACL = 'Scandiweb_Mcp::health_logs';
    public const CRON_RECENT_MINUTES = 15;
    private const EXACT_BACKLOG_MAX_ROWS = 100000;

    public function __construct(
        private readonly TypeListInterface $cacheTypes,
        private readonly IndexerConfig $indexerConfig,
        private readonly IndexerRegistry $indexerRegistry,
        private readonly ResourceConnection $resource,
        private readonly CronConfig $cronConfig,
        private readonly PiiMasker $masker
    ) {
    }

    /**
     * @return array<string, array{id: string, label: string, enabled: bool, invalidated: bool}>
     */
    public function caches(): array
    {
        $invalidated = $this->cacheTypes->getInvalidated();
        $out = [];
        foreach ($this->cacheTypes->getTypes() as $id => $type) {
            $out[(string)$id] = [
                'id' => (string)$id,
                'label' => (string)$type->getData('cache_type'),
                'enabled' => (bool)$type->getData('status'),
                'invalidated' => isset($invalidated[$id]),
            ];
        }
        return $out;
    }

    /** @return string[] */
    public function cacheTypeIds(): array
    {
        return array_map('strval', array_keys($this->cacheTypes->getTypes()));
    }

    public function cleanCacheType(string $type): void
    {
        $this->cacheTypes->cleanType($type);
    }

    /** @return string[] */
    public function indexerIds(): array
    {
        return array_map('strval', array_keys($this->indexerConfig->getIndexers()));
    }

    public function indexer(string $id): IndexerInterface
    {
        return $this->indexerRegistry->get($id);
    }

    /**
     * @param bool $exactBacklog count distinct pending entities (one indexed query per scheduled indexer); else changelog rows only
     */
    public function indexers(?array $ids = null, bool $exactBacklog = true): array
    {
        $out = [];
        foreach ($this->indexerIds() as $id) {
            if ($ids !== null && !in_array($id, $ids, true)) {
                continue;
            }
            $indexer = $this->indexer($id);
            $row = [
                'id' => $id,
                'title' => (string)$indexer->getTitle(),
                'status' => (string)$indexer->getStatus(),
                'mode' => $indexer->isScheduled() ? 'schedule' : 'realtime',
                'updated' => $indexer->getLatestUpdated() ?: null,
            ];
            if ($indexer->isScheduled()) {
                $view = $indexer->getView();
                $row['schedule'] = ['status' => (string)$view->getState()->getStatus(), 'updated' => $view->getState()->getUpdated() ?: null]
                    + $this->backlog($view, $exactBacklog);
            }
            $out[] = $row;
        }
        return $out;
    }

    private function backlog(ViewInterface $view, bool $exact): array
    {
        $changelog = $view->getChangelog();
        try {
            $current = (int)$changelog->getVersion();
        } catch (ChangelogTableNotExistsException) {
            return ['backlog' => null, 'note' => 'changelog table missing'];
        }
        $from = (int)$view->getState()->getVersionId();
        $rows = max(0, $current - $from);
        if (!$exact || $rows === 0 || $rows > self::EXACT_BACKLOG_MAX_ROWS) {
            return ['backlog' => $rows, 'backlog_is' => $rows === 0 ? 'exact' : 'changelog rows (an entity can appear more than once)'];
        }
        $c = $this->resource->getConnection();
        $count = (int)$c->fetchOne($c->select()
            ->from($this->resource->getTableName($changelog->getName()), [new Expression('COUNT(DISTINCT ' . $c->quoteIdentifier($changelog->getColumnName()) . ')')])
            ->where('version_id > ?', $from));
        return ['backlog' => $count, 'backlog_is' => 'exact (distinct entities)'];
    }

    /**
     * Whether cron ran recently, and per group / job what cron_schedule holds (Magento keeps only recent history).
     */
    public function cron(int $stuckMinutes = 60, ?string $group = null): array
    {
        $c = $this->resource->getConnection();
        $t = $this->resource->getTableName('cron_schedule');
        $stuckBefore = gmdate('Y-m-d H:i:s', time() - $stuckMinutes * 60);
        $overall = $c->fetchRow($c->select()->from($t, [
            'rows' => new Expression('COUNT(*)'),
            'last_started' => new Expression('MAX(executed_at)'),
            'last_scheduled_by_cron' => new Expression('MAX(created_at)'),
            'oldest' => new Expression('MIN(created_at)'),
        ])) ?: [];
        $jobs = $c->fetchAll($c->select()->from($t, [
            'job_code',
            'last_success' => new Expression("MAX(CASE WHEN status = 'success' THEN finished_at END)"),
            'last_started' => new Expression('MAX(executed_at)'),
            'errors' => new Expression("SUM(status = 'error')"),
            'missed' => new Expression("SUM(status = 'missed')"),
            'pending' => new Expression("SUM(status = 'pending')"),
            'running' => new Expression("SUM(status = 'running')"),
            'stuck' => new Expression($c->quoteInto("SUM(status = 'running' AND executed_at < ?)", $stuckBefore)),
        ])->group('job_code'));
        $lastErrors = [];
        $ids = $c->select()->from($t, [new Expression('MAX(schedule_id)')])->where('status = ?', 'error')->group('job_code');
        foreach ($c->fetchAll($c->select()->from($t, ['job_code', 'messages', 'executed_at', 'finished_at'])->where('schedule_id IN (?)', $ids)) as $row) {
            $lastErrors[$row['job_code']] = [
                'at' => $row['finished_at'] ?: $row['executed_at'],
                'message' => $this->message((string)$row['messages']),
            ];
        }
        $stuck = $c->fetchAll($c->select()->from($t, ['schedule_id', 'job_code', 'executed_at'])
            ->where('status = ?', 'running')->where('executed_at < ?', $stuckBefore)->order('executed_at ASC')->limit(20));

        $groupOf = [];
        foreach ((array)$this->cronConfig->getJobs() as $groupId => $groupJobs) {
            foreach (array_keys((array)$groupJobs) as $code) {
                $groupOf[(string)$code] = (string)$groupId;
            }
        }
        $groups = [];
        $problems = [];
        foreach ($jobs as $job) {
            $code = (string)$job['job_code'];
            $g = $groupOf[$code] ?? 'not in config';
            if ($group !== null && $g !== $group) {
                continue;
            }
            $s = &$groups[$g];
            $s ??= ['group' => $g, 'jobs' => 0, 'last_success' => null, 'last_error' => null, 'errors' => 0, 'missed' => 0, 'pending' => 0, 'running' => 0, 'stuck' => 0];
            $s['jobs']++;
            foreach (['errors', 'missed', 'pending', 'running', 'stuck'] as $k) {
                $s[$k] += (int)$job[$k];
            }
            if ($job['last_success'] && $job['last_success'] > (string)$s['last_success']) {
                $s['last_success'] = $job['last_success'];
            }
            if (isset($lastErrors[$code]) && (!$s['last_error'] || $lastErrors[$code]['at'] > $s['last_error']['at'])) {
                $s['last_error'] = ['job_code' => $code] + $lastErrors[$code];
            }
            unset($s);
            if ((int)$job['errors'] || (int)$job['stuck'] || (int)$job['missed']) {
                $problems[] = [
                    'job_code' => $code, 'group' => $g, 'errors' => (int)$job['errors'], 'missed' => (int)$job['missed'],
                    'stuck' => (int)$job['stuck'], 'last_success' => $job['last_success'], 'last_error' => $lastErrors[$code] ?? null,
                ];
            }
        }
        usort($problems, fn($a, $b) => [$b['stuck'], $b['errors'], $b['missed']] <=> [$a['stuck'], $a['errors'], $a['missed']]);
        $lastActivity = max((string)($overall['last_started'] ?? ''), (string)($overall['last_scheduled_by_cron'] ?? '')) ?: null;
        $recentFrom = gmdate('Y-m-d H:i:s', time() - self::CRON_RECENT_MINUTES * 60);
        return [
            'ran_in_last_15_min' => $lastActivity !== null && $lastActivity >= $recentFrom,
            'last_activity' => $lastActivity,
            'last_job_started' => $overall['last_started'] ?? null,
            'history_from' => $overall['oldest'] ?? null,
            'history_rows' => (int)($overall['rows'] ?? 0),
            'stuck_after_minutes' => $stuckMinutes,
            'groups' => array_values($groups),
            'stuck_jobs' => array_values(array_map(
                fn($r) => ['schedule_id' => (int)$r['schedule_id'], 'job_code' => $r['job_code'], 'started' => $r['executed_at']],
                array_filter($stuck, fn($r) => $group === null || ($groupOf[$r['job_code']] ?? 'not in config') === $group)
            )),
            'jobs_with_problems' => array_slice($problems, 0, 50),
            'jobs_with_problems_total' => count($problems),
        ];
    }

    private function message(string $text): string
    {
        $text = $this->masker->text(trim($text));
        return mb_strlen($text) > 500 ? mb_substr($text, 0, 500) . '…' : $text;
    }
}
