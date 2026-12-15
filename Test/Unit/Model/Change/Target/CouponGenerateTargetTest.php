<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use Magento\Framework\DataObject;
use Magento\SalesRule\Api\CouponManagementInterface;
use Magento\SalesRule\Api\Data\CouponMassDeleteResultInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\Target\CouponGenerateTarget;
use Scandiweb\Mcp\Model\Promo\Promo;

class CouponGenerateTargetTest extends TestCase
{
    private array $coupons = [];
    private array $deletedCodes = [];

    private function target(string $couponType = 'AUTO'): CouponGenerateTarget
    {
        $rule = new DataObject(['rule_id' => 9, 'name' => 'T', 'coupon_type' => $couponType, 'use_auto_generation' => $couponType === 'AUTO',
            'uses_per_coupon' => 1, 'uses_per_customer' => 0, 'is_active' => true]);
        $promo = $this->createMock(Promo::class);
        $promo->method('cartRule')->willReturn($rule);
        $promo->method('couponStats')->willReturn(['count' => 0, 'used' => 0, 'times_used' => 0]);
        $promo->method('coupons')->willReturnCallback(fn() => ['items' => $this->coupons, 'total' => count($this->coupons)]);
        $res = $this->createMock(CouponMassDeleteResultInterface::class);
        $res->method('getFailedItems')->willReturn([]);
        $mgmt = $this->createMock(CouponManagementInterface::class);
        $mgmt->method('deleteByCodes')->willReturnCallback(function (array $codes) use ($res) {
            $this->deletedCodes = array_merge($this->deletedCodes, $codes);
            return $res;
        });
        $promo->method('couponManagement')->willReturn($mgmt);
        return new CouponGenerateTarget($promo);
    }

    private function coupon(string $code, int $used): DataObject
    {
        return new DataObject(['code' => $code, 'rule_id' => 9, 'times_used' => $used]);
    }

    public function testOnlyAutoRulesGenerate(): void
    {
        $this->assertSame(5, $this->target()->prepare(['rule_id' => 9, 'quantity' => 5])['payload']['params']['quantity']);
        $this->expectExceptionMessage('does not use generated coupons');
        $this->target('SPECIFIC_COUPON')->prepare(['rule_id' => 9, 'quantity' => 5]);
    }

    public function testQuantityCap(): void
    {
        $this->expectExceptionMessage('quantity must be 1 to 1000');
        $this->target()->prepare(['rule_id' => 9, 'quantity' => 1001]);
    }

    public function testRevertDeletesUnusedCodes(): void
    {
        $this->coupons = [$this->coupon('AA', 0), $this->coupon('BB', 0)];
        $out = $this->target()->revertAction(['rule_id' => 9], ['codes' => ['AA', 'BB', 'CC']]);
        $this->assertSame(['AA', 'BB'], $this->deletedCodes);
        $this->assertStringContainsString('2 generated codes deleted (1 were already gone)', $out['note']);
    }

    public function testRevertRefusesWhenACodeWasUsed(): void
    {
        $this->coupons = [$this->coupon('AA', 0), $this->coupon('BB', 1)];
        try {
            $this->target()->revertAction(['rule_id' => 9], ['codes' => ['AA', 'BB']]);
            $this->fail('used code deleted');
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $this->assertStringContainsString('BB', $e->getMessage());
        }
        $this->assertSame([], $this->deletedCodes);
    }
}
