<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Tool;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Tool\PriceContext;

class PriceContextTest extends TestCase
{
    public function testReportsCurrencyAndScopePerStore(): void
    {
        $gbp = $this->createMock(Store::class);
        $gbp->method('getBaseCurrencyCode')->willReturn('GBP');
        $eur = $this->createMock(Store::class);
        $eur->method('getBaseCurrencyCode')->willReturn('EUR');
        $eur->method('getCode')->willReturn('roi_view');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->willReturnCallback(fn($id) => (int)$id === 3 ? $eur : $gbp);
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->with(Store::XML_PATH_PRICE_SCOPE)->willReturn('1');

        $ctx = new PriceContext($stores, $config);

        $this->assertSame(['currency' => 'GBP', 'price_scope' => 'website', 'price_from' => 'default scope'], $ctx->describe());
        $this->assertSame(['currency' => 'EUR', 'price_scope' => 'website', 'price_from' => 'store view 3 (roi_view)'], $ctx->describe(3));
    }
}
