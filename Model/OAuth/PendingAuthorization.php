<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\OAuth;

use Magento\Framework\App\CacheInterface;

/**
 * Holds a validated authorize request between the public endpoint and the admin consent screen.
 */
class PendingAuthorization
{
    public const COOKIE = 'smcp_pending';
    private const PREFIX = 'scandiweb_mcp_pending_';
    private const TTL = 600;

    public function __construct(private readonly CacheInterface $cache)
    {
    }

    public function save(array $request): string
    {
        $id = bin2hex(random_bytes(16));
        $this->cache->save((string)json_encode($request), self::PREFIX . $id, [], self::TTL);
        return $id;
    }

    public function load(string $id): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            return null;
        }
        $raw = $this->cache->load(self::PREFIX . $id);
        $data = $raw ? json_decode($raw, true) : null;
        return is_array($data) ? $data : null;
    }

    public function delete(string $id): void
    {
        if (preg_match('/^[a-f0-9]{32}$/', $id)) {
            $this->cache->remove(self::PREFIX . $id);
        }
    }
}
