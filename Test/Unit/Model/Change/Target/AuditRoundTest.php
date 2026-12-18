<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\Target\ApiCallTarget;
use Scandiweb\Mcp\Model\Change\Target\OrderActionTarget;

class AuditRoundTest extends TestCase
{
    public function testInvoiceItemsWorkWithSettersThatReturnNothing(): void
    {
        $item = new class {
            public ?int $id = null;
            public ?float $qty = null;

            public function setOrderItemId($id): void
            {
                $this->id = $id;
            }

            public function setQty($qty): void
            {
                $this->qty = $qty;
            }
        };
        $method = new \ReflectionMethod(OrderActionTarget::class, 'item');
        $method->setAccessible(true);
        $result = $method->invoke(null, $item, 12, 2.0);
        $this->assertSame($item, $result);
        $this->assertSame(12, $item->id);
        $this->assertSame(2.0, $item->qty);
    }

    public function testCartRoutesNeedAStoreView(): void
    {
        $this->assertTrue(ApiCallTarget::needsStoreView('/V1/carts/5/items'));
        $this->assertTrue(ApiCallTarget::needsStoreView('/V1/carts/5/order'));
        $this->assertTrue(ApiCallTarget::needsStoreView('/V1/customers/17/carts'));
        $this->assertFalse(ApiCallTarget::needsStoreView('/V1/products/ABC'));
        $this->assertFalse(ApiCallTarget::needsStoreView('/V1/cartsx'));
    }

    public function testDescribeNamesTheStoreView(): void
    {
        $route = ['method' => 'POST', 'class' => 'Q', 'service_method' => 'save'];
        $this->assertStringContainsString('All Store Views', implode(' ', ApiCallTarget::describe($route, '/V1/x', [])['what_happens']));
        $this->assertStringContainsString('store view default', implode(' ', ApiCallTarget::describe($route, '/V1/carts/1/items', [], 'default')['what_happens']));
    }

    public function testVideoLinksAreRecognised(): void
    {
        $y = \Scandiweb\Mcp\Model\Change\Target\ProductImageAddTarget::video('https://youtu.be/dQw4w9WgXcQ');
        $this->assertSame(['youtube', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'https://img.youtube.com/vi/dQw4w9WgXcQ/hqdefault.jpg'], [$y['provider'], $y['url'], $y['thumbnail']]);
        $v = \Scandiweb\Mcp\Model\Change\Target\ProductImageAddTarget::video('https://vimeo.com/76979871');
        $this->assertSame(['vimeo', null], [$v['provider'], $v['thumbnail']]);
        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        \Scandiweb\Mcp\Model\Change\Target\ProductImageAddTarget::video('https://evil.test/video');
    }

    public function testBridgeTurnsUseConfigBooleansIntoNumbers(): void
    {
        $body = ApiCallTarget::normaliseBody(['stockItem' => ['use_config_min_sale_qty' => true, 'is_in_stock' => true, 'qty' => 5]]);
        $this->assertSame(['stockItem' => ['use_config_min_sale_qty' => 1, 'is_in_stock' => true, 'qty' => 5]], $body);
    }

    public function testUrlPathsAreChecked(): void
    {
        $r = new \Scandiweb\Mcp\Model\Seo\UrlRewrites(
            $this->createMock(\Magento\Framework\App\ResourceConnection::class),
            $this->createMock(\Magento\Store\Model\StoreManagerInterface::class)
        );
        $this->assertSame('old-sale.html', $r->cleanPath('/old-sale.html', 'request_path'));
        $this->assertSame('https://example.com/x', $r->cleanPath('https://example.com/x', 'target_path'));
        foreach ([['javascript:alert(1)', 'target_path'], ['https://x.test/a', 'request_path'], ['a b', 'request_path'], ['../etc', 'target_path']] as [$bad, $field]) {
            try {
                $r->cleanPath($bad, $field);
                $this->fail($bad . ' accepted');
            } catch (\Magento\Framework\Exception\LocalizedException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
