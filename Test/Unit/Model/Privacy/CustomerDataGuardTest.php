<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Privacy;

use Magento\Framework\AuthorizationInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Privacy\CustomerDataGuard;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

class CustomerDataGuardTest extends TestCase
{
    private function guard(bool $on): CustomerDataGuard
    {
        $config = $this->createMock(Config::class);
        $config->method('isCustomerDataHidden')->willReturn($on);
        return new CustomerDataGuard($config);
    }

    private function fullAdminMasker(bool $on): PiiMasker
    {
        $auth = $this->createMock(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturn(true);
        return new PiiMasker($auth, $this->guard($on));
    }

    public function testTheSwitchOverridesAFullAdminRole(): void
    {
        $pii = $this->fullAdminMasker(true);
        $this->assertFalse($pii->canSeePii());
        $this->assertSame('[hidden]', $pii->email('anna@example.nl'));
        $this->assertSame('[hidden]', $pii->name('Anna de Vries'));
        $this->assertSame('[hidden]', $pii->phone('+371 20000000'));
        $this->assertSame('[hidden]', $pii->comment('Call Anna, she lives on Main St'));
        $this->assertSame(['country_id' => 'NL', 'hidden' => true], $pii->address(['street' => ['Main St 1'], 'city' => 'Utrecht', 'postcode' => '3511', 'country_id' => 'NL']));
        $this->assertNull($pii->email(null));
    }

    public function testSwitchedOffTheRoleDecides(): void
    {
        $this->assertTrue($this->fullAdminMasker(false)->canSeePii());
        $this->assertNull($this->guard(false)->toolReason('customer_get'));
    }

    public function testCustomerToolsAndLogsAreOff(): void
    {
        $guard = $this->guard(true);
        foreach (['customer_search', 'customer_get', 'customer_delete', 'customer_address_add', 'sales_order_address_update', 'health_log_read'] as $tool) {
            $this->assertNotNull($guard->toolReason($tool), $tool);
        }
        foreach (['sales_order_get', 'catalog_product_update', 'report_store_overview', 'promo_cart_rule_search'] as $tool) {
            $this->assertNull($guard->toolReason($tool), $tool);
        }
    }

    /** @dataProvider routes */
    public function testRestRoutes(bool $blocked, string $url, string $class): void
    {
        $this->assertSame($blocked, CustomerDataGuard::isCustomerRoute(['url' => $url, 'class' => $class]));
    }

    public static function routes(): array
    {
        return [
            [true, '/V1/customers/search', 'Magento\Customer\Api\CustomerRepositoryInterface'],
            [true, '/V1/carts/:cartId', 'Magento\Quote\Api\CartRepositoryInterface'],
            [true, '/V1/orders/:parent_id', 'Magento\Sales\Api\OrderAddressRepositoryInterface'],
            [true, '/V1/company/:companyId', 'Magento\Company\Api\CompanyRepositoryInterface'],
            [true, '/V1/returns', 'Magento\Rma\Api\RmaRepositoryInterface'],
            [true, '/V1/acme/orders', 'Acme\Erp\Api\OrderInterface'],
            [false, '/V1/customerGroups/search', 'Magento\Customer\Api\GroupRepositoryInterface'],
            [false, '/V1/orders', 'Magento\Sales\Api\OrderRepositoryInterface'],
            [false, '/V1/products', 'Magento\Catalog\Api\ProductRepositoryInterface'],
            [false, '/V1/directory/countries', 'Magento\Directory\Api\CountryInformationAcquirerInterface'],
            [false, '/V1/salesRules/search', 'Magento\SalesRule\Api\RuleRepositoryInterface'],
            [false, '/V1/acme/labels', 'Acme\Labels\Api\LabelInterface'],
        ];
    }

    public function testRestResultsLoseNamesUnderEveryUsualKey(): void
    {
        $out = (new SensitiveDataScrubber())->scrub(['customer_name' => 'Anna', 'billing_name' => 'Anna', 'nickname' => 'Anna', 'grand_total' => 5, 'store_name' => 'Main']);
        $this->assertSame(['customer_name' => '[redacted]', 'billing_name' => '[redacted]', 'nickname' => '[redacted]', 'grand_total' => 5, 'store_name' => 'Main'], $out);
    }
}
