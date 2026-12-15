<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Catalog;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Indexer\CacheContext;
use Magento\Framework\Indexer\CacheContextFactory;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Catalog\ProductPageCache;

class ProductPageCacheTest extends TestCase
{
    public function testProductTagsAreSentToThePageCache(): void
    {
        $factory = $this->createMock(CacheContextFactory::class);
        $factory->method('create')->willReturnCallback(fn() => new CacheContext());
        $events = $this->createMock(ManagerInterface::class);
        $sent = [];
        $events->method('dispatch')->willReturnCallback(function ($name, $data) use (&$sent) {
            $sent[] = [$name, $data['object']->getIdentities()];
        });
        $cache = new ProductPageCache($factory, $events);
        $cache->clean([]);
        $cache->clean([5, '7', 5]);
        $this->assertSame([['clean_cache_by_tags', ['cat_p_5', 'cat_p_7']]], $sent);
    }
}
