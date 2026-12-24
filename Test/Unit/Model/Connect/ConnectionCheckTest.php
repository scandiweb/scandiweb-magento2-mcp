<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Connect;

use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Connect\ConnectionCheck;
use Scandiweb\Mcp\Model\OAuth\Urls;

class ConnectionCheckTest extends TestCase
{
    private const STORE = 'https://shop.example.com';
    private const GATE = '<form><p>Enter using password:</p><input class="x" type="password" name="p"></form>';

    /** @dataProvider answers */
    public function testNamesTheCause(string $expected, string $kind, int $status, array $headers, string $body): void
    {
        self::assertSame($expected, ConnectionCheck::judge($kind, self::STORE, $status, $headers, $body)[0]);
    }

    public static function answers(): array
    {
        $challenge = 'Bearer resource_metadata="https://shop.example.com/.well-known/oauth-protected-resource"';
        return [
            'metadata' => ['ok', 'metadata', 200, [], '{"resource":"https://shop.example.com/rest/V1/mcp"}'],
            'metadata of another store' => ['mismatch', 'metadata', 200, [], '{"resource":"https://old.example.com/rest/V1/mcp"}'],
            'server metadata' => ['ok', 'server_metadata', 200, [], '{"issuer":"https://shop.example.com"}'],
            'authorize' => ['ok', 'authorize', 400, [], '<title>Authorization error</title>'],
            'token' => ['ok', 'token', 401, [], '{"error":"invalid_client"}'],
            'register' => ['ok', 'register', 400, [], '{"error":"invalid_client_metadata"}'],
            'mcp' => ['ok', 'mcp', 401, ['Www-Authenticate' => $challenge . ', error="invalid_token"'], '{}'],
            'mcp without the header' => ['header', 'mcp', 401, ['WWW-Authenticate' => $challenge], '{}'],
            'hosting password page' => ['password', 'token', 401, [], self::GATE],
            'basic auth' => ['password', 'metadata', 401, ['www-authenticate' => 'Basic realm="x"'], ''],
            'cloudflare challenge' => ['challenge', 'token', 403, ['cf-mitigated' => 'challenge'], '<title>Just a moment...</title>'],
            'firewall' => ['refused', 'token', 403, [], '<h1>Forbidden</h1>'],
            'geo redirect' => ['redirect', 'authorize', 302, ['Location' => '/uk/'], ''],
            'static well-known' => ['static', 'metadata', 404, [], '<h1>404</h1>'],
            'maintenance' => ['server', 'token', 503, [], ''],
            'storefront page' => ['other', 'token', 200, [], '<html>Shop</html>'],
        ];
    }

    public function testOneMessagePerCauseNamesTheFolderToOpen(): void
    {
        $results = [['path' => '/.well-known/oauth-protected-resource', 'cause' => 'ok', 'detail' => '']];
        foreach (['authorize', 'token', 'register'] as $p) {
            $results[] = ['path' => '/scandiweb_mcp/oauth/' . $p, 'cause' => 'password', 'detail' => ''];
        }
        $messages = ConnectionCheck::messages($results, self::STORE);
        self::assertCount(1, $messages);
        self::assertFalse($messages[0]['ok']);
        self::assertStringContainsString('open /scandiweb_mcp/ without it', $messages[0]['text']);
    }

    public function testSuccessSaysWhatItCannotSeeAndLocalAddressIsAProblem(): void
    {
        $ok = [['path' => '/rest/V1/mcp', 'cause' => 'ok', 'detail' => '']];
        $messages = ConnectionCheck::messages($ok, self::STORE);
        self::assertTrue($messages[0]['ok']);
        self::assertStringContainsString('own server', $messages[0]['text']);
        foreach (['http://localhost:8245', 'http://shop.local', 'https://10.0.0.5'] as $local) {
            self::assertFalse(ConnectionCheck::messages($ok, $local)[0]['ok'], $local);
        }
    }

    public function testStopsAfterTheFirstUnreachableAddress(): void
    {
        $curl = $this->createMock(Curl::class);
        $curl->expects(self::once())->method('get')->willThrowException(new \Exception('timed out'));
        $factory = $this->getMockBuilder(CurlFactory::class)->disableOriginalConstructor()->onlyMethods(['create'])->getMock();
        $factory->method('create')->willReturn($curl);
        $urls = $this->createMock(Urls::class);
        $urls->method('getIssuer')->willReturn(self::STORE);
        $urls->method('getProtectedResourceMetadataUrl')->willReturn(self::STORE . '/.well-known/oauth-protected-resource');
        $results = (new ConnectionCheck($urls, $this->createMock(Config::class), $factory))->run();
        self::assertSame([['path' => '/.well-known/oauth-protected-resource', 'cause' => 'unreachable', 'detail' => 'timed out']], $results);
    }
}
