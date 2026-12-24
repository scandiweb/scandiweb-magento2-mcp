<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Test\Unit\Model\Catalog;

use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Catalog\PriceRule;

class PriceRuleTest extends TestCase
{
    /** @dataProvider rounding */
    public function testRounds(float $value, string $to, float $expected): void
    {
        self::assertSame($expected, PriceRule::round($value, $to));
    }

    public static function rounding(): array
    {
        return [[17.2, 'x.99', 16.99], [17.6, 'x.99', 17.99], [0.3, 'x.99', 0.99], [17.99, 'x.99', 17.99], [12.44, 'x.95', 11.95], [12.46, 'x.95', 12.95],
            [10.125, '0.01', 10.13], [1.005, '0.01', 1.01], [12.32, '0.05', 12.3], [12.33, '0.05', 12.35], [12.34, '0.1', 12.3], [12.5, '1', 13.0]];
    }

    public function testChangesPriceAndSpecialPriceTogether(): void
    {
        self::assertSame([['price' => 90.0, 'special_price' => 72.0], null], PriceRule::apply(['price' => ['by_percent' => -10], 'special_price' => ['percent_off_price' => 20]], 100.0, 95.0));
        self::assertSame([['special_price' => null], null], PriceRule::apply(['special_price' => ['remove' => true]], 100.0, 95.0));
        self::assertSame([['special_price' => 90.0], null], PriceRule::apply(['special_price' => ['by_amount' => -5]], 100.0, 95.0));
    }

    public function testLeavesOutProductsWithoutAPrice(): void
    {
        self::assertSame([[], 'no price of its own'], PriceRule::apply(['price' => ['by_percent' => 5]], null, null));
        self::assertSame([[], 'no price of its own'], PriceRule::apply(['price' => ['by_amount' => 5]], 0.0, null));
        self::assertSame([[], 'no special price'], PriceRule::apply(['special_price' => ['by_percent' => 5]], 10.0, null));
        self::assertSame([['price' => 11.0], null], PriceRule::apply(['price' => ['by_percent' => 10], 'special_price' => ['by_percent' => 5]], 10.0, null));
    }

    public function testRefusesPricesOfZeroAndUnclearRules(): void
    {
        foreach ([
            static fn() => PriceRule::apply(['price' => ['by_amount' => -10]], 10.0, null),
            static fn() => PriceRule::assertValid(['price' => ['by_amount' => 1, 'by_percent' => 1]]),
            static fn() => PriceRule::assertValid(['price' => ['round' => '1']]),
            static fn() => PriceRule::assertValid(['special_price' => ['remove' => false]]),
        ] as $i => $call) {
            try {
                $call();
                self::fail('not refused: ' . $i);
            } catch (LocalizedException) {
                self::assertTrue(true);
            }
        }
    }
}
