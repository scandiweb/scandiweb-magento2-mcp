<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Api;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Api\RoutePolicy;
use Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber;
use Scandiweb\Mcp\Tool\Api\ApiGet;

class SecurityGuardsTest extends TestCase
{
    public function testBridgeBodyCannotSetPasswordsOrRefundOnline(): void
    {
        $this->assertNotNull(RoutePolicy::bodyDenialReason(['customer' => ['id' => 5], 'passwordHash' => 'x']));
        $this->assertNotNull(RoutePolicy::bodyDenialReason(['customer' => ['password' => 'x']]));
        $this->assertNotNull(RoutePolicy::bodyDenialReason(['isOnline' => true]));
        $this->assertNotNull(RoutePolicy::bodyDenialReason(['arguments' => ['is_online' => '1']]));
        $this->assertNull(RoutePolicy::bodyDenialReason(['isOnline' => false, 'items' => [['order_item_id' => 1, 'qty' => 1]]]));
        $this->assertNull(RoutePolicy::bodyDenialReason(['product' => ['sku' => 'A', 'price' => 5]]));
    }

    public function testPersonalFiltersAndSortsAreFound(): void
    {
        $by = fn(string $field) => ['searchCriteria' => ['filterGroups' => [['filters' => [['field' => $field, 'value' => 'a%', 'condition_type' => 'like']]]]]];
        $this->assertSame('customer_email', ApiGet::personalFilter($by('customer_email')));
        $this->assertSame('lastname', ApiGet::personalFilter($by('lastname')));
        $this->assertSame('telephone', ApiGet::personalFilter(['searchCriteria' => ['sortOrders' => [['field' => 'telephone']]]]));
        $this->assertSame('email', ApiGet::personalFilter(['email' => 'x@y.z']));
        $this->assertNull(ApiGet::personalFilter($by('status')));
        $this->assertNull(ApiGet::personalFilter($by('grand_total')));
    }

    public function testScrubberMasksKeyValuePairsAndComments(): void
    {
        $out = (new SensitiveDataScrubber())->scrub([
            'payment_additional_info' => [['key' => 'cc_owner', 'value' => 'Jane Doe']],
            'status_histories' => [['comment' => 'Call Jane on 0711 555 1234', 'status' => 'pending']],
            'grand_total' => 10,
        ]);
        $this->assertSame('[redacted]', $out['payment_additional_info'][0]['value']);
        $this->assertSame('[redacted]', $out['status_histories'][0]['comment']);
        $this->assertSame('pending', $out['status_histories'][0]['status']);
        $this->assertSame(10, $out['grand_total']);
    }
}
