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
     * @param int|null $limit per minute; the configured tool call limit when left out
     * @return int seconds to wait; 0 when the call may proceed
     */
    public function hit(string $bucket, ?int $limit = null): int
    {
        if ($wait = $this->wait($bucket, $limit)) {
            return $wait;
        }
        if ($this->config->isThrottleEnabled()) {
            $key = $this->key($bucket);
            $this->cache->save((string)((int)$this->cache->load($key) + 1), $key, [], 120);
        }
        return 0;
    }

    /** Like hit(), without counting the call. */
    public function wait(string $bucket, ?int $limit = null): int
    {
        if (!$this->config->isThrottleEnabled()
            || (int)$this->cache->load($this->key($bucket)) < ($limit ?? $this->config->getThrottleCallsPerMinute())) {
            return 0;
        }
        return 60 - ($this->clock->now() % 60);
    }

    private function key(string $bucket): string
    {
        return 'scandiweb_mcp_rl_' . hash('sha256', $bucket) . '_' . intdiv($this->clock->now(), 60);
    }
}
