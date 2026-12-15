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
use Scandiweb\Mcp\Setup\Patch\Data\AdoptRenamedSettingsAndPermissions as Patch;

class AdoptRenamedSettingsAndPermissionsTest extends TestCase
{
    public function testMovesValuesAndGrantsButKeepsValuesAlreadyOnNewPath(): void
    {
        $config = [
            ['config_id' => 1, 'path' => 'scandiweb_mcp/general/enabled', 'scope' => 'default', 'scope_id' => 0],
            ['config_id' => 2, 'path' => 'scandiweb_mcp/rate_limit/per_minute', 'scope' => 'default', 'scope_id' => 0],
            ['config_id' => 3, 'path' => 'scandiweb_mcp/throttle/calls_per_minute', 'scope' => 'default', 'scope_id' => 0],
        ];
        $updates = [];
        $deletes = [];

        $wheres = [];
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnCallback(function ($cond, $value) use (&$wheres, $select) {
            $wheres[$cond] = $value;
            return $select;
        });
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturnCallback(function () use (&$wheres, $select) {
            $wheres = [];
            return $select;
        });
        $db->method('fetchAll')->willReturnCallback(function () use (&$wheres, $config) {
            return array_values(array_filter($config, fn($r) => $r['path'] === $wheres['path = ?']));
        });
        $db->method('fetchOne')->willReturnCallback(function () use (&$wheres, $config) {
            foreach ($config as $r) {
                if ($r['path'] === $wheres['path = ?'] && $r['scope'] === $wheres['scope = ?']) {
                    return $r['config_id'];
                }
            }
            return false;
        });
        $db->method('fetchCol')->willReturn([]);
        $db->method('update')->willReturnCallback(function ($table, $bind, $where) use (&$updates) {
            $updates[] = [$table, $bind, $where];
            return 1;
        });
        $db->method('delete')->willReturnCallback(function ($table, $where) use (&$deletes) {
            $deletes[] = [$table, $where];
            return 1;
        });
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);

        (new Patch($resource))->apply();

        $this->assertContains(['core_config_data', ['path' => 'scandiweb_mcp/endpoint/active'], ['config_id = ?' => 1]], $updates);
        $this->assertContains(['core_config_data', ['config_id = ?' => 2]], $deletes, 'value already on the new path wins');
        $this->assertContains(['authorization_rule', ['resource_id' => 'Scandiweb_Mcp::connector'], ['resource_id = ?' => 'Scandiweb_Mcp::mcp']], $updates);
        $this->assertContains(['authorization_rule', ['resource_id' => 'Scandiweb_Mcp::call_log'], ['resource_id = ?' => 'Scandiweb_Mcp::audit']], $updates);
        $this->assertCount(4, $updates, 'one config row moved, three ACL ids renamed');
    }
}
