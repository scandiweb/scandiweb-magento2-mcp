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
use Scandiweb\Mcp\Service\RedirectUriValidator;

class RedirectUriValidatorTest extends TestCase
{
    /**
     * @param string[] $hosts
     */
    private function validator(array $hosts = ['claude.ai', 'chatgpt.com', '*.example.org'], bool $loopback = true): RedirectUriValidator
    {
        $config = $this->createMock(Config::class);
        $config->method('getAllowedRedirectHosts')->willReturn($hosts);
        $config->method('isLoopbackRedirectAllowed')->willReturn($loopback);

        return new RedirectUriValidator($config);
    }

    /**
     * @dataProvider acceptedProvider
     */
    public function testAcceptsAllowlistedHttpsAndLoopback(string $uri): void
    {
        $this->assertNull($this->validator()->validate($uri));
        $this->assertTrue($this->validator()->isAllowed($uri));
    }

    public static function acceptedProvider(): array
    {
        return [
            'allowlisted https'       => ['https://claude.ai/api/mcp/auth_callback'],
            'host is case-insensitive' => ['https://Claude.AI/api/mcp/auth_callback'],
            'second allowlisted host' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
            'explicit port'           => ['https://claude.ai:8443/cb'],
            'query string'            => ['https://claude.ai/cb?x=1'],
            'wildcard subdomain'      => ['https://app.example.org/cb'],
            'http localhost'          => ['http://localhost:33418/callback'],
            'http 127.0.0.1'          => ['http://127.0.0.1:8080/callback'],
            'http ipv6 loopback'      => ['http://[::1]:8080/callback'],
            'https localhost'         => ['https://localhost/callback'],
        ];
    }

    /**
     * @dataProvider rejectedProvider
     */
    public function testRejectsEverythingElse(string $uri): void
    {
        $this->assertNotNull($this->validator()->validate($uri), $uri . ' must be rejected');
    }

    public static function rejectedProvider(): array
    {
        return [
            'host not on allowlist'        => ['https://attacker.example/cb'],
            'plain http on a real host'    => ['http://claude.ai/api/mcp/auth_callback'],
            'custom scheme'                => ['cursor://anysphere.cursor/oauth'],
            'javascript scheme'            => ['javascript:alert(1)'],
            'data scheme'                  => ['data:text/html,x'],
            'ftp on loopback'              => ['ftp://localhost/cb'],
            'allowlisted host as userinfo' => ['https://claude.ai@attacker.example/cb'],
            'credentials'                  => ['https://user:pass@claude.ai/cb'],
            'fragment'                     => ['https://claude.ai/cb#frag'],
            'fragment hiding the host'     => ['https://attacker.example#@claude.ai/'],
            'backslash confusion'          => ['https://claude.ai\\@attacker.example/cb'],
            'allowlisted as suffix only'   => ['https://notclaude.ai/cb'],
            'allowlisted as prefix only'   => ['https://claude.ai.attacker.example/cb'],
            'wildcard does not match apex' => ['https://example.org/cb'],
            'wildcard look-alike'          => ['https://evilexample.org/cb'],
            'allowlisted host in path'     => ['https://attacker.example/claude.ai'],
            'allowlisted host in query'    => ['https://attacker.example/?claude.ai'],
            'relative'                     => ['/callback'],
            'scheme-relative'              => ['//claude.ai/cb'],
            'empty'                        => [''],
            'whitespace'                   => ['https://claude.ai/cb x'],
            'control character'            => ["https://claude.ai/cb\n"],
            'non-ascii host'               => ['https://clаude.ai/cb'],
            'too long'                     => ['https://claude.ai/' . str_repeat('a', 600)],
            'loopback look-alike'          => ['http://localhost.attacker.example/cb'],
            'private network, not loopback' => ['http://192.168.1.10/cb'],
        ];
    }

    public function testLoopbackCanBeSwitchedOff(): void
    {
        $validator = $this->validator(['claude.ai'], false);

        $this->assertNotNull($validator->validate('http://localhost:8080/callback'));
        $this->assertNotNull($validator->validate('http://127.0.0.1/callback'));
        $this->assertNull($validator->validate('https://claude.ai/cb'));
    }

    public function testEmptyAllowlistAllowsOnlyLoopback(): void
    {
        $validator = $this->validator([], true);

        $this->assertNotNull($validator->validate('https://claude.ai/cb'));
        $this->assertNull($validator->validate('http://localhost/cb'));
    }

    public function testListValidation(): void
    {
        $validator = $this->validator();

        $this->assertNull($validator->validateList(['https://claude.ai/a', 'http://localhost/b']));
        $this->assertNotNull($validator->validateList([]), 'empty list');
        $this->assertNotNull($validator->validateList('https://claude.ai/a'), 'not an array');
        $this->assertNotNull($validator->validateList([['https://claude.ai/a']]), 'non-string entry');
        $this->assertNotNull($validator->validateList(['https://claude.ai/a', 'https://attacker.example/b']), 'one bad entry');
        $this->assertNotNull(
            $validator->validateList(array_fill(0, RedirectUriValidator::MAX_URIS + 1, 'https://claude.ai/a')),
            'too many entries'
        );
    }

    public function testHostForConsentScreen(): void
    {
        $validator = $this->validator();

        $this->assertSame('claude.ai', $validator->getHost('https://Claude.AI/api/mcp/auth_callback'));
        $this->assertSame('localhost', $validator->getHost('http://localhost:1234/cb'));
        $this->assertTrue($validator->isLoopback('http://127.0.0.1:1234/cb'));
        $this->assertFalse($validator->isLoopback('https://claude.ai/cb'));
    }
}
