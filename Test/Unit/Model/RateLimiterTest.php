<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model;

use Magento\Framework\App\CacheInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Clock;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\RateLimiter;

class RateLimiterTest extends TestCase
{
    private int $now = 1_800_000_010;

    private function limiter(bool $enabled = true): RateLimiter
    {
        $store = [];
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(function ($k) use (&$store) {
            return $store[$k] ?? false;
        });
        $cache->method('save')->willReturnCallback(function ($v, $k) use (&$store) {
            $store[$k] = $v;
            return true;
        });
        $config = $this->createMock(Config::class);
        $config->method('isThrottleEnabled')->willReturn($enabled);
        $config->method('getThrottleCallsPerMinute')->willReturn(3);
        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturnCallback(fn() => $this->now);
        return new RateLimiter($cache, $config, $clock);
    }

    public function testBlocksAfterLimitWithinTheMinute(): void
    {
        $limiter = $this->limiter();

        $this->assertSame(0, $limiter->hit('token-1'));
        $this->assertSame(0, $limiter->hit('token-1'));
        $this->assertSame(0, $limiter->hit('token-1'));
        $this->assertGreaterThan(0, $limiter->hit('token-1'));
        $this->assertSame(0, $limiter->hit('token-2'), 'buckets are separate');
        $this->now += 60;
        $this->assertSame(0, $limiter->hit('token-1'), 'new window');
    }

    public function testOwnLimitAndWaitWithoutCounting(): void
    {
        $limiter = $this->limiter();
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(0, $limiter->wait('ip', 1), 'waiting does not count');
        }
        $this->assertSame(0, $limiter->hit('ip', 1));
        $this->assertGreaterThan(0, $limiter->wait('ip', 1));
        $this->assertGreaterThan(0, $limiter->hit('ip', 1));
    }

    public function testSwitchedOff(): void
    {
        $limiter = $this->limiter(false);
        $limiter->hit('ip', 1);
        $this->assertSame(0, $limiter->hit('ip', 1));
    }
}
