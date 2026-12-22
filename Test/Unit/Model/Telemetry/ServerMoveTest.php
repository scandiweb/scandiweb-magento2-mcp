<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Telemetry;

use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\FlagManager;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Telemetry\Registration;
use Scandiweb\Mcp\Model\Telemetry\Sender;
use Scandiweb\Mcp\Model\Telemetry\ServerMove;

class ServerMoveTest extends TestCase
{
    private const OLD = [ServerMove::ENDPOINT_PATH => 'https://old.example/ingest', Registration::KEY_PATH => 'encrypted-old'];
    private array $db;
    private mixed $flag;

    private function move(array|\Throwable $answer, ?string $endpoint = null, bool $enabled = true, string $lockedKey = ''): array
    {
        $this->db = self::OLD;
        $this->flag = ['key_hash' => 'x'];
        $config = $this->createMock(Config::class);
        $config->method('isTelemetryEnabled')->willReturn($enabled);
        $config->method('getTelemetryKey')->willReturn($lockedKey);
        $config->method('getTelemetryEndpoint')->willReturnCallback(fn() => $this->db[ServerMove::ENDPOINT_PATH] ?? 'https://default.example/ingest');
        $sender = $this->createMock(Sender::class);
        $sender->method('send')->willReturnCallback(static fn() => $answer instanceof \Throwable ? throw $answer : $answer);
        $writer = $this->createMock(WriterInterface::class);
        $writer->method('save')->willReturnCallback(function ($path, $value): void {
            $this->db[$path] = $value;
        });
        $writer->method('delete')->willReturnCallback(function ($path): void {
            unset($this->db[$path]);
        });
        $path = '';
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnCallback(function ($condition, $value) use ($select, &$path) {
            $path = $condition === 'path = ?' ? $value : $path;
            return $select;
        });
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->method('fetchOne')->willReturnCallback(function () use (&$path) {
            return $this->db[$path] ?? false;
        });
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $flags = $this->createMock(FlagManager::class);
        $flags->method('getFlagData')->willReturnCallback(fn() => $this->flag);
        $flags->method('deleteFlag')->willReturnCallback(function (): bool {
            $this->flag = null;
            return true;
        });
        $flags->method('saveFlag')->willReturnCallback(function ($code, $value): bool {
            $this->flag = $value;
            return true;
        });
        return (new ServerMove($config, $sender, $writer, $this->createMock(ReinitableConfigInterface::class), $resource, $flags))->move($endpoint);
    }

    public function testMovesToTheDefaultServerAndDropsTheOldKey(): void
    {
        $r = $this->move(['sent' => true]);
        $this->assertTrue($r['ok']);
        $this->assertSame('https://default.example/ingest', $r['endpoint']);
        $this->assertSame([], $this->db);
        $this->assertNull($this->flag);
    }

    public function testWaitingForApprovalCountsAsMoved(): void
    {
        $r = $this->move(['sent' => false, 'status' => 403, 'registered' => true], 'https://new.example/ingest');
        $this->assertTrue($r['ok']);
        $this->assertStringContainsString('approves', $r['message']);
        $this->assertSame('https://new.example/ingest', $this->db[ServerMove::ENDPOINT_PATH]);
    }

    /** @dataProvider failures */
    public function testFailurePutsEverythingBack(array|\Throwable $answer): void
    {
        $r = $this->move($answer, 'https://new.example/ingest');
        $this->assertFalse($r['ok']);
        $this->assertSame(self::OLD, $this->db);
        $this->assertSame(['key_hash' => 'x'], $this->flag);
    }

    public static function failures(): array
    {
        return ['unreachable' => [['sent' => false, 'error' => 'unreachable']], 'refused' => [['sent' => false, 'error' => 'registration refused', 'status' => 403]],
            'exception' => [new \RuntimeException('boom')]];
    }

    public function testLockedKeyAndSwitchedOffReportingChangeNothing(): void
    {
        $this->assertStringContainsString('env.php', $this->move(['sent' => true], null, true, 'locked')['message']);
        $this->assertSame(self::OLD, $this->db);
        $this->assertFalse($this->move(['sent' => true], null, false)['ok']);
        $this->assertSame(self::OLD, $this->db);
    }
}
