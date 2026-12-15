<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Cron\CleanupExpired;
use Scandiweb\Mcp\Model\Clock;
use Scandiweb\Mcp\Model\Config;

class CleanupExpiredTest extends TestCase
{
    public function testExpiresPendingAndFailsChangesStuckMidWay(): void
    {
        $updates = [];
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('update')->willReturnCallback(function ($table, $data, $where) use (&$updates) {
            $updates[] = [$table, $data, $where];
            return 1;
        });
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturn(1_800_000_000);
        (new CleanupExpired($resource, $this->createMock(Config::class), $clock))->execute();

        $this->assertSame(['scandiweb_mcp_change', ['status' => 'expired'], ['status = ?' => 'pending', 'expires_at < ?' => 1_800_000_000]], $updates[0]);
        $hourAgo = gmdate('Y-m-d H:i:s', 1_800_000_000 - 3600);
        foreach (['applying' => 1, 'reverting' => 2] as $status => $i) {
            $this->assertSame('failed', $updates[$i][1]['status']);
            $this->assertStringContainsString('check the values in the admin', $updates[$i][1]['error']);
            $this->assertSame(['status = ?' => $status, 'updated_at < ?' => $hourAgo], $updates[$i][2]);
        }
    }
}
