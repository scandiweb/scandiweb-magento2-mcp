<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Model\Block;
use Magento\Framework\App\Cache\TypeListInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\Target\CmsBlockTarget;

class CmsBlockTargetTest extends TestCase
{
    private Block $block;
    private array $cleaned = [];
    private int $saves = 0;

    private function target(bool $active): CmsBlockTarget
    {
        $this->block = $this->getMockBuilder(Block::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $this->block->setData(['block_id' => 4, 'identifier' => 'promo', 'title' => 'Promo', 'content' => '<p>x</p>', 'is_active' => (int)$active]);
        $repository = $this->createMock(BlockRepositoryInterface::class);
        $repository->method('getById')->willReturnCallback(fn() => $this->block);
        $repository->method('save')->willReturnCallback(function ($b) {
            $this->saves++;
            return $b;
        });
        $types = $this->createMock(TypeListInterface::class);
        $types->method('cleanType')->willReturnCallback(function ($type) {
            $this->cleaned[] = $type;
        });
        return new CmsBlockTarget($repository, $types);
    }

    public function testEnablingCleansFullPageCacheAndSaysSo(): void
    {
        $t = $this->target(false);
        $this->assertStringContainsString('cleans the whole full page cache when this is approved', $t->advise('4', null, ['is_active' => false], ['is_active' => true])[0]);
        $t->apply('4', null, ['is_active' => true]);
        $this->assertSame(['full_page'], $this->cleaned);
        $this->assertSame('Block enabled: full page cache cleaned.', $t->lastNote());
        $this->assertSame(1, (int)$this->block->getData('is_active'));
    }

    public function testDisablingOrEditingDoesNotCleanButRevertOfDisableDoes(): void
    {
        $t = $this->target(true);
        $this->assertStringContainsString('Revert (enabling it again) cleans', $t->advise('4', null, ['is_active' => true], ['is_active' => false])[0]);
        $this->assertSame([], $t->advise('4', null, ['title' => 'Promo'], ['title' => 'Sale']));
        $t->apply('4', null, ['is_active' => false]);
        $t->apply('4', null, ['title' => 'Sale']);
        $this->assertSame([], $this->cleaned);
        $this->assertNull($t->lastNote());
        $t->apply('4', null, ['is_active' => true]);
        $this->assertSame(['full_page'], $this->cleaned, 'Revert of a disable switches it on again');
        $t->apply('4', null, ['is_active' => true]);
        $this->assertCount(1, $this->cleaned, 'already on: no second clean');
        $this->assertSame(4, $this->saves);
    }
}
