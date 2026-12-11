<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Service\IpAllowlist;

class IpAllowlistTest extends TestCase
{
    /**
     * @param string[] $rules
     */
    private function allowlist(array $rules): IpAllowlist
    {
        $config = $this->createMock(Config::class);
        $config->method('getAllowedIps')->willReturn($rules);

        return new IpAllowlist($config);
    }

    public function testEmptyListAllowsEveryone(): void
    {
        $this->assertTrue($this->allowlist([])->isAllowed('203.0.113.7'));
        $this->assertTrue($this->allowlist([])->isAllowed(null));
    }

    public function testNonEmptyListRejectsUnknownAndMissingAddress(): void
    {
        $list = $this->allowlist(['203.0.113.7']);

        $this->assertTrue($list->isAllowed('203.0.113.7'));
        $this->assertFalse($list->isAllowed('203.0.113.8'));
        $this->assertFalse($list->isAllowed(null));
        $this->assertFalse($list->isAllowed(''));
        $this->assertFalse($list->isAllowed('not-an-ip'));
    }

    /**
     * @dataProvider matchProvider
     */
    public function testMatches(string $ip, string $rule, bool $expected): void
    {
        $this->assertSame($expected, $this->allowlist([])->matches($ip, $rule));
    }

    public static function matchProvider(): array
    {
        return [
            'exact v4'                    => ['198.51.100.4', '198.51.100.4', true],
            'different v4'                => ['198.51.100.5', '198.51.100.4', false],
            '/24 inside'                  => ['198.51.100.200', '198.51.100.0/24', true],
            '/24 outside'                 => ['198.51.101.1', '198.51.100.0/24', false],
            '/20 inside'                  => ['10.1.15.255', '10.1.0.0/20', true],
            '/20 outside'                 => ['10.1.16.0', '10.1.0.0/20', false],
            '/32'                         => ['10.0.0.1', '10.0.0.1/32', true],
            '/0 matches every v4'         => ['8.8.8.8', '0.0.0.0/0', true],
            '/0 v4 does not match v6'     => ['2001:db8::1', '0.0.0.0/0', false],
            'exact v6'                    => ['2001:db8::1', '2001:db8:0:0:0:0:0:1', true],
            'v6 /32 inside'               => ['2001:db8:abcd::1', '2001:db8::/32', true],
            'v6 /32 outside'              => ['2001:db9::1', '2001:db8::/32', false],
            'v6 /127'                     => ['2001:db8::1', '2001:db8::/127', true],
            'v4-mapped v6 vs v4 rule'     => ['::ffff:203.0.113.7', '203.0.113.7', true],
            'v4-mapped v6 vs v4 range'    => ['::ffff:203.0.113.7', '203.0.113.0/24', true],
            'prefix too large'            => ['10.0.0.1', '10.0.0.0/33', false],
            'empty prefix'                => ['10.0.0.1', '10.0.0.0/', false],
            'negative prefix'             => ['10.0.0.1', '10.0.0.0/-1', false],
            'garbage rule'                => ['10.0.0.1', 'office', false],
            'string prefix is not a match' => ['10.0.0.10', '10.0.0.1', false],
            'surrounding whitespace'      => ['10.0.0.1', ' 10.0.0.0/8 ', true],
        ];
    }
}
