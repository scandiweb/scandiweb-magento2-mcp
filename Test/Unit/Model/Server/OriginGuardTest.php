<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Server;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Server\OriginGuard;

class OriginGuardTest extends TestCase
{
    public function testRules(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getBrowserOrigins')->willReturn(['https://claude.ai']);
        $guard = new OriginGuard($config);

        $this->assertTrue($guard->permits(null), 'desktop/server clients send no Origin');
        $this->assertTrue($guard->permits('https://claude.ai'));
        $this->assertTrue($guard->permits('https://claude.ai/'));
        $this->assertFalse($guard->permits('https://evil.test'));
        $this->assertFalse($guard->permits('https://claude.ai.evil.test'));
    }

    public function testCorsHeadersOnlyForListedOrigins(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getBrowserOrigins')->willReturn(['https://claude.ai']);
        $guard = new OriginGuard($config);

        $this->assertSame([], $guard->corsHeaders(null));
        $this->assertSame([], $guard->corsHeaders('https://evil.test', true));
        $headers = $guard->corsHeaders('https://claude.ai', true);
        $this->assertSame('https://claude.ai', $headers['Access-Control-Allow-Origin']);
        $this->assertNotContains('*', $headers);
        $this->assertArrayNotHasKey('Access-Control-Allow-Credentials', $headers);
    }
}
