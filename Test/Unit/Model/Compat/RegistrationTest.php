<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Compat;

use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\FlagManager;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Scandiweb\Mcp\Model\Compat\ModuleVersion;
use Scandiweb\Mcp\Model\Telemetry\Registration;
use Scandiweb\Mcp\Model\Telemetry\ReplySignature;

class RegistrationTest extends TestCase
{
    private array $flags = [];
    private array $saved = [];
    private ?string $sentBody = null;
    private array $sentHeaders = [];

    /** @param callable(string $key): array{0:int,1:string,2:array} $reply status, body, headers for the request key */
    private function registration(?callable $reply = null): Registration
    {
        $curl = $this->createMock(Curl::class);
        $curl->method('setHeaders')->willReturnCallback(function ($h) {
            $this->sentHeaders = $h;
        });
        $curl->method('post')->willReturnCallback(function ($url, $body) {
            $this->sentBody = $body;
        });
        $key = fn() => json_decode((string)$this->sentBody, true)['register']['key'];
        $curl->method('getStatus')->willReturnCallback(fn() => $reply ? $reply($key())[0] : 201);
        $curl->method('getBody')->willReturnCallback(fn() => $reply ? $reply($key())[1] : '{"ok":true,"registered":true}');
        $curl->method('getHeaders')->willReturnCallback(fn() => $reply ? $reply($key())[2]
            : ['X-Scandiweb-Signature' => ReplySignature::sign('{"ok":true,"registered":true}', $key())]);
        $factory = $this->createMock(CurlFactory::class);
        $factory->method('create')->willReturn($curl);

        $writer = $this->createMock(WriterInterface::class);
        $writer->method('save')->willReturnCallback(function ($path, $value) {
            $this->saved[$path] = $value;
        });
        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('encrypt')->willReturnCallback(fn($v) => 'enc:' . $v);
        $flags = $this->createMock(FlagManager::class);
        $flags->method('getFlagData')->willReturnCallback(fn($c) => $this->flags[$c] ?? null);
        $flags->method('saveFlag')->willReturnCallback(function ($c, $v) {
            $this->flags[$c] = $v;
            return true;
        });
        $meta = $this->createMock(ProductMetadataInterface::class);
        $meta->method('getEdition')->willReturn('Community');
        $meta->method('getVersion')->willReturn('2.4.7');
        $version = $this->createPartialMock(ModuleVersion::class, ['installed']);
        $version->method('installed')->willReturn('2.0.0');

        return new Registration(
            $factory, $writer, $encryptor, $this->createMock(ReinitableConfigInterface::class),
            $flags, $meta, $version, new NullLogger()
        );
    }

    public function testRegistersAndSavesKeyEncryptedOnlyAfterSignedReply(): void
    {
        $r = $this->registration();
        self::assertTrue($r->needed('', 'https://shop.example/'));
        $result = $r->register('https://reports.example/ingest', 'https://shop.example/');

        $body = json_decode((string)$this->sentBody, true);
        self::assertSame('https://shop.example/', $body['register']['base_url']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $result['key']);
        self::assertSame($body['register']['key'], $result['key']);
        self::assertSame('1', $this->sentHeaders[Registration::HEADER]);
        self::assertSame(ReplySignature::sign((string)$this->sentBody, $result['key']), $this->sentHeaders['X-Scandiweb-Signature']);
        self::assertSame('enc:' . $result['key'], $this->saved['scandiweb_mcp/telemetry/key']);
        self::assertFalse($r->needed($result['key'], 'https://shop.example/'));
    }

    public function testCopiedDatabaseOnAnotherBaseUrlRegistersAgain(): void
    {
        $r = $this->registration();
        $key = $r->register('https://reports.example/ingest', 'https://shop.example/')['key'];
        self::assertTrue($r->needed($key, 'https://staging.shop.example/'));
    }

    public function testKeyTypedByAdminIsNeverReplaced(): void
    {
        $r = $this->registration();
        $r->register('https://reports.example/ingest', 'https://shop.example/');
        self::assertFalse($r->needed(str_repeat('a', 64), 'https://staging.shop.example/'));
        self::assertFalse($r->needed(str_repeat('b', 64), 'https://shop.example/'));
    }

    public function testUnsignedOrRefusedReplySavesNothing(): void
    {
        $unsigned = $this->registration(fn($k) => [201, '{"ok":true,"registered":true}', []]);
        self::assertSame('registration reply not signed', $unsigned->register('https://r.example/ingest', 'https://s.example/')['error']);
        $refused = $this->registration(fn($k) => [429, '{"ok":false}', []]);
        self::assertSame(429, $refused->register('https://r.example/ingest', 'https://s.example/')['status']);
        self::assertSame([], $this->saved);
        self::assertArrayNotHasKey('scandiweb_mcp_telemetry_registered_for', $this->flags);
    }
}
