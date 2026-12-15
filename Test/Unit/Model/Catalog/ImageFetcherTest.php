<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Catalog;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\HTTP\Client\CurlFactory;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Catalog\ImageFetcher;
use Scandiweb\Mcp\Model\Config;

class FakeFetcher extends ImageFetcher
{
    public array $ips = ['93.184.216.34'];
    public string $body = '';
    public array $downloads = [];

    protected function resolve(string $host): array
    {
        return $this->ips;
    }

    protected function download(string $url, string $host, string $ip): string
    {
        $this->downloads[] = [$host, $ip];
        return $this->body;
    }
}

class ImageFetcherTest extends TestCase
{
    private function fetcher(array $hosts = ['cdn.example.com']): FakeFetcher
    {
        $config = $this->createMock(Config::class);
        $config->method('getImageHosts')->willReturn($hosts);
        return new FakeFetcher($config, $this->createMock(CurlFactory::class));
    }

    /**
     * @dataProvider refused
     */
    public function testRefusedUrls(string $url, string $message, array $ips = ['93.184.216.34']): void
    {
        $f = $this->fetcher();
        $f->ips = $ips;
        try {
            $f->check($url);
            $this->fail('accepted ' . $url);
        } catch (LocalizedException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public static function refused(): array
    {
        return [
            'http' => ['http://cdn.example.com/a.png', 'https://'],
            'file' => ['file:///etc/passwd', 'https://'],
            'other host' => ['https://evil.test/a.png', 'not on the image host allowlist'],
            'lookalike host' => ['https://cdn.example.com.evil.test/a.png', 'not on the image host allowlist'],
            'port' => ['https://cdn.example.com:8443/a.png', 'port'],
            'userinfo' => ['https://u:p@cdn.example.com/a.png', 'user'],
            'private ip' => ['https://cdn.example.com/a.png', 'private or reserved', ['10.0.0.5']],
            'loopback' => ['https://cdn.example.com/a.png', 'private or reserved', ['127.0.0.1']],
            'metadata' => ['https://cdn.example.com/a.png', 'private or reserved', ['169.254.169.254']],
            'one of many private' => ['https://cdn.example.com/a.png', 'private or reserved', ['93.184.216.34', '192.168.1.2']],
            'ipv6 loopback' => ['https://cdn.example.com/a.png', 'private or reserved', ['::1']],
            'no dns' => ['https://cdn.example.com/a.png', 'does not resolve', []],
        ];
    }

    public function testOffWithoutAllowlist(): void
    {
        $this->expectExceptionMessage('is off on this store');
        $this->fetcher([])->check('https://cdn.example.com/a.png');
    }

    public function testSubdomainAllowedAndConnectionPinnedToCheckedAddress(): void
    {
        $f = $this->fetcher(['example.com']);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $f->body = $png;
        $image = $f->fetch('https://img.example.com/a.png');
        $this->assertSame([['img.example.com', '93.184.216.34']], $f->downloads);
        $this->assertSame('image/png', $image['mime']);
        $this->assertSame(hash('sha256', $png), $image['sha256']);
    }

    public function testNonImageRefused(): void
    {
        $f = $this->fetcher();
        $f->body = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $this->expectExceptionMessage('JPG, PNG or GIF');
        $f->fetch('https://cdn.example.com/a.svg');
    }

    public function testImageWithValidHeaderButBrokenDataIsRefused(): void
    {
        if (!function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('needs the GD extension');
        }
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $idat = strpos($png, 'IDAT') + 4;
        $f = $this->fetcher();
        $f->body = substr($png, 0, $idat) . str_repeat("\xff", 13) . substr($png, $idat + 13);
        $this->assertNotFalse(getimagesizefromstring($f->body), 'the header alone still looks fine');
        $this->expectExceptionMessage('damaged');
        $f->fetch('https://cdn.example.com/a.png');
    }
}
