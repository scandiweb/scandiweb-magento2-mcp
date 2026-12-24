<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Privacy;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Privacy\UnknownFields;

class UnknownFieldsTest extends TestCase
{
    public function testUnknownTextInAnExtensionRecordAboutAPersonIsHeldBack(): void
    {
        $row = UnknownFields::hide(['items' => [[
            'entity_id' => 7, 'order_id' => 12, 'delivery_wish' => 'Ring at Jane Smith', 'extra' => '29123456', 'pin' => 29123456,
            'status' => 'pending', 'slot' => '2026-12-24 10:00:00', 'price' => '12.50', 'done' => false, 'nested' => ['note' => 'call Jane'],
        ]]], true)['items'][0];
        self::assertSame(UnknownFields::HIDDEN, $row['delivery_wish']);
        self::assertSame(UnknownFields::HIDDEN, $row['extra']);
        self::assertSame(UnknownFields::HIDDEN, $row['pin']);
        self::assertSame(UnknownFields::HIDDEN, $row['nested']['note']);
        self::assertSame([7, 12, 'pending', '2026-12-24 10:00:00', '12.50', false], [$row['entity_id'], $row['order_id'], $row['status'], $row['slot'], $row['price'], $row['done']]);
    }

    public function testRecordsAboutThingsStayReadable(): void
    {
        $rule = ['rule_id' => 1, 'name' => 'Heavy goods', 'carriers' => 'dpd,ups', 'conditions' => 'weight over 20'];
        self::assertSame(['items' => [$rule]], UnknownFields::hide(['items' => [$rule]], true));
    }

    public function testMagentoFieldsStayButAddedOnesAreJudged(): void
    {
        $order = UnknownFields::hide([
            'customer_id' => 5, 'shipping_description' => 'DPD courier',
            'extension_attributes' => ['delivery_wish' => 'Ring at Jane'],
            'custom_attributes' => [['attribute_code' => 'passport', 'value' => 'LV123'], ['attribute_code' => 'loyalty_status', 'value' => 'gold']],
        ], false);
        self::assertSame('DPD courier', $order['shipping_description']);
        self::assertSame(UnknownFields::HIDDEN, $order['extension_attributes']['delivery_wish']);
        self::assertSame(['attribute_code' => 'passport', 'value' => UnknownFields::HIDDEN], $order['custom_attributes'][0]);
        self::assertSame('gold', $order['custom_attributes'][1]['value']);
        $product = ['sku' => 'A', 'name' => 'Shirt', 'custom_attributes' => [['attribute_code' => 'fabric', 'value' => 'cotton']]];
        self::assertSame($product, UnknownFields::hide($product, false));
    }

    public function testAlreadyRedactedStays(): void
    {
        self::assertSame(['email' => '[redacted]'], UnknownFields::hide(['email' => '[redacted]'], true));
        self::assertSame('x', UnknownFields::hide('x', true));
    }
}
