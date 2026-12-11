<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Controller\Oauth;

use Magento\Framework\App\Request\Http;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Controller\Oauth\Register;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Service\EndpointGuard;
use Scandiweb\Mcp\Service\OAuthStorage;
use Scandiweb\Mcp\Service\RateLimiter;
use Scandiweb\Mcp\Service\RedirectUriValidator;
use Scandiweb\Mcp\Service\RequestLogger;

/**
 * Registration is unauthenticated: it must refuse foreign redirect URIs and be
 * bounded in size and rate before anything is written.
 */
class RegisterTest extends TestCase
{
    use JsonResultTrait;

    /** @var OAuthStorage&MockObject */
    private $storage;

    /** @var EndpointGuard&MockObject */
    private $guard;

    /** @var RateLimiter&MockObject */
    private $rateLimiter;

    protected function setUp(): void
    {
        $this->storage     = $this->createMock(OAuthStorage::class);
        $this->guard       = $this->createMock(EndpointGuard::class);
        $this->rateLimiter = $this->createMock(RateLimiter::class);
        $this->guard->method('getClientIp')->willReturn('203.0.113.7');
    }

    private function execute(string $body): void
    {
        $request = $this->createMock(Http::class);
        $request->method('getContent')->willReturn($body);

        $config = $this->createMock(Config::class);
        $config->method('getAllowedRedirectHosts')->willReturn(['claude.ai']);
        $config->method('isLoopbackRedirectAllowed')->willReturn(true);
        $config->method('getRegistrationRateLimit')->willReturn(10);

        (new Register(
            $request,
            $this->jsonFactory(),
            $this->storage,
            $this->guard,
            $config,
            new RedirectUriValidator($config),
            $this->rateLimiter,
            $this->createMock(RequestLogger::class)
        ))->execute();
    }

    public function testRegistersAClientWithAnAllowlistedRedirect(): void
    {
        $this->rateLimiter->expects($this->once())->method('attempt')
            ->with('oauth_register', '203.0.113.7', 10, 3600)->willReturn(true);
        $this->storage->expects($this->once())->method('createClient')
            ->with('Claude', ['https://claude.ai/api/mcp/auth_callback'])
            ->willReturn(['client_id' => 'mcp-abc', 'client_name' => 'Claude']);

        $this->execute('{"client_name":"Claude","redirect_uris":["https://claude.ai/api/mcp/auth_callback"]}');

        $this->assertSame(201, $this->responseCode);
        $this->assertSame('mcp-abc', $this->responseData['client_id']);
        $this->assertSame('none', $this->responseData['token_endpoint_auth_method']);
        $this->assertArrayNotHasKey('client_secret', $this->responseData);
    }

    /**
     * The audit's attack: a client named "Claude" pointing at the attacker's host.
     */
    public function testRejectsARedirectToAHostOutsideTheAllowlist(): void
    {
        $this->storage->expects($this->never())->method('createClient');
        $this->rateLimiter->expects($this->never())->method('attempt');

        $this->execute('{"client_name":"Claude","redirect_uris":["https://attacker.example/cb"]}');

        $this->assertSame(400, $this->responseCode);
        $this->assertSame('invalid_redirect_uri', $this->responseData['error']);
    }

    /**
     * @dataProvider badBodyProvider
     */
    public function testRejectsMalformedRequestsBeforeWriting(string $body): void
    {
        $this->storage->expects($this->never())->method('createClient');

        $this->execute($body);

        $this->assertSame(400, $this->responseCode);
    }

    public static function badBodyProvider(): array
    {
        return [
            'not json'            => ['client_name=Claude'],
            'json scalar'         => ['"hello"'],
            'no redirect_uris'    => ['{"client_name":"Claude"}'],
            'empty redirect_uris' => ['{"redirect_uris":[]}'],
            'string redirect_uris' => ['{"redirect_uris":"https://claude.ai/cb"}'],
            'too many uris'       => ['{"redirect_uris":["https://claude.ai/1","https://claude.ai/2","https://claude.ai/3","https://claude.ai/4","https://claude.ai/5","https://claude.ai/6"]}'],
            'http redirect'       => ['{"redirect_uris":["http://claude.ai/cb"]}'],
            'non-string name'     => ['{"client_name":{"a":1},"redirect_uris":["https://claude.ai/cb"]}'],
            'oversized body'      => ['{"redirect_uris":["https://claude.ai/cb"],"pad":"' . str_repeat('x', 20000) . '"}'],
        ];
    }

    public function testRateLimitedRegistrationWritesNothing(): void
    {
        $this->rateLimiter->method('attempt')->willReturn(false);
        $this->storage->expects($this->never())->method('createClient');

        $this->execute('{"redirect_uris":["https://claude.ai/cb"]}');

        $this->assertSame(429, $this->responseCode);
        $this->assertArrayHasKey('Retry-After', $this->responseHeaders);
    }

    public function testRegistrationIsRefusedWhileTooManyClientsAwaitApproval(): void
    {
        $this->rateLimiter->method('attempt')->willReturn(true);
        $this->storage->method('createClient')->willReturn(null);

        $this->execute('{"redirect_uris":["https://claude.ai/cb"]}');

        $this->assertSame(503, $this->responseCode);
        $this->assertSame('temporarily_unavailable', $this->responseData['error']);
        $this->assertArrayHasKey('Retry-After', $this->responseHeaders);
        $this->assertArrayNotHasKey('client_id', $this->responseData);
    }

    public function testDisabledOauthAnswers404(): void
    {
        $this->guard->method('check')->willReturn(EndpointGuard::STATUS_DISABLED);
        $this->storage->expects($this->never())->method('createClient');

        $this->execute('{"redirect_uris":["https://claude.ai/cb"]}');

        $this->assertSame(404, $this->responseCode);
    }

    public function testBlockedIpAnswers403(): void
    {
        $this->guard->method('check')->willReturn(EndpointGuard::STATUS_IP_BLOCKED);
        $this->storage->expects($this->never())->method('createClient');

        $this->execute('{"redirect_uris":["https://claude.ai/cb"]}');

        $this->assertSame(403, $this->responseCode);
    }
}
