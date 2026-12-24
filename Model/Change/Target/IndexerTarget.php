<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Indexer\StateInterface;
use Scandiweb\Mcp\Model\Change\ActionTargetInterface;
use Scandiweb\Mcp\Model\Health\StoreHealth;

/**
 * Reindex through cron: marks indexers invalid (like Index Management > Invalidate index), and cron's
 * indexer_reindex_all_invalid rebuilds them. A full reindex of a big index takes minutes and must not run inside
 * the HTTP request, so only indexers in INLINE are allowed to run at approval. One-way.
 */
class IndexerTarget implements ActionTargetInterface
{
    /** StateInterface::STATUS_SUSPENDED, missing before 2.4.7 */
    private const SUSPENDED = 'suspended';
    public const TYPE = 'indexer_reindex';
    public const MODES = ['invalidate', 'reindex_now'];
    // Tiny on any store (one row per store scope); everything else goes through cron.
    public const INLINE = ['design_config_grid'];

    public function __construct(private readonly StoreHealth $health)
    {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return StoreHealth::INVALIDATE_ACL;
    }

    public function getFields(): array
    {
        return ['action' => 'text', 'mode' => 'text', 'indexers' => 'text', 'what_happens' => 'text'];
    }

    public function load(string $ref, ?int $storeId): array
    {
        return ['label' => $ref, 'values' => []];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $this->execute($values);
    }

    public function requiredPermissionsFor(array $payload): array
    {
        return [StoreHealth::INDEX_ACL, StoreHealth::INVALIDATE_ACL];
    }

    /**
     * @param string[] $ids
     * @param bool|null $cronRecent whether cron ran in the last 15 minutes (null = unknown)
     * @return array{ref: string, label: string, payload: array}
     */
    public function prepare(array $ids, string $mode, ?bool $cronRecent): array
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new LocalizedException(__('mode must be one of %1.', implode(', ', self::MODES)));
        }
        $ids = array_values(array_unique(array_map('strval', $ids)));
        if (!$ids) {
            throw new LocalizedException(__('Give at least one indexer id.'));
        }
        $known = $this->health->indexerIds();
        if ($unknown = array_diff($ids, $known)) {
            throw new LocalizedException(__('Unknown indexer: %1. Known: %2.', implode(', ', $unknown), implode(', ', $known)));
        }
        if ($mode === 'reindex_now' && ($slow = array_diff($ids, self::INLINE))) {
            throw new LocalizedException(__('%1 can take minutes to rebuild and cannot run inside a web request. Use mode "invalidate": cron rebuilds it. Only %2 can run now.',
                implode(', ', $slow), implode(', ', self::INLINE)));
        }
        $rows = [];
        $skip = [];
        foreach ($ids as $id) {
            $indexer = $this->health->indexer($id);
            $status = (string)$indexer->getStatus();
            if ($status === StateInterface::STATUS_WORKING || $status === self::SUSPENDED) {
                throw new LocalizedException(__('Indexer %1 is %2 right now; try again when it is finished.', $id, $status));
            }
            if ($mode === 'invalidate' && $status === StateInterface::STATUS_INVALID) {
                $skip[] = $id;
                continue;
            }
            $rows[$id] = sprintf('%s (%s, %s, update on %s)', $id, $indexer->getTitle(), $status, $indexer->isScheduled() ? 'schedule' : 'save');
        }
        if (!$rows) {
            throw new LocalizedException(__('Nothing to do: %1 already invalid; cron\'s indexer_reindex_all_invalid rebuilds them on its next run.', implode(', ', $skip)));
        }
        if ($mode === 'reindex_now') {
            $lines = [sprintf('Fully rebuilds %s now, at approval (small indexer, takes seconds).', implode('; ', $rows))];
        } else {
            $lines = [
                sprintf('Marks %d indexer(s) invalid ("Reindex required"): %s.', count($rows), implode('; ', $rows)),
                'Cron job indexer_reindex_all_invalid (group "index", every minute) then fully rebuilds them in the background. A big index can take minutes to hours.',
                'Until the rebuild finishes the storefront keeps the current index data; nothing is emptied.',
            ];
            $lines[] = match ($cronRecent) {
                true => 'Cron ran in the last 15 minutes, so the rebuild should start within a few minutes.',
                false => 'Warning: cron has NOT run in the last 15 minutes. The indexers stay "Reindex required" until cron runs again or someone runs bin/magento indexer:reindex ' . implode(' ', array_keys($rows)) . '.',
                default => 'Check health_cron_status: the rebuild needs cron.',
            };
        }
        if ($skip) {
            $lines[] = 'Already invalid, left as is: ' . implode(', ', $skip) . '.';
        }
        $lines[] = 'Cannot be undone (an index cannot be made "un-rebuilt").';
        return [
            'ref' => mb_substr(implode(',', array_keys($rows)), 0, 255),
            'label' => mb_substr(($mode === 'reindex_now' ? 'Reindex now: ' : 'Invalidate for reindex by cron: ') . implode(', ', array_keys($rows)), 0, 255),
            'payload' => ['action' => 'indexer_reindex', 'mode' => $mode, 'indexers' => array_keys($rows), 'what_happens' => $lines],
        ];
    }

    public function execute(array $payload): mixed
    {
        $mode = (string)($payload['mode'] ?? '');
        $ids = array_map('strval', (array)($payload['indexers'] ?? []));
        if (!in_array($mode, self::MODES, true) || ($mode === 'reindex_now' && array_diff($ids, self::INLINE))) {
            throw new LocalizedException(__('Not a valid reindex request.'));
        }
        if ($unknown = array_diff($ids, $this->health->indexerIds())) {
            throw new LocalizedException(__('Unknown indexer: %1.', implode(', ', $unknown)));
        }
        $out = [];
        foreach ($ids as $id) {
            $indexer = $this->health->indexer($id);
            if ($mode === 'reindex_now') {
                $started = microtime(true);
                $indexer->reindexAll();
                $out[$id] = ['status' => (string)$this->health->indexer($id)->getStatus(), 'seconds' => round(microtime(true) - $started, 2)];
            } else {
                $indexer->invalidate();
                $out[$id] = ['status' => (string)$this->health->indexer($id)->getStatus()];
            }
        }
        return [
            'mode' => $mode,
            'indexers' => $out,
            'note' => $mode === 'reindex_now'
                ? 'Rebuilt now.'
                : 'Marked invalid; cron (indexer_reindex_all_invalid) rebuilds them. Follow progress with health_indexer_status.',
        ];
    }
}
