<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\Target\CartRuleTarget;
use Scandiweb\Mcp\Model\Promo\Promo;

class CartRuleTargetTest extends TestCase
{
    private function target(bool $staging = false, array $rule = []): CartRuleTarget
    {
        $promo = $this->createMock(Promo::class);
        $promo->method('cartStaging')->willReturn($staging);
        $promo->method('cartRule')->willReturn(new \stdClass());
        $promo->method('cartRuleArray')->willReturn($rule + [
            'rule_id' => 7, 'name' => 'Ten off', 'is_active' => false, 'simple_action' => 'by_percent', 'discount_amount' => 10,
            'discount_qty' => 0, 'sort_order' => 2, 'coupon_type' => 'NO_COUPON', 'website_ids' => [2], 'customer_group_ids' => [0],
            'condition' => ['condition_type' => 'Magento\SalesRule\Model\Rule\Condition\Combine', 'value' => true],
        ]);
        $promo->method('websiteNames')->willReturn(['uk']);
        $promo->method('groupNames')->willReturn(['NOT LOGGED IN']);
        return new CartRuleTarget($promo);
    }

    public function testStagingDropsDates(): void
    {
        $this->assertArrayHasKey('to_date', $this->target()->getFields());
        $this->assertArrayNotHasKey('to_date', $this->target(true)->getFields());
        $this->assertArrayNotHasKey('from_date', $this->target(true)->getFields());
    }

    public function testLoadMapsTypesAndTreatsZeroQtyAsNoLimit(): void
    {
        $l = $this->target()->load('7', null);
        $this->assertSame('Cart price rule #7 "Ten off"', $l['label']);
        $this->assertFalse($l['values']['is_active']);
        $this->assertSame(10.0, $l['values']['discount_amount']);
        $this->assertNull($l['values']['discount_qty']);
        $this->assertNull($l['values']['to_date']);
    }

    public function testValidation(): void
    {
        $t = $this->target();
        $this->assertNull($t->validateValue('discount_qty', 0));
        $this->expectException(LocalizedException::class);
        $t->validateValue('sort_order', 1.5);
    }

    public function testPercentOver100Refused(): void
    {
        $t = $this->target();
        $t->load('7', null);
        $this->expectExceptionMessage('more than 100');
        $t->check(['discount_amount' => 150.0], ['discount_amount' => 150.0]);
    }

    public function testSwitchingOnWithoutCouponOrConditionsWarns(): void
    {
        $t = $this->target();
        $t->load('7', null);
        $w = $t->check(['is_active' => true, 'discount_amount' => 10.0, 'to_date' => '2001-01-01'], ['is_active' => true]);
        $this->assertCount(2, $w);
        $this->assertStringContainsString('has passed', $w[0]);
        $this->assertStringContainsString('every cart', $w[1]);
    }

    public function testDatesOrder(): void
    {
        $t = $this->target();
        $t->load('7', null);
        $this->expectExceptionMessage('before from_date');
        $t->check(['from_date' => '2030-02-01', 'to_date' => '2030-01-01'], ['to_date' => '2030-01-01']);
    }

    public function testRefMustBeAnId(): void
    {
        $this->expectExceptionMessage('positive number');
        $this->target()->load('abc', null);
    }
}
