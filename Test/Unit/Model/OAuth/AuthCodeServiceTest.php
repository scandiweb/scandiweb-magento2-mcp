<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\OAuth;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Clock;
use Scandiweb\Mcp\Model\OAuth\AuthCodeService;

class AuthCodeServiceTest extends TestCase
{
    public function testCodeCanBeConsumedOnlyOnce(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection->method('select')->willReturn($select);
        $connection->method('update')->willReturnOnConsecutiveCalls(1, 0);
        $connection->method('fetchRow')->willReturn(['client_id' => 'c1']);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturn(1000);

        $service = new AuthCodeService($resource, $clock);

        $this->assertSame(['client_id' => 'c1'], $service->consume('code'));
        $this->assertNull($service->consume('code'));
        $this->assertNull($service->consume(''));
    }

    public function testStoresOnlyTheHash(): void
    {
        $inserted = [];
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('insert')->willReturnCallback(function ($t, $row) use (&$inserted) {
            $inserted = $row;
            return 1;
        });
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturn(1000);

        $code = (new AuthCodeService($resource, $clock))->create('c1', 5, 'https://x.test/cb', 'mcp:read', 'ch');

        $this->assertSame(hash('sha256', $code), $inserted['code_hash']);
        $this->assertSame(1060, $inserted['expires_at']);
        $this->assertStringNotContainsString($code, json_encode($inserted));
    }
}
