<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Server;

use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\Webapi\Rest\Request;
use Magento\Framework\Webapi\Rest\Response;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\OAuth\Urls;
use Scandiweb\Mcp\Model\RateLimiter;
use Scandiweb\Mcp\Model\Server\JsonRpcHandler;
use Scandiweb\Mcp\Model\Server\OriginGuard;
use Scandiweb\Mcp\Model\Server\RequestProcessor;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;

class RequestProcessorTest extends TestCase
{
    private int $status = 0;
    private array $headers = [];
    private string $body = '';
    private bool $disabledByPolicy = false;

    private function processor(bool $enabled = true, ?array $identity = ['token_id' => 1], int $wait = 0, bool $originOk = true): RequestProcessor
    {
        $response = $this->createMock(Response::class);
        $response->method('setHttpResponseCode')->willReturnCallback(function ($c) use ($response) {
            $this->status = $c;
            return $response;
        });
        $response->method('setHeader')->willReturnCallback(function ($n, $v) use ($response) {
            $this->headers[$n] = $v;
            return $response;
        });
        $response->method('setBody')->willReturnCallback(function ($b) use ($response) {
            $this->body = $b;
            return $response;
        });
        $config = $this->createMock(Config::class);
        $config->method('isServerEnabled')->willReturn($enabled);
        $origin = $this->createMock(OriginGuard::class);
        $origin->method('permits')->willReturn($originOk);
        $ctx = $this->createMock(McpTokenUserContext::class);
        $ctx->method('getIdentity')->willReturn($identity);
        $limiter = $this->createMock(RateLimiter::class);
        $limiter->method('hit')->willReturn($wait);
        $handler = $this->createMock(JsonRpcHandler::class);
        $handler->method('handle')->willReturn(['jsonrpc' => '2.0', 'id' => 1, 'result' => []]);
        $urls = $this->createMock(Urls::class);
        $urls->method('getProtectedResourceMetadataUrl')->willReturn('https://shop.test/.well-known/oauth-protected-resource');
        $policy = $this->createMock(\Scandiweb\Mcp\Model\Telemetry\Policy::class);
        $policy->method('isDisabled')->willReturn($this->disabledByPolicy);
        $policy->method('message')->willReturn('Paused by scandiweb.');
        return new RequestProcessor($response, $config, $origin, $ctx, $limiter, $handler, $urls, $this->createMock(RemoteAddress::class), $policy);
    }

    private function request(string $path = '/V1/mcp', bool $post = true, string $body = '{"jsonrpc":"2.0","id":1,"method":"ping"}', string $auth = ''): Request
    {
        $request = $this->createMock(Request::class);
        $request->method('getPathInfo')->willReturn($path);
        $request->method('isPost')->willReturn($post);
        $request->method('getContent')->willReturn($body);
        $request->method('getHeader')->willReturnCallback(fn($h) => $h === 'Authorization' ? $auth : false);
        return $request;
    }

    public function testCanProcessOnlyMcpPath(): void
    {
        $this->assertTrue($this->processor()->canProcess($this->request('/V1/mcp')));
        $this->assertFalse($this->processor()->canProcess($this->request('/V1/products')));
        $this->assertFalse($this->processor()->canProcess($this->request('/V1/mcpx')));
    }

    public function testDisabledIs404(): void
    {
        $this->processor(false)->process($this->request());
        $this->assertSame(404, $this->status);
    }

    public function testGetIs405(): void
    {
        $this->processor()->process($this->request(post: false));
        $this->assertSame(405, $this->status);
        $this->assertSame('POST', $this->headers['Allow']);
    }

    public function testBadOriginIs403(): void
    {
        $this->processor(originOk: false)->process($this->request());
        $this->assertSame(403, $this->status);
    }

    public function testNoTokenIs401WithResourceMetadata(): void
    {
        $this->processor(identity: null)->process($this->request());
        $this->assertSame(401, $this->status);
        $this->assertStringContainsString('resource_metadata="https://shop.test/.well-known/oauth-protected-resource"', $this->headers['WWW-Authenticate']);
        $this->assertStringNotContainsString('invalid_token', $this->headers['WWW-Authenticate']);
    }

    public function testBadTokenSaysInvalidToken(): void
    {
        $this->processor(identity: null)->process($this->request(auth: 'Bearer smcp_x'));
        $this->assertStringContainsString('error="invalid_token"', $this->headers['WWW-Authenticate']);
    }

    public function testRateLimitedIs429(): void
    {
        $this->processor(wait: 12)->process($this->request());
        $this->assertSame(429, $this->status);
        $this->assertSame('12', $this->headers['Retry-After']);
    }

    public function testMalformedJsonIsParseError(): void
    {
        $this->processor()->process($this->request(body: '{nope'));
        $this->assertSame(400, $this->status);
        $this->assertStringContainsString('-32700', $this->body);
    }

    public function testRemoteKillSwitchIs503(): void
    {
        $this->disabledByPolicy = true;
        $this->processor()->process($this->request());
        $this->assertSame(503, $this->status);
        $this->assertStringContainsString('Paused by scandiweb.', $this->body);
    }

    public function testValidMessageIs200(): void
    {
        $this->processor()->process($this->request());
        $this->assertSame(200, $this->status);
        $this->assertSame('application/json', $this->headers['Content-Type']);
    }
}
