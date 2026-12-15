<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Promo;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Promo\ConditionText;

class ConditionTextTest extends TestCase
{
    private const C = 'Magento\SalesRule\Model\Rule\Condition\\';

    public function testEmptyRootSaysNone(): void
    {
        $root = ['condition_type' => self::C . 'Combine', 'aggregator_type' => 'all', 'value' => true];
        $this->assertSame('none (applies to everything)', ConditionText::render($root));
        $this->assertSame(0, ConditionText::count($root));
    }

    public function testServiceContractShape(): void
    {
        $root = ['condition_type' => self::C . 'Combine', 'aggregator_type' => 'all', 'value' => '1', 'conditions' => [
            ['condition_type' => self::C . 'Address', 'attribute_name' => 'base_subtotal', 'operator' => '>=', 'value' => '100'],
            ['condition_type' => self::C . 'Product\Found', 'aggregator_type' => 'all', 'value' => '1', 'conditions' => [
                ['condition_type' => self::C . 'Product', 'attribute_name' => 'sku', 'operator' => '()', 'value' => 'A, B'],
            ]],
        ]];
        $this->assertSame('ALL of these are true: (subtotal >= 100; cart has an item with ALL of: (product sku is one of A, B))', ConditionText::render($root));
        $this->assertSame(3, ConditionText::count($root));
    }

    public function testModelShapeWithSingleChild(): void
    {
        $root = ['type' => 'Magento\CatalogRule\Model\Rule\Condition\Combine', 'aggregator' => 'any', 'value' => '1', 'conditions' => [
            ['type' => 'Magento\CatalogRule\Model\Rule\Condition\Product', 'attribute' => 'category_ids', 'operator' => '==', 'value' => '12'],
        ]];
        $this->assertSame('product category_ids is 12', ConditionText::render($root));
    }

    public function testFalseAggregatorIsShown(): void
    {
        $root = ['type' => self::C . 'Combine', 'aggregator' => 'all', 'value' => '0', 'conditions' => [
            ['type' => self::C . 'Address', 'attribute' => 'country_id', 'operator' => '==', 'value' => 'GB'],
        ]];
        $this->assertSame('ALL of these are false: (shipping country is GB)', ConditionText::render($root));
    }
}
