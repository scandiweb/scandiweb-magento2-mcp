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

class CacheStatus implements ConnectorToolInterface
{
    public function __construct(private readonly StoreHealth $health)
    {
    }

    public function toolName(): string
    {
        return 'health_cache_status';
    }

    public function toolTitle(): string
    {
        return 'Cache status';
    }

    public function aiGuidance(): string
    {
        return 'Every cache type with enabled/disabled and invalidated ("needs refresh"), like System > Cache Management. '
            . 'Use health_cache_flush to propose cleaning invalidated ones.';
    }

    public function argumentsSchema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
    }

    public function requiredPermission(): string
    {
        return StoreHealth::CACHE_ACL;
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $caches = array_values($this->health->caches());
        return ToolOutcome::ok([
            'types' => $caches,
            'disabled' => array_column(array_filter($caches, fn($c) => !$c['enabled']), 'id'),
            'invalidated' => array_column(array_filter($caches, fn($c) => $c['invalidated']), 'id'),
        ]);
    }
}
