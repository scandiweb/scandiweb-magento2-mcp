<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Token;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Clock;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\TokenService;

class TokenServiceTest extends TestCase
{
    private InMemoryTokenStorage $storage;
    private int $now = 1_800_000_000;
    private TokenService $service;

    protected function setUp(): void
    {
        $this->storage = new InMemoryTokenStorage();
        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturnCallback(fn() => $this->now);
        $config = $this->createMock(Config::class);
        $config->method('getAccessTokenTtl')->willReturn(3600);
        $config->method('getRefreshTokenTtl')->willReturn(86400);
        $this->service = new TokenService($this->storage, $config, $clock);
    }

    public function testIssuedTokenVerifies(): void
    {
        $issued = $this->service->issue('client-1', 7, 'mcp:read');

        $this->assertStringStartsWith('smcp_', $issued['access_token']);
        $this->assertSame(3600, $issued['expires_in']);
        $this->assertSame(
            ['admin_user_id' => 7, 'client_id' => 'client-1', 'scope' => 'mcp:read', 'token_id' => 1],
            $this->service->verify($issued['access_token'])
        );
    }

    public function testRawTokensAreNeverStored(): void
    {
        $issued = $this->service->issue('client-1', 7, 'mcp:read');
        $dump = json_encode($this->storage->rows);

        $this->assertStringNotContainsString($issued['access_token'], $dump);
        $this->assertStringNotContainsString($issued['refresh_token'], $dump);
    }

    public function testExpiredTokenIsRejected(): void
    {
        $issued = $this->service->issue('client-1', 7, 'mcp:read');
        $this->now += 3601;

        $this->assertNull($this->service->verify($issued['access_token']));
    }

    public function testRevokedTokenIsRejected(): void
    {
        $issued = $this->service->issue('client-1', 7, 'mcp:read');
        $this->service->revoke(1);

        $this->assertNull($this->service->verify($issued['access_token']));
    }

    public function testUnknownOrForeignTokensAreRejected(): void
    {
        $this->assertNull($this->service->verify('smcp_doesnotexist'));
        $this->assertNull($this->service->verify('eyJhbGciOiJIUzI1NiJ9.magento.jwt'));
    }

    public function testRefreshRotatesAndOldRefreshDies(): void
    {
        $first = $this->service->issue('client-1', 7, 'mcp:read');
        $second = $this->service->refresh($first['refresh_token'], 'client-1', ['mcp:read', 'mcp:write']);

        $this->assertNotNull($second);
        $this->assertNotSame($first['access_token'], $second['access_token']);
        $this->assertNotNull($this->service->verify($second['access_token']));
        $this->assertNull($this->service->verify($first['access_token']), 'old access token is revoked on rotation');
    }

    public function testRefreshReuseRevokesTheWholeFamily(): void
    {
        $first = $this->service->issue('client-1', 7, 'mcp:read');
        $second = $this->service->refresh($first['refresh_token'], 'client-1', ['mcp:read', 'mcp:write']);

        $this->assertNull($this->service->refresh($first['refresh_token'], 'client-1', ['mcp:read', 'mcp:write']));
        $this->assertNull($this->service->verify($second['access_token']), 'reuse means theft: kill the family');
    }

    public function testRefreshForAnotherClientIsRejected(): void
    {
        $first = $this->service->issue('client-1', 7, 'mcp:read');

        $this->assertNull($this->service->refresh($first['refresh_token'], 'client-2', ['mcp:read', 'mcp:write']));
    }

    public function testExpiredRefreshIsRejected(): void
    {
        $first = $this->service->issue('client-1', 7, 'mcp:read');
        $this->now += 86401;

        $this->assertNull($this->service->refresh($first['refresh_token'], 'client-1', ['mcp:read', 'mcp:write']));
    }

    public function testRefreshDropsScopesTheClientNoLongerHas(): void
    {
        $first = $this->service->issue('client-1', 7, 'mcp:read mcp:write');
        $second = $this->service->refresh($first['refresh_token'], 'client-1', ['mcp:read']);

        $this->assertSame('mcp:read', $second['scope']);
        $this->assertSame('mcp:read', $this->service->verify($second['access_token'])['scope']);
    }

    public function testRefreshNeverWidensTheGrantedScope(): void
    {
        $first = $this->service->issue('client-1', 7, 'mcp:read');

        $this->assertSame('mcp:read', $this->service->refresh($first['refresh_token'], 'client-1', ['mcp:read', 'mcp:write'])['scope']);
    }

    public function testRefreshWithNoScopeLeftIsRefusedAndRevoked(): void
    {
        $first = $this->service->issue('client-1', 7, 'mcp:write');

        $this->assertNull($this->service->refresh($first['refresh_token'], 'client-1', ['mcp:read']));
        $this->assertNull($this->service->verify($first['access_token']));
    }
}
