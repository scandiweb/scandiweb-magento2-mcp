<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Service;

use Magento\Framework\App\CacheInterface;

/**
 * Fixed-window counter kept in Magento's cache. It slows a single source down; it
 * is not exact under concurrency (parallel requests can read the same count) and
 * a cache flush resets it, so the hard bound on unauthenticated writes is the
 * pending-client ceiling in {@see OAuthStorage}, not this.
 */
class RateLimiter
{
    private const KEY_PREFIX = 'scandiweb_mcp_rl_';

    public function __construct(private CacheInterface $cache)
    {
    }

    /**
     * Count one attempt. Returns false when $limit attempts were already made in
     * the current window. A limit of 0 or less disables the check.
     */
    public function attempt(string $bucket, string $subject, int $limit, int $windowSeconds): bool
    {
        if ($limit <= 0) {
            return true;
        }

        $id   = self::KEY_PREFIX . hash('sha256', $bucket . '|' . $subject);
        $now  = time();
        $data = json_decode((string)$this->cache->load($id), true);

        if (!is_array($data) || (int)($data['reset'] ?? 0) <= $now) {
            $data = ['count' => 0, 'reset' => $now + $windowSeconds];
        }
        if ((int)$data['count'] >= $limit) {
            return false;
        }

        $data['count'] = (int)$data['count'] + 1;
        $this->cache->save((string)json_encode($data), $id, [], max(1, (int)$data['reset'] - $now));

        return true;
    }
}
