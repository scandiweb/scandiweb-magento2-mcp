<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Setup;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Setup\Patch\Data\LeaveTemporaryReportingServer as Patch;

class LeaveTemporaryReportingServerTest extends TestCase
{
    /** @dataProvider otherAddresses */
    public function testAnyOtherAddressStays(string|false $endpoint): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->method('fetchOne')->willReturn($endpoint);
        $db->expects($this->never())->method('delete');
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        (new Patch($resource))->apply();
    }

    public static function otherAddresses(): array
    {
        return ['nothing saved' => [false], 'empty' => [''], 'own server' => ['https://reports.example.com/ingest'], 'not a URL' => ['x']];
    }
}
