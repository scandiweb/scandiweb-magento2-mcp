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
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Change\Target\CmsBlockTarget;
use Scandiweb\Mcp\Model\Content\CmsBlockUsage;

class CmsBlockTargetTest extends TestCase
{
    private array $calls = [];
    private bool $untraced = false;
    private array $logged = [];
    private ?\Throwable $refreshError = null;
    private array $saved = [];

    private function target(bool $active, bool $untraced = false): CmsBlockTarget
    {
        $this->untraced = $untraced;
        $block = $this->getMockBuilder(Block::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $block->setData(['block_id' => 12, 'identifier' => 'promo-top', 'title' => 'Promo', 'is_active' => (int)$active]);
        $repository = $this->createMock(BlockRepositoryInterface::class);
        $repository->method('getById')->willReturn($block);
        $repository->method('save')->willReturnCallback(function ($item) {
            $this->saved[] = $item->getData();
            return $item;
        });
        $usage = $this->createMock(CmsBlockUsage::class);
        foreach (['refreshAfterEnable', 'refreshMenus'] as $method) {
            $usage->method($method)->willReturnCallback(function (int $id, string $identifier) use ($method) {
                $this->calls[] = [$method, $id, $identifier];
                if ($this->refreshError) {
                    throw $this->refreshError;
                }
                return $method === 'refreshAfterEnable' ? $this->untraced : null;
            });
        }
        $usage->method('find')->willReturn(['pages' => [], 'blocks' => [], 'categories' => [], 'menus' => [], 'untraced' => $untraced]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(function ($message, array $context = []) {
            $this->logged[] = [$message, $context['exception'] ?? null];
        });
        return new CmsBlockTarget($repository, $usage, $logger, $this->createMock(\Scandiweb\Mcp\Model\Content\ThemeCss::class));
    }

    public function testSwitchingOnRefreshesWhereTheBlockShows(): void
    {
        $this->target(false)->apply('12', null, ['is_active' => true]);
        $this->assertSame([['refreshAfterEnable', 12, 'promo-top']], $this->calls);
    }

    public function testContentOrStatusChangeRefreshesMenusOnly(): void
    {
        $this->target(true)->apply('12', null, ['content' => '<p>New</p>']);
        $this->target(true)->apply('12', null, ['is_active' => false]);
        $this->target(true)->apply('12', null, ['title' => 'Renamed']);
        $this->assertSame([['refreshMenus', 12, 'promo-top'], ['refreshMenus', 12, 'promo-top']], $this->calls);
    }

    public function testWarnsWhenSwitchingOnCleansTheWholePageCache(): void
    {
        $this->assertStringContainsString('whole full page cache', implode(' ', $this->target(false, true)->advise('12', null, ['is_active' => false], ['is_active' => true])));
        $this->assertSame([], $this->target(false, false)->advise('12', null, ['is_active' => false], ['is_active' => true]));
        $this->assertSame([], $this->target(true, true)->advise('12', null, ['title' => 'A'], ['title' => 'B']));
    }

    public function testFailedCacheRefreshIsLoggedAndTheChangeStillCountsAsApplied(): void
    {
        $this->refreshError = new \RuntimeException('Varnish unreachable');
        $this->target(false)->apply('12', null, ['is_active' => true]);
        $this->assertCount(1, $this->saved, 'the block is saved before the refresh');
        $this->assertSame(1, $this->saved[0]['is_active']);
        $this->assertSame([['refreshAfterEnable', 12, 'promo-top']], $this->calls);
        $this->assertCount(1, $this->logged);
        $this->assertStringContainsString('Varnish unreachable', $this->logged[0][0]);
        $this->assertSame($this->refreshError, $this->logged[0][1]);

        $this->calls = $this->logged = [];
        $this->target(true)->apply('12', null, ['content' => '<p>New</p>']);
        $this->assertSame([['refreshMenus', 12, 'promo-top']], $this->calls);
        $this->assertCount(1, $this->logged);
    }

    public function testNoteSaysWhatWasRefreshed(): void
    {
        $t = $this->target(false, true);
        $t->apply('12', null, ['is_active' => true]);
        $this->assertSame('Block enabled: full page cache cleaned.', $t->lastNote());
        $t->apply('12', null, ['title' => 'Sale']);
        $this->assertNull($t->lastNote(), 'already on: nothing to say');

        $t = $this->target(false);
        $t->apply('12', null, ['is_active' => true]);
        $this->assertSame('Block enabled: cached pages that show it were refreshed.', $t->lastNote());
    }

    public function testDisablingSaysWhatRevertWillClean(): void
    {
        $t = $this->target(true, true);
        $this->assertStringContainsString('Revert (enabling it again) cleans', $t->advise('12', null, ['is_active' => true], ['is_active' => false])[0]);
    }

    public function testNothingIsLoggedWhenTheRefreshWorks(): void
    {
        $this->target(false)->apply('12', null, ['is_active' => true]);
        $this->assertSame([], $this->logged);
    }
}
