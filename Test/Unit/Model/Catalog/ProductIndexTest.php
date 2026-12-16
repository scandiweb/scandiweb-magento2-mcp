<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Catalog;

use Magento\Framework\Indexer\IndexerInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Catalog\ProductIndex;

class ProductIndexTest extends TestCase
{
    public function testOnlyScheduledIndexersAreRunAndAFailureDoesNotThrow(): void
    {
        $stock = $this->createMock(IndexerInterface::class);
        $stock->method('isScheduled')->willReturn(true);
        $stock->expects($this->once())->method('reindexList')->with([5, 7])->willThrowException(new \RuntimeException('lock'));
        $price = $this->createMock(IndexerInterface::class);
        $price->method('isScheduled')->willReturn(false);
        $price->expects($this->never())->method('reindexList');
        $registry = $this->createMock(IndexerRegistry::class);
        $registry->method('get')->willReturnMap([['cataloginventory_stock', $stock], ['catalog_product_price', $price]]);
        $log = $this->createMock(LoggerInterface::class);
        $log->expects($this->once())->method('warning');
        (new ProductIndex($registry, $log))->refresh([5, 7, 5, 0]);
    }

    public function testNothingToDoWithoutIds(): void
    {
        $registry = $this->createMock(IndexerRegistry::class);
        $registry->expects($this->never())->method('get');
        (new ProductIndex($registry, $this->createMock(LoggerInterface::class)))->refresh([]);
    }
}
