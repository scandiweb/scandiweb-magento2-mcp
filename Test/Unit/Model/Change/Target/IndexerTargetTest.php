<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use Magento\Framework\Indexer\IndexerInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\Target\IndexerTarget;
use Scandiweb\Mcp\Model\Health\StoreHealth;

class IndexerTargetTest extends TestCase
{
    private array $calls = [];
    private array $status = ['design_config_grid' => 'valid', 'catalogsearch_fulltext' => 'valid', 'inventory' => 'invalid', 'customer_grid' => 'working'];

    private function target(): IndexerTarget
    {
        $health = $this->createMock(StoreHealth::class);
        $health->method('indexerIds')->willReturn(array_keys($this->status));
        $health->method('indexer')->willReturnCallback(function (string $id) {
            $i = $this->createMock(IndexerInterface::class);
            $i->method('getStatus')->willReturnCallback(fn() => $this->status[$id]);
            $i->method('getTitle')->willReturn($id);
            $i->method('isScheduled')->willReturn(true);
            $i->method('invalidate')->willReturnCallback(function () use ($id) {
                $this->calls[] = "invalidate:$id";
                $this->status[$id] = 'invalid';
            });
            $i->method('reindexAll')->willReturnCallback(function () use ($id) {
                $this->calls[] = "reindex:$id";
                $this->status[$id] = 'valid';
            });
            return $i;
        });
        return new IndexerTarget($health);
    }

    public function testBigIndexerCannotRunInline(): void
    {
        $this->expectExceptionMessage('catalogsearch_fulltext can take minutes');
        $this->target()->prepare(['catalogsearch_fulltext'], 'reindex_now', true);
    }

    public function testInvalidateSkipsAlreadyInvalidAndWarnsWhenCronIsDown(): void
    {
        $p = $this->target()->prepare(['catalogsearch_fulltext', 'inventory'], 'invalidate', false);
        $this->assertSame(['catalogsearch_fulltext'], $p['payload']['indexers']);
        $text = implode(' ', $p['payload']['what_happens']);
        $this->assertStringContainsString('cron has NOT run', $text);
        $this->assertStringContainsString('Already invalid, left as is: inventory', $text);
    }

    public function testNothingToDoAndWorkingRefused(): void
    {
        try {
            $this->target()->prepare(['inventory'], 'invalidate', true);
            $this->fail('nothing-to-do accepted');
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $this->assertStringContainsString('Nothing to do', $e->getMessage());
        }
        $this->expectExceptionMessage('is working right now');
        $this->target()->prepare(['customer_grid'], 'invalidate', true);
    }

    public function testExecute(): void
    {
        $out = $this->target()->execute(['mode' => 'invalidate', 'indexers' => ['catalogsearch_fulltext']]);
        $this->assertSame('invalid', $out['indexers']['catalogsearch_fulltext']['status']);
        $out = $this->target()->execute(['mode' => 'reindex_now', 'indexers' => ['design_config_grid']]);
        $this->assertSame('valid', $out['indexers']['design_config_grid']['status']);
        $this->assertSame(['invalidate:catalogsearch_fulltext', 'reindex:design_config_grid'], $this->calls);
        $this->expectExceptionMessage('Not a valid reindex request');
        $this->target()->execute(['mode' => 'reindex_now', 'indexers' => ['catalogsearch_fulltext']]);
    }
}
