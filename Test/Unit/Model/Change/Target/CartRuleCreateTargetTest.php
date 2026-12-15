<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\SalesRule\Api\RuleRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\Target\CartRuleCreateTarget;
use Scandiweb\Mcp\Model\Promo\Promo;

class CartRuleCreateTargetTest extends TestCase
{
    private array $rule = ['rule_id' => 9, 'name' => 'T', 'is_active' => false, 'times_used' => 0];
    private int $couponCount = 0;
    private int $couponUses = 0;
    private ?int $owner = null;
    private int $deleted = 0;

    private function target(bool $staging = false): CartRuleCreateTarget
    {
        $promo = $this->createMock(Promo::class);
        $promo->method('cartStaging')->willReturn($staging);
        $promo->method('stagingDatesNote')->willReturn('Content Staging.');
        $promo->method('resolveWebsites')->willReturn([2]);
        $promo->method('resolveGroups')->willReturn([0, 1]);
        $promo->method('websiteNames')->willReturn(['uk']);
        $promo->method('groupNames')->willReturn(['NOT LOGGED IN', 'General']);
        $promo->method('couponCodeOwner')->willReturnCallback(fn() => $this->owner);
        $promo->method('cartRule')->willReturn(new \stdClass());
        $promo->method('cartRuleArray')->willReturnCallback(fn() => $this->rule);
        $promo->method('couponStats')->willReturnCallback(fn() => ['count' => $this->couponCount, 'used' => 0, 'times_used' => $this->couponUses]);
        $repo = $this->createMock(RuleRepositoryInterface::class);
        $repo->method('deleteById')->willReturnCallback(function () {
            $this->deleted++;
            return true;
        });
        $promo->method('ruleRepository')->willReturn($repo);
        $products = $this->createMock(ProductResource::class);
        $products->method('getProductsIdsBySkus')->willReturn(['A' => 1]);
        return new CartRuleCreateTarget($promo, $products);
    }

    private function input(array $over = []): array
    {
        return $over + ['name' => 'Test', 'is_active' => false, 'simple_action' => 'by_percent', 'discount_amount' => 10,
            'coupon_type' => 'none', 'websites' => ['uk'], 'customer_groups' => ['all']];
    }

    public function testPrepareDescribesTheRule(): void
    {
        $p = $this->target()->prepare($this->input(['conditions' => ['min_subtotal' => 50, 'skus_in_cart' => ['A', 'NOPE']]]));
        $text = implode(' ', $p['payload']['what_happens']);
        $this->assertStringContainsString('switched OFF', $text);
        $this->assertStringContainsString('subtotal >= 50', $text);
        $this->assertStringContainsString('Revert deletes the rule', $text);
        $this->assertStringContainsString('NOPE', $p['warnings'][0]);
        $this->assertSame(['A', 'NOPE'], $p['payload']['params']['skus_in_cart']);
    }

    public function testSpecificNeedsAFreeCode(): void
    {
        try {
            $this->target()->prepare($this->input(['coupon_type' => 'specific']));
            $this->fail('no code accepted');
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $this->assertStringContainsString('needs coupon_code', $e->getMessage());
        }
        $this->owner = 3;
        $this->expectExceptionMessage('already used by cart price rule #3');
        $this->target()->prepare($this->input(['coupon_type' => 'specific', 'coupon_code' => 'X']));
    }

    public function testPercentAndBuyXGetYChecks(): void
    {
        try {
            $this->target()->prepare($this->input(['discount_amount' => 120]));
            $this->fail('120% accepted');
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $this->assertStringContainsString('more than 100', $e->getMessage());
        }
        $this->expectExceptionMessage('discount_step');
        $this->target()->prepare($this->input(['simple_action' => 'buy_x_get_y', 'discount_amount' => 1]));
    }

    public function testStagingRefusesDates(): void
    {
        $this->expectExceptionMessage('Content Staging');
        $this->target(true)->prepare($this->input(['to_date' => '2030-01-01']));
    }

    public function testRevertDeletesAnUnchangedUnusedRule(): void
    {
        $t = $this->target();
        $snapshot = (new \ReflectionMethod($t, 'snapshot'))->invoke($t, 9);
        $out = $t->revertAction([], ['rule_id' => 9, 'snapshot' => json_decode((string)json_encode($snapshot), true)]);
        $this->assertSame(1, $this->deleted);
        $this->assertSame('Rule #9 deleted.', $out['note']);
    }

    public function testRevertRefusesAChangedRule(): void
    {
        $t = $this->target();
        $snapshot = (new \ReflectionMethod($t, 'snapshot'))->invoke($t, 9);
        $this->rule['name'] = 'Renamed';
        $this->couponCount = 5;
        try {
            $t->revertAction([], ['rule_id' => 9, 'snapshot' => $snapshot]);
            $this->fail('changed rule deleted');
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $this->assertStringContainsString('changed after it was created (name, coupons)', $e->getMessage());
        }
        $this->assertSame(0, $this->deleted);
    }

    public function testRevertRefusesAUsedRule(): void
    {
        $t = $this->target();
        $snapshot = (new \ReflectionMethod($t, 'snapshot'))->invoke($t, 9);
        $this->rule['times_used'] = 2;
        $this->expectExceptionMessage('used in orders');
        $t->revertAction([], ['rule_id' => 9, 'snapshot' => $snapshot]);
    }
}
