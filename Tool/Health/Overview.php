<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Health;

use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\State;
use Magento\Framework\AuthorizationInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\ConnectorToolInterface;
use Scandiweb\Mcp\Model\Health\LogExcerpt;
use Scandiweb\Mcp\Model\Health\StoreHealth;

class Overview implements ConnectorToolInterface
{
    public function __construct(
        private readonly StoreHealth $health,
        private readonly LogExcerpt $logs,
        private readonly ProductMetadataInterface $productMetadata,
        private readonly State $state,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    public function toolName(): string
    {
        return 'health_overview';
    }

    public function toolTitle(): string
    {
        return 'Store health overview';
    }

    public function aiGuidance(): string
    {
        return 'One-call health check for support: Magento version/edition, deploy mode, cache, indexer and cron counts, log file sizes, '
            . 'and a plain list of problems. Sections the admin role cannot see are left out. Drill down with health_cache_status, '
            . 'health_indexer_status, health_cron_status and health_log_read.';
    }

    public function argumentsSchema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
    }

    public function requiredPermission(): string
    {
        return StoreHealth::TOOLS_ACL;
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $mode = $this->state->getMode();
        $out = [
            'magento' => trim($this->productMetadata->getName() . ' ' . $this->productMetadata->getEdition() . ' ' . $this->productMetadata->getVersion()),
            'deploy_mode' => $mode,
            'checked_at' => gmdate('Y-m-d H:i:s') . ' UTC',
        ];
        $problems = [];
        if ($mode !== State::MODE_PRODUCTION) {
            $problems[] = sprintf('Deploy mode is "%s"; a live store should run in production mode.', $mode);
        }
        $denied = [];

        if ($this->authorization->isAllowed(StoreHealth::CACHE_ACL)) {
            $caches = $this->health->caches();
            $disabled = array_keys(array_filter($caches, fn($c) => !$c['enabled']));
            $invalid = array_keys(array_filter($caches, fn($c) => $c['invalidated']));
            $out['cache'] = ['types' => count($caches), 'disabled' => $disabled, 'invalidated' => $invalid];
            if ($invalid) {
                $problems[] = sprintf('%d cache type(s) invalidated: %s (health_cache_flush).', count($invalid), implode(', ', $invalid));
            }
            if ($disabled) {
                $problems[] = sprintf('%d cache type(s) disabled: %s.', count($disabled), implode(', ', $disabled));
            }
        } else {
            $denied[] = 'cache';
        }

        if ($this->authorization->isAllowed(StoreHealth::INDEX_ACL)) {
            $rows = $this->health->indexers(null, false);
            $by = fn(string $s) => array_column(array_filter($rows, fn($r) => $r['status'] === $s), 'id');
            $backlogs = [];
            foreach ($rows as $r) {
                if (($r['schedule']['backlog'] ?? 0) > 0) {
                    $backlogs[$r['id']] = (int)$r['schedule']['backlog'];
                }
            }
            arsort($backlogs);
            $out['indexers'] = [
                'total' => count($rows),
                'invalid' => $by('invalid'),
                'working' => $by('working'),
                'suspended' => $by('suspended'),
                'scheduled' => count(array_filter($rows, fn($r) => $r['mode'] === 'schedule')),
                'realtime' => count(array_filter($rows, fn($r) => $r['mode'] === 'realtime')),
                'backlog_changelog_rows' => array_slice($backlogs, 0, 5, true),
            ];
            if ($out['indexers']['invalid']) {
                $problems[] = sprintf('%d indexer(s) need a reindex: %s.', count($out['indexers']['invalid']), implode(', ', $out['indexers']['invalid']));
            }
            if ($out['indexers']['suspended']) {
                $problems[] = 'Suspended indexer(s): ' . implode(', ', $out['indexers']['suspended']) . '.';
            }
            if ($backlogs && max($backlogs) > 10000) {
                $problems[] = sprintf('Large indexer backlog: %s has %d changelog rows waiting for cron.', array_key_first($backlogs), reset($backlogs));
            }
        } else {
            $denied[] = 'indexers';
        }

        $cron = $this->health->cron();
        $out['cron'] = [
            'ran_in_last_15_min' => $cron['ran_in_last_15_min'],
            'last_activity' => $cron['last_activity'],
            'stuck' => count($cron['stuck_jobs']),
            'errors' => array_sum(array_column($cron['groups'], 'errors')),
            'missed' => array_sum(array_column($cron['groups'], 'missed')),
            'pending' => array_sum(array_column($cron['groups'], 'pending')),
            'jobs_with_problems' => $cron['jobs_with_problems_total'],
            'history_from' => $cron['history_from'],
        ];
        if (!$cron['ran_in_last_15_min']) {
            $problems[] = $cron['last_activity']
                ? sprintf('Cron has not run since %s UTC: indexers, emails, queues and scheduled jobs are not processed.', $cron['last_activity'])
                : 'Cron has never run (cron_schedule is empty).';
        }
        if ($out['cron']['stuck']) {
            $problems[] = sprintf('%d cron job(s) stuck in "running" for over an hour.', $out['cron']['stuck']);
        }
        if ($out['cron']['errors']) {
            $problems[] = sprintf('%d failed cron run(s) in the kept history (health_cron_status).', $out['cron']['errors']);
        }

        if ($this->authorization->isAllowed(StoreHealth::LOGS_ACL)) {
            foreach (['exception.log', 'system.log'] as $file) {
                $out['logs'][$file] = $this->logs->stat($file);
            }
        } else {
            $denied[] = 'logs';
        }
        if ($denied) {
            $out['not_shown_no_access'] = $denied;
        }
        $out['problems'] = $problems;
        return ToolOutcome::ok($out);
    }
}
