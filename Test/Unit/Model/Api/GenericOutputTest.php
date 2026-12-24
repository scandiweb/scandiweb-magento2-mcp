<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Test\Unit\Model\Api;

use Magento\Cms\Api\Data\BlockInterface;
use Magento\Framework\Api\SearchResults;
use Magento\Framework\DataObject;
use Magento\Framework\Reflection\MethodsMap;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Api\GenericOutput;

class GenericOutputTest extends TestCase
{
    private function filler(?\Throwable $error = null): GenericOutput
    {
        $processor = $this->createMock(ServiceOutputProcessor::class);
        $convert = $processor->method('convertValue');
        $error ? $convert->willThrowException($error)
            : $convert->willReturnCallback(static fn($record, $type) => ['type' => $type, 'title' => $record->getTitle()]);
        $map = $this->createMock(MethodsMap::class);
        $map->method('getMethodsMap')->willReturn(['getTitle' => []]);
        $map->method('isMethodValidForDataField')->willReturn(true);
        return new GenericOutput($processor, $map);
    }

    private function block(string $title): BlockInterface
    {
        $block = $this->createMock(BlockInterface::class);
        $block->method('getTitle')->willReturn($title);
        return $block;
    }

    private function results(array $items): SearchResults
    {
        return new SearchResults(['items' => $items, 'total_count' => count($items)]);
    }

    public function testEmptyRecordsGetTheFieldsOfTheirOwnInterface(): void
    {
        $output = $this->filler()->fill($this->results([7 => $this->block('A'), 9 => $this->block('B')]), ['items' => [[], []], 'total_count' => 2]);
        self::assertSame(['type' => BlockInterface::class, 'title' => 'A'], $output['items'][0]);
        self::assertSame('B', $output['items'][1]['title']);
        self::assertSame(2, $output['total_count']);
    }

    public function testRecordsMagentoCouldReadStayAsTheyAre(): void
    {
        $output = ['items' => [['id' => 1]], 'total_count' => 1];
        self::assertSame($output, $this->filler()->fill($this->results([$this->block('A')]), $output));
        self::assertTrue($this->filler()->fill(true, true));
        self::assertSame([], $this->filler()->fill([], []));
    }

    public function testListsAndSingleRecords(): void
    {
        self::assertSame('A', $this->filler()->fill([$this->block('A')], [[]])[0]['title']);
        self::assertSame('A', $this->filler()->fill($this->block('A'), [])['title']);
    }

    public function testARecordWithoutADataInterfaceIsNotDumped(): void
    {
        $output = ['items' => [[]], 'total_count' => 1];
        self::assertSame($output, $this->filler()->fill($this->results([new DataObject(['secret' => 'x'])]), $output));
        self::assertSame($output, $this->filler(new \LogicException('no doc block'))->fill($this->results([$this->block('A')]), $output));
    }
}
