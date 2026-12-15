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
use Scandiweb\Mcp\Model\Change\ActionTargetInterface;
use Scandiweb\Mcp\Model\Health\StoreHealth;

/**
 * Cleans cache types like the admin "Refresh" mass action (TypeListInterface::cleanType). One-way.
 */
class CacheFlushTarget implements ActionTargetInterface
{
    public const TYPE = 'cache_flush';

    public function __construct(private readonly StoreHealth $health)
    {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return StoreHealth::CACHE_FLUSH_ACL;
    }

    public function getFields(): array
    {
        return ['action' => 'text', 'types' => 'text', 'what_happens' => 'text'];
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
        return [StoreHealth::CACHE_FLUSH_ACL];
    }

    /**
     * @param string[] $types empty with $invalidated = every invalidated type
     * @return array{ref: string, label: string, payload: array}
     */
    public function prepare(array $types, bool $invalidated): array
    {
        $caches = $this->health->caches();
        $types = array_values(array_unique(array_map('strval', $types)));
        if ($unknown = array_diff($types, array_keys($caches))) {
            throw new LocalizedException(__('Unknown cache type: %1. Known: %2.', implode(', ', $unknown), implode(', ', array_keys($caches))));
        }
        if ($invalidated) {
            $types = array_values(array_unique(array_merge($types, array_keys(array_filter($caches, fn($c) => $c['invalidated'])))));
        }
        if (!$types) {
            throw new LocalizedException(__($invalidated ? 'No cache type is invalidated; nothing to flush.' : 'Give the cache types to flush, or invalidated: true.'));
        }
        $lines = [sprintf('Cleans %d cache type(s), like System > Cache Management > Refresh: %s.', count($types),
            implode(', ', array_map(fn($t) => sprintf('%s (%s%s)', $t, $caches[$t]['label'], $caches[$t]['invalidated'] ? ', invalidated' : ''), $types)))];
        if ($disabled = array_filter($types, fn($t) => !$caches[$t]['enabled'])) {
            $lines[] = 'Disabled (cleaning changes nothing for them): ' . implode(', ', $disabled) . '.';
        }
        if (in_array('full_page', $types, true)) {
            $lines[] = 'Full page cache: storefront pages are rebuilt on the next visits, so the store is slower for a while.';
        }
        if (array_intersect($types, ['config', 'layout', 'block_html', 'reflection', 'db_ddl', 'compiled_config', 'eav', 'translate'])) {
            $lines[] = 'The next requests rebuild these caches and are slower; on a busy store prefer a quiet time.';
        }
        $lines[] = 'Cannot be undone, and there is nothing to undo: cleaned caches rebuild themselves.';
        return [
            'ref' => mb_substr(implode(',', $types), 0, 255),
            'label' => mb_substr('Flush cache: ' . implode(', ', $types), 0, 255),
            'payload' => ['action' => 'cache_flush', 'types' => $types, 'what_happens' => $lines],
        ];
    }

    public function execute(array $payload): mixed
    {
        $types = array_map('strval', (array)($payload['types'] ?? []));
        $known = $this->health->cacheTypeIds();
        if ($unknown = array_diff($types, $known)) {
            throw new LocalizedException(__('Unknown cache type: %1.', implode(', ', $unknown)));
        }
        foreach ($types as $type) {
            $this->health->cleanCacheType($type);
        }
        return ['flushed' => $types, 'note' => sprintf('%d cache type(s) cleaned.', count($types))];
    }
}
