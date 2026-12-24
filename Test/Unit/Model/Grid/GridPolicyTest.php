<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Grid;

use Magento\Framework\AuthorizationInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Api\RoutePolicy;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Grid\GridPolicy;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

class GridPolicyTest extends TestCase
{
    private function grid(string $name, string $module = 'Amasty_Label', array $extra = []): array
    {
        return $extra + ['name' => $name, 'modules' => [$module], 'provider_module' => $module, 'providers' => [], 'acl' => [], 'pages' => []];
    }

    private function policy(array $allowed, bool $hidden = false, bool $enabled = true): GridPolicy
    {
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(static fn($r) => in_array($r, $allowed, true));
        $config = $this->createMock(Config::class);
        $config->method('isCustomerDataHidden')->willReturn($hidden);
        $routes = $this->createMock(RoutePolicy::class);
        $routes->method('isEnabledInStore')->willReturn($enabled);
        return new GridPolicy($authorization, $config, $routes, $this->createMock(PiiMasker::class));
    }

    public function testDeclaredPermissionDecides(): void
    {
        $grid = $this->grid('amasty_labels_listing', extra: ['acl' => ['A::labels']]);
        self::assertNull($this->policy(['A::labels'])->denialReason($grid));
        self::assertStringContainsString('A::labels', (string)$this->policy(['A::other'])->denialReason($grid));
    }

    public function testWithoutDeclaredPermissionThePageDecides(): void
    {
        $grid = $this->grid('amasty_labels_listing', extra: ['pages' => [['title' => '', 'resources' => []], ['title' => 'x', 'resources' => ['A::menu', 'A::page']]]]);
        self::assertNull($this->policy(['A::menu', 'A::page'])->denialReason($grid));
        self::assertStringContainsString('A::page', (string)$this->policy(['A::menu'])->denialReason($grid));
    }

    public function testUnknownPermissionNeedsFullAccess(): void
    {
        $grid = $this->grid('some_listing', extra: ['pages' => [['title' => '', 'resources' => []]]]);
        self::assertStringContainsString('full access', (string)$this->policy(['A::any'])->denialReason($grid));
        self::assertNull($this->policy(['Magento_Backend::all'])->denialReason($grid));
    }

    public function testNotEnabledInStore(): void
    {
        self::assertStringContainsString('GET /V1/admin-grid/x_listing', (string)$this->policy(['Magento_Backend::all'], false, false)->denialReason($this->grid('x_listing')));
    }

    /** @dataProvider blocked */
    public function testSecurityGridsAreNeverOffered(string $name, string $module, bool $blocked): void
    {
        self::assertSame($blocked, GridPolicy::isBlocked($this->grid($name, $module)));
    }

    public static function blocked(): array
    {
        return [
            ['login_as_customer_log_listing', 'Magento_LoginAsCustomerLog', true],
            ['sagepay_card_listing', 'Ebizmarts_SagePaySuite', true],
            ['vendor_api_keys_listing', 'Vendor_Module', true],
            ['oauth_token_grid', 'Vendor_Module', true],
            ['giftcard_product_listing', 'Vendor_Module', false],
            ['cms_page_listing', 'Magento_Cms', false],
        ];
    }

    /** @dataProvider people */
    public function testCustomerGrids(string $name, string $module, bool $customer): void
    {
        self::assertSame($customer, GridPolicy::isCustomerGrid($this->grid($name, $module)));
    }

    public static function people(): array
    {
        return [
            ['customer_listing', 'Magento_Customer', true],
            ['customer_group_listing', 'Magento_Customer', false],
            ['sales_order_grid', 'Magento_Sales', false],
            ['vendor_order_listing', 'Vendor_Orders', true],
            ['scandiweb_integrationlogs_listing', 'Scandiweb_Integrationlogs', true],
            ['media_gallery_category_listing', 'Magento_MediaGalleryCatalogUi', false],
            ['amasty_blog_posts_listing', 'Amasty_Blog', false],
            ['amasty_labels_listing', 'Amasty_Label', false],
        ];
    }

    public function testAColumnAddedByAnotherModuleDoesNotRefuseTheOrderGrid(): void
    {
        $grid = $this->grid('sales_order_grid', 'Magento_Sales', ['modules' => ['Magento_Sales', 'PayPal_Braintree']]);
        self::assertFalse(GridPolicy::isCustomerGrid($grid));
        self::assertFalse($this->policy([], true)->refusesPeople($grid, ['billing_name']));
    }

    public function testExtensionListOfPeopleIsRefusedWhenHidden(): void
    {
        $grid = $this->grid('vendor_things_listing');
        self::assertTrue($this->policy([], true)->refusesPeople($grid, ['id', 'email']));
        self::assertFalse($this->policy([], true)->refusesPeople($grid, ['id', 'name']));
        self::assertFalse($this->policy([], false)->refusesPeople($grid, ['id', 'email']));
    }

    public function testNameIsPersonalOnlyNextToPeopleColumns(): void
    {
        self::assertSame([], GridPolicy::personal(['id', 'name', 'status']));
        self::assertSame(['email', 'name'], GridPolicy::personal(['id', 'name', 'email']));
    }
}
