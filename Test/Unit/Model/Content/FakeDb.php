<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Content;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;

/**
 * A connection over in-memory rows per table: fetchOne/fetchCol/fetchAll return the rows of the select's table that
 * match its "field = ?" conditions (other conditions are ignored), so tests see which queries ran.
 */
trait FakeDb
{
    /** @var array<int, array{table: string, where: array}> */
    private array $queries = [];

    /**
     * @param array<string, array<int, array<string, mixed>>> $rows
     */
    private function fakeResource(array $rows): ResourceConnection
    {
        $state = new \SplObjectStorage();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(function () use ($state) {
            $select = $this->createMock(Select::class);
            $state[$select] = ['table' => '', 'where' => []];
            $select->method('from')->willReturnCallback(function ($name) use ($select, $state) {
                $state[$select] = ['table' => is_array($name) ? reset($name) : $name] + $state[$select];
                return $select;
            });
            $select->method('where')->willReturnCallback(function ($cond, $value = null) use ($select, $state) {
                if (preg_match('/^(\w+) = \?$/', $cond, $m)) {
                    $current = $state[$select];
                    $current['where'][$m[1]] = $value;
                    $state[$select] = $current;
                }
                return $select;
            });
            foreach (['join', 'limit', 'distinct'] as $method) {
                $select->method($method)->willReturnSelf();
            }
            return $select;
        });
        $connection->method('quoteInto')->willReturnCallback(fn($text, $value) => str_replace('?', "'" . $value . "'", $text));
        $find = function (Select $select) use ($state, $rows): array {
            $query = $state[$select];
            $this->queries[] = $query;
            return array_values(array_filter($rows[$query['table']] ?? [], function (array $row) use ($query) {
                foreach ($query['where'] as $field => $value) {
                    if (array_key_exists($field, $row) && (string)$row[$field] !== (string)$value) {
                        return false;
                    }
                }
                return true;
            }));
        };
        $connection->method('fetchAll')->willReturnCallback($find);
        $connection->method('fetchCol')->willReturnCallback(fn($select) => array_map(fn($row) => reset($row), $find($select)));
        $connection->method('fetchOne')->willReturnCallback(fn($select) => ($found = $find($select)) ? reset($found[0]) : false);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        return $resource;
    }
}
