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
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Content\SnowdogMenu;
use Scandiweb\Mcp\Model\Content\SnowdogNodeContent;
use Scandiweb\Mcp\Model\Content\SnowdogTree;

class SnowdogTreeTest extends TestCase
{
    private function tree(): SnowdogTree
    {
        $columns = ['node_id', 'menu_id', 'type', 'content', 'classes', 'parent_id', 'position', 'level', 'title', 'target', 'is_active', 'creation_time', 'update_time'];
        $connection = $this->createMock(Mysql::class);
        $connection->method('describeTable')->willReturn(array_fill_keys($columns, []));
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $content = $this->createMock(SnowdogNodeContent::class);
        $content->method('normalise')->willReturnCallback(static fn($type, $value) => $value);
        return new SnowdogTree($resource, $this->createMock(SnowdogMenu::class), $content);
    }

    /** 1 > (2, 3), 4 */
    private function rows(): array
    {
        $rows = [];
        foreach ([[1, null, 0, 0], [4, null, 0, 1], [2, 1, 1, 0], [3, 1, 1, 1]] as [$id, $parent, $level, $position]) {
            $rows[$id] = ['node_id' => (string)$id, 'menu_id' => '1', 'type' => 'custom_url', 'content' => '/' . $id, 'classes' => null, 'parent_id' => $parent === null ? null : (string)$parent,
                'position' => (string)$position, 'level' => (string)$level, 'title' => 'N' . $id, 'target' => '0', 'is_active' => '1', 'creation_time' => 'a', 'update_time' => 'a', 'customer_groups' => [1]];
        }
        return $rows;
    }

    public function testSameTreeChangesNothing(): void
    {
        $this->assertSame(['create' => [], 'update' => [], 'delete' => []], $this->tree()->plan($this->rows(), [['node_id' => 1], ['node_id' => 4]], false));
    }

    public function testEditMoveCreateAndDelete(): void
    {
        $plan = $this->tree()->plan($this->rows(), [
            ['node_id' => 4, 'title' => 'Four', 'children' => [['node_id' => 3], ['type' => 'custom_url', 'title' => 'New', 'content' => '/new']]],
            ['node_id' => 1, 'children' => []],
        ], true);
        $this->assertSame([2], $plan['delete']);
        $this->assertSame('Four', $plan['update'][4]['title']);
        $this->assertSame(['parent_id' => 4, 'position' => '0'], $plan['update'][3]);
        $this->assertSame([4, '1', 'New'], [$plan['create']['new1']['parent_id'], $plan['create']['new1']['level'], $plan['create']['new1']['title']]);
    }

    public function testNothingIsDeletedUnasked(): void
    {
        $this->expectExceptionMessage('#4 "N4"');
        $this->tree()->plan($this->rows(), [['node_id' => 1]], false);
    }

    /** @return array<int, array{0: array}> */
    public function badItems(): array
    {
        return [[[['node_id' => 9]]], [[['node_id' => 1], ['node_id' => 1]]], [[['node_id' => 1, 'position' => 3]]], [[['type' => 'custom_url']]], [[['type' => 'x', 'title' => 'x']]], [[['node_id' => 1, 'is_active' => 'yes']]]];
    }

    /** @dataProvider badItems */
    public function testBadItemsAreRefused(array $items): void
    {
        $this->expectException(LocalizedException::class);
        $this->tree()->plan($this->rows(), $items, true);
    }

    public function testCopyLeavesOrphansOutAndFingerprintIgnoresTimes(): void
    {
        $rows = $this->rows();
        $rows[7] = ['parent_id' => '99'] + $rows[2];
        $copy = SnowdogTree::copyPlan($rows)['create'];
        $this->assertSame(['new1', 'new2', 'new3', 'new4'], array_keys($copy));
        $this->assertSame(['new1', [1]], [$copy['new3']['parent_id'], $copy['new3']['customer_groups']]);
        $same = $rows;
        $same[2]['update_time'] = 'later';
        $this->assertSame(SnowdogTree::fingerprint($rows), SnowdogTree::fingerprint(array_reverse($same, true)));
        $same[2]['title'] = 'other';
        $this->assertNotSame(SnowdogTree::fingerprint($rows), SnowdogTree::fingerprint($same));
    }
}
