<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use Magento\CatalogRule\Api\CatalogRuleRepositoryInterface;
use Magento\CatalogRule\Model\Rule;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\Target\CatalogRuleTarget;
use Scandiweb\Mcp\Model\Promo\Promo;

class CatalogRuleTargetTest extends TestCase
{
    private int $saves = 0;
    private int $applies = 0;

    private function target(Rule $rule): CatalogRuleTarget
    {
        $promo = $this->createMock(Promo::class);
        $promo->method('catalogStaging')->willReturn(false);
        $promo->method('catalogRule')->willReturn($rule);
        $repo = $this->createMock(CatalogRuleRepositoryInterface::class);
        $repo->method('save')->willReturnCallback(function ($r) {
            $this->saves++;
            return $r;
        });
        $promo->method('catalogRepository')->willReturn($repo);
        $promo->method('applyCatalogRules')->willReturnCallback(function () {
            $this->applies++;
            return 'Applied like the admin "Save and Apply".';
        });
        $promo->method('websiteNames')->willReturn(['uk']);
        $promo->method('groupNames')->willReturn(['General']);
        return new CatalogRuleTarget($promo);
    }

    private function rule(array $data): Rule
    {
        $rule = $this->getMockBuilder(Rule::class)->disableOriginalConstructor()
            ->onlyMethods(['getConditions', 'getWebsiteIds', 'getCustomerGroupIds'])->getMock();
        $rule->method('getWebsiteIds')->willReturn([2]);
        $rule->method('getCustomerGroupIds')->willReturn([1]);
        $rule->setData($data);
        return $rule;
    }

    public function testApplySavesThenAppliesAndKeepsTheNote(): void
    {
        $rule = $this->rule(['rule_id' => 3, 'name' => 'Sale', 'is_active' => 0, 'simple_action' => 'by_percent', 'discount_amount' => 10]);
        $t = $this->target($rule);
        $this->assertFalse($t->load('3', null)['values']['is_active']);
        $t->apply('3', null, ['is_active' => true, 'to_date' => null]);
        $this->assertSame(1, $rule->getData('is_active'));
        $this->assertNull($rule->getData('to_date'));
        $this->assertSame([1, 1], [$this->saves, $this->applies]);
        $this->assertStringContainsString('Save and Apply', (string)$t->lastNote());
    }

    public function testPercentOver100Refused(): void
    {
        $t = $this->target($this->rule(['rule_id' => 3, 'simple_action' => 'to_percent']));
        $t->load('3', null);
        $this->expectExceptionMessage('more than 100');
        $t->check(['discount_amount' => 101.0], ['discount_amount' => 101.0]);
    }

    public function testCheckAlwaysSaysPricesFollowTheIndex(): void
    {
        $t = $this->target($this->rule(['rule_id' => 3, 'simple_action' => 'by_percent']));
        $t->load('3', null);
        $w = $t->check(['discount_amount' => 5.0], ['discount_amount' => 5.0]);
        $this->assertStringContainsString('catalog rule index', end($w));
    }
}
