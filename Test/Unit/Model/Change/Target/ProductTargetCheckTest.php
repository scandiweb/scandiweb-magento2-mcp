<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Action;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\Target\ProductAttributeRules;
use Scandiweb\Mcp\Model\Change\Target\ProductTarget;
use Scandiweb\Mcp\Model\Config;

class ProductTargetCheckTest extends TestCase
{
    private function target(): ProductTarget
    {
        return new ProductTarget(
            $this->createMock(ProductRepositoryInterface::class),
            $this->createMock(Action::class),
            $this->createMock(ProductAttributeRules::class),
            $this->createMock(Config::class),
            $this->createMock(\Magento\Catalog\Model\ResourceModel\Product::class)
        );
    }

    public function testSpecialPriceNotBelowPriceWarns(): void
    {
        $w = $this->target()->check(['price' => 5.09, 'special_price' => 6.0], ['special_price' => 6.0]);
        $this->assertCount(1, $w);
        $this->assertStringContainsString('not lower', $w[0]);
    }

    public function testLowerSpecialPriceIsQuiet(): void
    {
        $this->assertSame([], $this->target()->check(
            ['price' => 5.09, 'special_price' => 4.5, 'special_from_date' => '2099-01-01', 'special_to_date' => '2099-01-31'],
            ['special_price' => 4.5, 'special_from_date' => '2099-01-01', 'special_to_date' => '2099-01-31']
        ));
    }

    public function testEndBeforeStartIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        $this->target()->check(['special_from_date' => '2099-02-01', 'special_to_date' => '2099-01-31'], ['special_to_date' => '2099-01-31']);
    }

    public function testZeroPriceAndPastEndWarn(): void
    {
        $w = $this->target()->check(['price' => 0.0, 'special_to_date' => '2000-01-01'], ['price' => 0.0, 'special_to_date' => '2000-01-01']);
        $this->assertCount(2, $w);
    }
}
