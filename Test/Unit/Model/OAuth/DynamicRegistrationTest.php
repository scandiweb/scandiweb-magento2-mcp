<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\OAuth;

use Magento\Framework\App\CacheInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\OAuth\ClientBook;
use Scandiweb\Mcp\Model\OAuth\DynamicRegistration;

class DynamicRegistrationTest extends TestCase
{
    private array $created = [];
    private array $cache = [];

    private function registration(): DynamicRegistration
    {
        $clients = $this->createMock(ClientBook::class);
        $clients->method('create')->willReturnCallback(function ($name, $uris, $scopes, $by, $id) {
            $this->created[] = compact('name', 'uris', 'scopes', 'by', 'id');
            return $id;
        });
        $clients->method('issueSecret')->willReturn('smcp-secret-x');
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn($k) => $this->cache[$k] ?? false);
        $cache->method('save')->willReturnCallback(function ($v, $k) {
            $this->cache[$k] = $v;
            return true;
        });
        return new DynamicRegistration($clients, $cache);
    }

    public function testDefaultMethodGetsASecretAndBothScopes(): void
    {
        $r = $this->registration()->register(['client_name' => 'Copilot Studio', 'redirect_uris' => ['https://global.consent.azure-apim.net/redirect']], '10.0.0.1');
        self::assertSame(201, $r['status']);
        self::assertStringStartsWith(DynamicRegistration::ID_PREFIX, $r['body']['client_id']);
        self::assertSame('client_secret_basic', $r['body']['token_endpoint_auth_method']);
        self::assertSame('smcp-secret-x', $r['body']['client_secret']);
        self::assertSame(0, $r['body']['client_secret_expires_at']);
        self::assertSame('Copilot Studio (self-registered)', $this->created[0]['name']);
        self::assertSame(['mcp:read', 'mcp:write'], $this->created[0]['scopes']);
        self::assertNull($this->created[0]['by']);
    }

    public function testPublicClientGetsNoSecret(): void
    {
        $r = $this->registration()->register(['redirect_uris' => ['http://localhost:9999/cb'], 'token_endpoint_auth_method' => 'none'], '10.0.0.1');
        self::assertSame(201, $r['status']);
        self::assertArrayNotHasKey('client_secret', $r['body']);
        self::assertSame('AI client', $r['body']['client_name']);
    }

    public function testBadMetadataIsRefusedAndNothingCreated(): void
    {
        $reg = $this->registration();
        self::assertSame('invalid_redirect_uri', $reg->register([], '1.1.1.1')['body']['error']);
        self::assertSame('invalid_redirect_uri', $reg->register(['redirect_uris' => 'https://x.example/cb'], '1.1.1.1')['body']['error']);
        self::assertSame('invalid_client_metadata', $reg->register(['redirect_uris' => ['https://x.example/cb'], 'token_endpoint_auth_method' => 'private_key_jwt'], '1.1.1.1')['body']['error']);
        self::assertSame('invalid_client_metadata', $reg->register(['redirect_uris' => ['https://x.example/cb'], 'grant_types' => ['client_credentials']], '1.1.1.1')['body']['error']);
        self::assertSame([], $this->created);
    }

    public function testTenRegistrationsPerHourPerAddress(): void
    {
        $reg = $this->registration();
        for ($i = 0; $i < 10; $i++) {
            self::assertSame(201, $reg->register(['redirect_uris' => ['https://x.example/cb']], '10.0.0.7')['status']);
        }
        self::assertSame(429, $reg->register(['redirect_uris' => ['https://x.example/cb']], '10.0.0.7')['status']);
        self::assertSame(201, $reg->register(['redirect_uris' => ['https://x.example/cb']], '10.0.0.8')['status']);
    }
}
