<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Content;

use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\Target\SnowdogActionTarget;
use Scandiweb\Mcp\Model\Content\SnowdogMenu;
use Scandiweb\Mcp\Model\Content\SnowdogNodeContent;
use Scandiweb\Mcp\Model\Content\SnowdogTree;

class FakeNodeRepository
{
    public array $saved = [];
    public array $deleted = [];
    public ?\Closure $onSave = null;
    private int $next = 100;

    public function save(DataObject $node): DataObject
    {
        if (!$node->getId()) {
            $node->setId($this->next++);
        }
        $this->saved[] = $node;
        if ($this->onSave) {
            ($this->onSave)($node);
        }
        return $node;
    }

    public function delete(DataObject $node): bool
    {
        $this->deleted[] = (int)$node->getId();
        return true;
    }
}

class SnowdogActionTargetTest extends TestCase
{
    /** @var array<int, DataObject> */
    private array $nodes = [];
    private FakeNodeRepository $repo;
    private array $restored = [];

    private function target(): SnowdogActionTarget
    {
        $this->repo = new FakeNodeRepository();
        $this->repo->onSave = function (DataObject $n): void {
            $this->nodes[(int)$n->getId()] = $n;
        };
        $s = $this->createMock(SnowdogMenu::class);
        $s->method('menu')->willReturn(new DataObject(['id' => 1, 'title' => 'Main', 'identifier' => 'main']));
        $s->method('nodes')->willReturnCallback(fn() => array_values($this->nodes));
        $s->method('node')->willReturnCallback(fn($id) => $this->nodes[$id] ?? throw new LocalizedException(__('No node %1', $id)));
        $s->method('descendants')->willReturnCallback(fn($menu, $id) => array_keys(array_filter($this->nodes, fn($n) => (int)$n->getParentId() === $id)));
        $s->method('nodeRepository')->willReturnCallback(fn() => $this->repo);
        $s->method('newNode')->willReturnCallback(fn() => new DataObject());
        $s->method('saveNode')->willReturnCallback(fn($node) => $this->repo->save($node));
        $tree = $this->createMock(SnowdogTree::class);
        $tree->method('rows')->willReturnCallback(fn() => array_map(static fn($n) => $n->getData() + ['customer_groups' => [1]], $this->nodes));
        $tree->method('restore')->willReturnCallback(function (int $menuId, array $rows): void {
            $this->restored = $rows;
        });
        $content = $this->createMock(SnowdogNodeContent::class);
        $content->method('normalise')->willReturnCallback(fn($type, $value) => $type !== 'cms_page' ? $value : match ((string)$value) {
            '5', 'about-us' => 'about-us',
            default => throw new LocalizedException(__('No CMS page with id or identifier %1.', $value)),
        });
        return new SnowdogActionTarget($s, $this->createMock(CatalogScope::class), $content, $tree);
    }

    private function node(int $id, ?int $parent, int $level, int $position): DataObject
    {
        return $this->nodes[$id] = new DataObject(['id' => $id, 'menu_id' => 1, 'type' => 'custom_url', 'title' => 'N' . $id,
            'content' => '/n' . $id, 'parent_id' => $parent, 'level' => $level, 'position' => $position, 'is_active' => 1, 'target' => 0]);
    }

    public function testNodeCreateGoesLastUnderParentAndRevertDeletesOnlyIfUnchanged(): void
    {
        $this->node(1, null, 0, 0);
        $this->node(2, 1, 1, 0);
        $t = $this->target();
        $p = $t->prepare(['action' => 'node_create', 'menu_id' => 1, 'type' => 'cms_page', 'title' => 'About', 'content' => '5', 'parent_id' => 1]);
        $this->assertSame('about-us', $p['payload']['params']['content'], 'page id stored as the identifier Snowdog renders by');
        $this->assertSame(1, $p['payload']['params']['level']);
        $this->assertSame(1, $p['payload']['params']['position']);
        $this->assertSame('about-us', $p['payload']['params']['content']);
        $this->assertStringContainsString('(cms_page: about-us)', $p['payload']['what_happens'][0]);
        $result = json_decode((string)json_encode($t->execute($p['payload'])), true);
        $id = $result['node_id'];
        $this->nodes[$id] = $this->repo->saved[0];

        $this->nodes[$id]->setTitle('Changed by someone');
        try {
            $t->revertAction($p['payload'], $result);
            $this->fail('changed node deleted');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('changed after it was created', $e->getMessage());
        }
        $this->nodes[$id]->setTitle('About');
        $this->assertStringContainsString('deleted', $t->revertAction($p['payload'], $result)['note']);
        $this->assertSame([$id], $this->repo->deleted);
    }

    public function testParentFromAnotherMenuRefused(): void
    {
        $this->node(1, null, 0, 0);
        $this->expectExceptionMessage('is not in menu');
        $this->target()->prepare(['action' => 'node_create', 'menu_id' => 1, 'type' => 'custom_url', 'title' => 'X', 'parent_id' => 99]);
    }

    public function testDeleteOnlyLeavesAndRevertPutsBack(): void
    {
        $this->node(1, null, 0, 0);
        $this->node(2, 1, 1, 3);
        $t = $this->target();
        try {
            $t->prepare(['action' => 'node_delete', 'node_id' => 1]);
            $this->fail('node with children accepted');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('has children', $e->getMessage());
        }
        $p = $t->prepare(['action' => 'node_delete', 'node_id' => 2]);
        $payload = json_decode((string)json_encode($p['payload']), true);
        $t->execute($payload);
        $this->assertSame([2], $this->repo->deleted);
        unset($this->nodes[2]);
        $this->assertStringContainsString('is back as #2', $t->revertAction($payload, ['deleted_node_id' => 2])['note']);
        $this->assertSame([[1], 'N2'], [$this->restored[2]['customer_groups'], $this->restored[2]['title']]);
        // Proposed by an older version, without the full row.
        unset($payload['params']['row']);
        $note = $t->revertAction($payload, ['deleted_node_id' => 2])['note'];
        $this->assertStringContainsString('created again', $note);
        $again = $this->repo->saved[0];
        $this->assertSame(['N2', '/n2', '1', '3', '1'], [$again->getTitle(), $again->getContent(), (string)$again->getParentId(), (string)$again->getPosition(), (string)$again->getLevel()]);
    }

    public function testDeleteRefusedWhenNodeChangedSinceProposal(): void
    {
        $this->node(1, null, 0, 0);
        $t = $this->target();
        $p = $t->prepare(['action' => 'node_delete', 'node_id' => 1]);
        $this->nodes[1]->setTitle('Renamed');
        $this->expectExceptionMessage('changed after the deletion was proposed');
        $t->execute($p['payload']);
    }

    public function testCmsNodeByIdentifierKeptAndUnknownPageRefused(): void
    {
        $t = $this->target();
        $p = $t->prepare(['action' => 'node_create', 'menu_id' => 1, 'type' => 'cms_page', 'title' => 'About', 'content' => 'about-us']);
        $this->assertSame('about-us', $p['payload']['params']['content']);
        $p = $t->prepare(['action' => 'node_create', 'menu_id' => 1, 'type' => 'custom_url', 'title' => 'X', 'content' => '5']);
        $this->assertSame('5', $p['payload']['params']['content'], 'non-CMS content is not resolved');
        $this->expectExceptionMessage('No CMS page');
        $t->prepare(['action' => 'node_create', 'menu_id' => 1, 'type' => 'cms_page', 'title' => 'Gone', 'content' => '999']);
    }
}
