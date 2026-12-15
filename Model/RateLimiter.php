<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model;

use Magento\Framework\App\CacheInterface;

/**
 * Fixed one-minute window per token. Cache-based, so approximate under heavy concurrency: good enough
 * to stop a runaway agent loop, not a billing meter.
 */
class RateLimiter
{
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly Config $config,
        private readonly Clock $clock
    ) {
    }

    /**
     * @return int seconds to wait; 0 when the call may proceed
     */
    public function hit(string $bucket): int
    {
        if (!$this->config->isThrottleEnabled()) {
            return 0;
        }
        $now = $this->clock->now();
        $window = intdiv($now, 60);
        $key = 'scandiweb_mcp_rl_' . hash('sha256', $bucket) . '_' . $window;
        $count = (int)$this->cache->load($key) + 1;
        if ($count > $this->config->getThrottleCallsPerMinute()) {
            return 60 - ($now % 60);
        }
        $this->cache->save((string)$count, $key, [], 120);
        return 0;
    }
}
