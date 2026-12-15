<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Content;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Content\HyvaTree;

class HyvaTreeTest extends TestCase
{
    private function tree(): array
    {
        return ['content' => ['a1' => [
            'uid' => 'a1', 'component' => 'heading', 'label' => 'Summer sale', 'src' => '/x.jpg',
            'imageOptions' => ['alt' => 'metadata, not text'],
            'children' => [['uid' => 'b2', 'text' => 'Up to 50% off summer', 'type' => 'text']],
        ]]];
    }

    public function testEditableNodesSkipStructuralKeysAndMetadata(): void
    {
        [$nodes, $truncated] = HyvaTree::editableNodes($this->tree());
        $this->assertFalse($truncated);
        $this->assertSame(['content/a1/label', 'content/a1/children/0/text'], array_column($nodes, 'path'));
        $this->assertSame('b2', $nodes[1]['uid']);
    }

    public function testReplaceCountsChangedLeavesOnly(): void
    {
        $tree = $this->tree();
        $this->assertSame(2, HyvaTree::replace($tree, 'ummer', 'UMMER'));
        $this->assertSame('SUMMER sale', $tree['content']['a1']['label']);
        $this->assertSame('heading', $tree['content']['a1']['component']);
        $this->assertSame(0, HyvaTree::replace($tree, 'nothing like this', 'x'));
    }

    public function testSetOnlyExistingTextLeaves(): void
    {
        $tree = $this->tree();
        $this->assertTrue(HyvaTree::set($tree, 'content/a1/children/0/text', 'New'));
        $this->assertSame('New', $tree['content']['a1']['children'][0]['text']);
        $this->assertFalse(HyvaTree::set($tree, 'content/a1/uid', 'x'), 'structural key');
        $this->assertFalse(HyvaTree::set($tree, 'content/a1/nope', 'x'), 'missing key');
        $this->assertFalse(HyvaTree::set($tree, 'content/a1/children', 'x'), 'not a leaf');
    }
}
