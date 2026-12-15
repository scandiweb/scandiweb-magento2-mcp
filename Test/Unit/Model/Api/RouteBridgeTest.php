<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Api;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Reflection\MethodsMap;
use Magento\Webapi\Model\Config as WebapiConfig;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Api\RouteCatalog;
use Scandiweb\Mcp\Model\Api\RoutePolicy;
use Scandiweb\Mcp\Model\Config;

class RouteBridgeTest extends TestCase
{
    private function catalog(): RouteCatalog
    {
        $r = fn($class, $method, $res, $params = []) => ['service' => ['class' => $class, 'method' => $method], 'resources' => array_fill_keys($res, true), 'parameters' => $params];
        $config = $this->createMock(WebapiConfig::class);
        $config->method('getServices')->willReturn(['routes' => [
            '/V1/products/:sku' => ['GET' => $r('Magento\\Catalog\\Api\\ProductRepositoryInterface', 'get', ['Magento_Catalog::products']),
                'PUT' => $r('Magento\\Catalog\\Api\\ProductRepositoryInterface', 'save', ['Magento_Catalog::products'])],
            '/V1/products/attributes' => ['GET' => $r('Magento\\Catalog\\Api\\ProductAttributeRepositoryInterface', 'getList', ['Magento_Catalog::attributes_attributes'])],
            '/V1/salesRules' => ['POST' => $r('Magento\\SalesRule\\Api\\RuleRepositoryInterface', 'save', ['Magento_SalesRule::quote'])],
            '/V1/integration/admin/token' => ['POST' => $r('Magento\\Integration\\Api\\AdminTokenServiceInterface', 'createAdminAccessToken', ['anonymous'])],
            '/V1/customers/me' => ['GET' => $r('Magento\\Customer\\Api\\CustomerRepositoryInterface', 'getById', ['self'], ['customerId' => []])],
            '/V1/customers' => ['POST' => $r('Magento\\Customer\\Api\\AccountManagementInterface', 'createAccount', ['anonymous'])],
            '/V1/webhooks/subscribe' => ['POST' => $r('Magento\\AdobeCommerceWebhooksSubscriber\\Api\\SubscriberInterface', 'subscribe', ['Magento_AdobeCommerceWebhooksSubscriber::webhooks'])],
            '/V1/directory/currency' => ['GET' => $r('Magento\\Directory\\Api\\CurrencyInformationAcquirerInterface', 'getCurrencyInfo', ['anonymous'])],
        ]]);
        return new RouteCatalog($config, $this->createMock(MethodsMap::class));
    }

    private function policy(array $allowed, array $acl = ['Magento_Catalog::products', 'Magento_SalesRule::quote'], bool $enabled = true): RoutePolicy
    {
        $auth = $this->createMock(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturnCallback(fn($r) => in_array($r, $acl, true));
        $config = $this->createMock(Config::class);
        $config->method('isApiBridgeEnabled')->willReturn($enabled);
        $config->method('getApiBridgeAllowedRoutes')->willReturn($allowed);
        return new RoutePolicy($auth, $config);
    }

    public function testMatchPrefersLiteralSegments(): void
    {
        $c = $this->catalog();
        $m = $c->match('GET', '/V1/products/attributes');
        $this->assertSame('/V1/products/attributes', $m['route']['url']);
        $m = $c->match('GET', '/V1/products/ABC%2F1');
        $this->assertSame('/V1/products/:sku', $m['route']['url']);
        $this->assertSame(['sku' => 'ABC/1'], $m['path_params']);
        $this->assertNull($c->match('DELETE', '/V1/products/ABC'));
        $this->assertNull($c->match('GET', '/V1/nothing'));
    }

    public function testBlocklistAndStoreRules(): void
    {
        $c = $this->catalog();
        $p = $this->policy(['GET *', 'POST /V1/salesRules']);
        $route = fn($m, $u) => $c->match($m, $u)['route'];

        $this->assertNull($p->denialReason($route('GET', '/V1/products/X')));
        $this->assertNull($p->denialReason($route('POST', '/V1/salesRules')));
        $this->assertStringContainsString('not enabled', $p->denialReason($route('PUT', '/V1/products/X')));
        $this->assertStringContainsString('never', $p->denialReason($route('POST', '/V1/integration/admin/token')));
        $this->assertNotNull($p->denialReason($route('GET', '/V1/customers/me')), 'customer-own route blocked');
        $this->assertStringContainsString('Anonymous write', $p->denialReason($route('POST', '/V1/customers')));
        $this->assertNull($p->denialReason($route('GET', '/V1/directory/currency')), 'anonymous reads are fine');
        $this->assertStringContainsString('never', $p->denialReason($route('POST', '/V1/webhooks/subscribe')), 'webhooks can exfiltrate data');
    }

    public function testRouteAclIsEnforced(): void
    {
        $c = $this->catalog();
        $p = $this->policy(['* *'], ['Magento_Catalog::products']);
        $this->assertStringContainsString('Magento_SalesRule::quote', $p->denialReason($c->match('POST', '/V1/salesRules')['route']));
    }

    public function testBridgeOffDeniesEverything(): void
    {
        $c = $this->catalog();
        $this->assertStringContainsString('switched off', $this->policy(['* *'], ['Magento_Catalog::products'], false)->denialReason($c->match('GET', '/V1/products/X')['route']));
    }
}
