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
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\OAuth\CimdResolver;
use Scandiweb\Mcp\Model\OAuth\RedirectMatcher;

class CimdResolverTest extends TestCase
{
    private int $fetches = 0;

    private function resolver(bool $enabled, string $body, int $status = 200): CimdResolver
    {
        $config = $this->createMock(Config::class);
        $config->method('isCimdEnabled')->willReturn($enabled);
        $config->method('getCimdHosts')->willReturn(['claude.ai']);
        $curl = $this->createMock(Curl::class);
        $curl->method('get')->willReturnCallback(function () {
            $this->fetches++;
        });
        $curl->method('getBody')->willReturn($body);
        $curl->method('getStatus')->willReturn($status);
        $factory = $this->createMock(CurlFactory::class);
        $factory->method('create')->willReturn($curl);
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturn(false);
        return new CimdResolver($config, $factory, $cache, new RedirectMatcher(), $this->createMock(LoggerInterface::class));
    }

    private const URL = 'https://claude.ai/oauth/mcp-client.json';

    public function testValidDocument(): void
    {
        $doc = json_encode(['client_id' => self::URL, 'client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback', 'http://evil.test/cb']]);
        $client = $this->resolver(true, $doc)->fetch(self::URL);
        $this->assertSame(['name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']], $client, 'non-https redirect dropped');
    }

    public function testOffByDefault(): void
    {
        $this->assertNull($this->resolver(false, '{}')->fetch(self::URL));
        $this->assertSame(0, $this->fetches);
    }

    public function testForeignHostNeverFetched(): void
    {
        $r = $this->resolver(true, '{}');
        foreach (['https://evil.test/c.json', 'https://claude.ai.evil.test/c.json', 'http://claude.ai/c.json', 'https://claude.ai:8443/c.json', 'https://user@claude.ai/c.json'] as $url) {
            $this->assertNull($r->fetch($url), $url);
        }
        $this->assertSame(0, $this->fetches);
    }

    public function testClientIdMustMatchUrl(): void
    {
        $doc = json_encode(['client_id' => 'https://claude.ai/other.json', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]);
        $this->assertNull($this->resolver(true, $doc)->fetch(self::URL));
    }

    public function testLocalIdIsShortAndStable(): void
    {
        $this->assertSame(CimdResolver::localId(self::URL), CimdResolver::localId(self::URL));
        $this->assertLessThanOrEqual(64, strlen(CimdResolver::localId(self::URL)));
    }
}
