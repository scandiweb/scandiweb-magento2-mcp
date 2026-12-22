<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Audit;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber;

class SensitiveDataScrubberTest extends TestCase
{
    public function testMasksSensitiveKeysAndEmailsAnywhere(): void
    {
        $out = (new SensitiveDataScrubber())->scrub([
            'sku' => 'ABC-1',
            'filter' => ['email' => 'john@example.com', 'telephone' => '+371 2000000', 'note' => 'mail me at jane.doe@shop.lv'],
            'customer' => ['firstname' => 'John', 'lastname' => 'Smith', 'street' => ['Brivibas 1']],
            'password' => 'secret',
        ]);
        $json = json_encode($out);

        $this->assertSame('ABC-1', $out['sku']);
        foreach (['john@example.com', '2000000', 'jane.doe@shop.lv', 'John', 'Smith', 'Brivibas', 'secret'] as $leak) {
            $this->assertStringNotContainsString($leak, $json);
        }
    }

    public function testMasksOrderPaymentAndCustomerPersonalFields(): void
    {
        $order = [
            'increment_id' => '000000123',
            'grand_total' => 99.5,
            'store_name' => 'Main Website',
            'remote_ip' => '203.0.113.7',
            'x_forwarded_for' => '198.51.100.2',
            'customer_note' => 'Leave at the back door, Anna',
            'customer_dob' => '1980-02-03',
            'customer_prefix' => 'Dr',
            'customer_gender' => 2,
            'protect_code' => 'a1b2c3',
            'billing_address' => ['city' => 'Riga'],
            'extension_attributes' => ['company' => 'Anna SIA', 'vat_id' => 'LV400031', 'city' => 'Riga'],
            'payment' => ['method' => 'checkmo', 'cc_owner' => 'Anna Berzina', 'echeck_account_name' => 'A Berzina', 'cc_last4' => '1111'],
            'customer' => ['confirmation' => 'conf-key', 'custom_attributes' => [
                ['attribute_code' => 'mobile', 'value' => '+37120000000'],
                ['attribute_code' => 'loyalty_level', 'value' => 'gold'],
            ]],
        ];
        $out = (new SensitiveDataScrubber())->scrub($order);
        $json = json_encode($out);

        foreach (['203.0.113.7', '198.51.100.2', 'back door', '1980-02-03', 'Dr', 'a1b2c3', 'Anna', 'LV400031', 'Berzina', '1111', 'conf-key', '37120000000'] as $leak) {
            $this->assertStringNotContainsString($leak, $json, $leak);
        }
        $this->assertSame('000000123', $out['increment_id']);
        $this->assertSame(99.5, $out['grand_total']);
        $this->assertSame('Main Website', $out['store_name']);
        $this->assertSame('Riga', $out['extension_attributes']['city']);
        $this->assertSame('checkmo', $out['payment']['method']);
        $this->assertSame('mobile', $out['customer']['custom_attributes'][0]['attribute_code']);
        $this->assertSame('gold', $out['customer']['custom_attributes'][1]['value']);
    }

    public function testHidesTextTypedIntoProductOptions(): void
    {
        $out = (new SensitiveDataScrubber())->scrub(['custom_options' => [
            ['option_id' => '5', 'option_value' => 'For Anna'], ['option_id' => '6', 'option_value' => '12,13'], ['option_id' => '7', 'option_value' => '20000000'],
        ], 'configurable_item_options' => [['option_id' => '93', 'option_value' => 49]]]);
        $this->assertSame(['[redacted]', '12,13', '[redacted]'], array_column($out['custom_options'], 'option_value'));
        $this->assertSame(49, $out['configurable_item_options'][0]['option_value']);
    }
}
