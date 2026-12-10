<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Service;

use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Service\EndpointGuard;
use Scandiweb\Mcp\Service\IpAllowlist;

/**
 * The config switches really switch the endpoints off.
 */
class EndpointGuardTest extends TestCase
{
    /**
     * @param string[] $allowedIps
     */
    private function guard(bool $enabled, bool $oauthEnabled, array $allowedIps = [], $ip = '203.0.113.7'): EndpointGuard
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn($enabled);
        // Mirrors Config::isOauthEnabled(): OAuth is on only if the server is on too.
        $config->method('isOauthEnabled')->willReturn($enabled && $oauthEnabled);
        $config->method('getAllowedIps')->willReturn($allowedIps);

        $remote = $this->createMock(RemoteAddress::class);
        $remote->method('getRemoteAddress')->willReturn($ip);

        return new EndpointGuard($config, new IpAllowlist($config), $remote);
    }

    public function testEverythingIs404WhenTheServerIsDisabled(): void
    {
        $guard = $this->guard(false, true);

        $this->assertSame(404, $guard->check(true));
        $this->assertSame(404, $guard->check(false));
    }

    public function testOauthEndpointsAre404WhenOauthIsDisabledButMcpStaysUp(): void
    {
        $guard = $this->guard(true, false);

        $this->assertSame(404, $guard->check(true));
        $this->assertNull($guard->check(false));
    }

    public function testEnabledAndUnrestrictedPasses(): void
    {
        $guard = $this->guard(true, true);

        $this->assertNull($guard->check(true));
        $this->assertNull($guard->check(false));
    }

    public function testIpAllowlistAppliesToOauthEndpointsToo(): void
    {
        $guard = $this->guard(true, true, ['198.51.100.0/24']);

        $this->assertSame(403, $guard->check(true));
        $this->assertSame(403, $guard->check(false));
        $this->assertNull($this->guard(true, true, ['203.0.113.0/24'])->check(true));
    }

    public function testUnknownClientAddressIsBlockedWhenAListIsSet(): void
    {
        $guard = $this->guard(true, true, ['203.0.113.7'], false);

        $this->assertNull($guard->getClientIp());
        $this->assertSame(403, $guard->check(true));
    }
}
