<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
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

    private static function image(string $type): string
    {
        $im = imagecreatetruecolor(120, 80);
        for ($i = 0; $i < 120; $i++) {
            imageline($im, $i, 0, 119 - $i, 79, imagecolorallocate($im, $i * 2, 255 - $i * 2, ($i * 7) % 255));
        }
        ob_start();
        match ($type) {
            'jpg' => imagejpeg($im, null, 90),
            'png' => imagepng($im),
            'gif' => imagegif($im),
        };
        return (string)ob_get_clean();
    }

    /**
     * @dataProvider types
     */
    public function testCompleteImageAcceptedTruncatedAndCorruptRefused(string $type, string $mime): void
    {
        if (!function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('needs the GD extension');
        }
        $f = $this->fetcher();
        $f->body = self::image($type);
        $image = $f->fetch('https://cdn.example.com/a.' . $type);
        $this->assertSame([$mime, 120, 80], [$image['mime'], $image['width'], $image['height']]);

        $n = strlen($f->body);
        $whole = $f->body;
        $broken = [
            'truncated' => substr($whole, 0, (int)($n * 0.6)),
            'corrupt middle' => substr($whole, 0, (int)($n * 0.5)) . str_repeat("\x00\xFF\x13\x7A", (int)($n * 0.05)) . substr($whole, (int)($n * 0.7)),
        ];
        if ($type === 'gif') {
            unset($broken['corrupt middle']); // GD decodes damaged GIF pixel data without an error; only truncation is caught
        }
        foreach ($broken as $case => $bytes) {
            $f->body = $bytes;
            $this->assertNotFalse(@getimagesizefromstring($bytes), $case . ': header still looks valid');
            try {
                $f->fetch('https://cdn.example.com/a.' . $type);
                $this->fail($case . ' ' . $type . ' accepted');
            } catch (LocalizedException $e) {
                $this->assertStringContainsString('truncated or corrupt', $e->getMessage(), $case);
            }
        }
    }

    public static function types(): array
    {
        return ['jpg' => ['jpg', 'image/jpeg'], 'png' => ['png', 'image/png'], 'gif' => ['gif', 'image/gif']];
    }
}
