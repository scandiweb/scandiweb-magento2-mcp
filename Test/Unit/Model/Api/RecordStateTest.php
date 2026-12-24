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
use Scandiweb\Mcp\Model\Api\RecordState;
use Scandiweb\Mcp\Model\Api\RouteCatalog;
use Scandiweb\Mcp\Model\Api\RouteExecutor;
use Scandiweb\Mcp\Model\Api\RoutePolicy;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Config;

class RecordStateTest extends TestCase
{
    private const RATE = 'Magento\\Tax\\Api\\Data\\TaxRateInterface';
    private const PRODUCT = 'Magento\\Catalog\\Api\\Data\\ProductInterface';

    private RouteCatalog $catalog;

    private function state(array $record, array $acl = ['tax', 'products']): RecordState
    {
        $r = fn($class, $method, $acl) => ['service' => ['class' => $class, 'method' => $method], 'resources' => [$acl => true]];
        $config = $this->createMock(WebapiConfig::class);
        $config->method('getServices')->willReturn(['routes' => [
            '/V1/taxRates' => ['PUT' => $r('Rates', 'save', 'tax'), 'POST' => $r('Rates', 'save', 'tax')],
            '/V1/taxRates/:rateId' => ['GET' => $r('Rates', 'get', 'tax'), 'DELETE' => $r('Rates', 'deleteById', 'tax')],
            '/V1/products/:sku' => ['GET' => $r('Products', 'get', 'products'), 'PUT' => $r('Products', 'save', 'products'), 'DELETE' => $r('Products', 'deleteById', 'products')],
            '/V1/products' => ['POST' => $r('Products', 'save', 'products')],
            '/V1/products/:sku/move' => ['PUT' => $r('Products', 'move', 'products'), 'GET' => $r('Products', 'get', 'products')],
        ]]);
        $map = $this->createMock(MethodsMap::class);
        $map->method('getMethodReturnType')->willReturnCallback(fn($c, $m) => $m === 'get' ? '\\' . ($c === 'Rates' ? self::RATE : self::PRODUCT) : 'bool');
        $map->method('getMethodParams')->willReturnCallback(fn($c, $m) => $m === 'save' ? [[
            MethodsMap::METHOD_META_NAME => $c === 'Rates' ? 'taxRate' : 'product',
            MethodsMap::METHOD_META_TYPE => $c === 'Rates' ? self::RATE : self::PRODUCT,
            MethodsMap::METHOD_META_HAS_DEFAULT_VALUE => false,
        ]] : []);
        $auth = $this->createMock(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturnCallback(fn($a) => in_array($a, $acl, true));
        $settings = $this->createMock(Config::class);
        $settings->method('isApiBridgeEnabled')->willReturn(true);
        $settings->method('getApiBridgeAllowedRoutes')->willReturn(['* *']);
        $executor = $this->createMock(RouteExecutor::class);
        $executor->method('execute')->willReturn($record);
        $scope = $this->createMock(CatalogScope::class);
        $scope->method('run')->willReturnCallback(fn($fn) => $fn());
        $this->catalog = new RouteCatalog($config, $map);
        return new RecordState($this->catalog, new RoutePolicy($auth, $settings), $executor, $scope);
    }

    private function read(RecordState $state, string $method, string $path, array $body): ?array
    {
        return $state->current($this->catalog->match($method, $path)['route'], $path, $body, 0);
    }

    public function testReadsOnlyWhatIsSentAlsoWhenTheIdIsInTheBody(): void
    {
        $state = $this->state(['id' => 3, 'code' => 'US', 'rate' => 8.25]);
        $body = ['taxRate' => ['id' => 3, 'rate' => 9]];
        $before = $this->read($state, 'PUT', '/V1/taxRates', $body);
        $this->assertSame(['taxRate' => ['id' => 3, 'rate' => 8.25]], $before);
        $this->assertSame(['rate'], RecordState::changedFields($before, $body));
        $this->assertSame(['taxRate' => ['id' => 3, 'rate' => 8.25]], RecordState::undoBody($body, $before));
    }

    public function testCustomAttributesByCode(): void
    {
        $state = $this->state(['sku' => 'A', 'custom_attributes' => [['attribute_code' => 'color', 'value' => '5'], ['attribute_code' => 'size', 'value' => '1']]]);
        $body = ['product' => ['custom_attributes' => [['attribute_code' => 'color', 'value' => '6'], ['attribute_code' => 'note', 'value' => 'x']]], 'saveOptions' => true];
        $before = $this->read($state, 'PUT', '/V1/products/A', $body);
        $this->assertSame([['attribute_code' => 'color', 'value' => '5'], ['attribute_code' => 'note', 'value' => '']], $before['product']['custom_attributes']);
        $this->assertSame(['color', 'note'], RecordState::changedFields($before, $body));
        $this->assertTrue(RecordState::undoBody($body, $before)['saveOptions']);
    }

    public function testFieldsTheSaveResetOnItsOwn(): void
    {
        $body = ['attribute' => ['label' => 'New', 'customAttributes' => [['attribute_code' => 'a', 'value' => '2']]]];
        $old = ['label' => 'Old', 'apply_to' => ['simple'], 'updated_at' => '1', 'custom_attributes' => [['attribute_code' => 'a', 'value' => '1'], ['attribute_code' => 'b', 'value' => '1']]];
        $new = ['label' => 'New', 'apply_to' => [], 'updated_at' => '2', 'custom_attributes' => [['attribute_code' => 'a', 'value' => '2']]];
        $side = RecordState::sideEffects($body, ['attribute' => $old], ['attribute' => $new]);
        $this->assertSame(['attribute' => ['apply_to' => ['simple'], 'custom_attributes' => [['attribute_code' => 'b', 'value' => '1']]]], $side);

        $undo = RecordState::undoBody(['p' => ['label' => 'New']], ['p' => ['label' => 'Old']], ['p' => ['apply_to' => ['simple']]]);
        $this->assertSame(['p' => ['label' => 'Old', 'apply_to' => ['simple']]], $undo);

        $send = RecordState::withOtherFields(['p' => ['frontendLabel' => 'Old']], ['p' => ['frontend_label' => 'New', 'is_searchable' => '1', 'options' => [1], 'updated_at' => '2', 'note' => null]]);
        $this->assertSame(['p' => ['frontendLabel' => 'Old', 'is_searchable' => '1']], $send);
    }

    public function testPersonalFieldsAreNamedWhateverTheirValue(): void
    {
        $this->assertSame(['firstname', 'email'], RecordState::personalFields(['customer' => ['id' => 1, 'firstname' => 'A', 'email' => 'b@example.com', 'group_id' => 1]]));
    }

    public function testNotReadable(): void
    {
        $this->assertNull($this->read($this->state(['id' => 3], []), 'PUT', '/V1/taxRates', ['taxRate' => ['id' => 3, 'rate' => 9]]));
        $this->assertNull($this->read($this->state(['id' => 3]), 'PUT', '/V1/taxRates', ['taxRate' => ['rate' => 9]]));
        $this->assertNull($this->read($this->state(['id' => 3]), 'POST', '/V1/taxRates', ['taxRate' => ['id' => 3, 'rate' => 9]]));
        $this->assertNull($this->read($this->state(['sku' => 'A']), 'PUT', '/V1/products/A/move', ['parentId' => 3]));
    }

    public function testDeletedRecordIsCreatedAgainOnlyWhenNothingIsLost(): void
    {
        $record = ['id' => 3, 'code' => 'US', 'rate' => 8.25, 'zip_from' => null, 'region_id' => 7];
        $state = $this->state($record);
        $route = $this->catalog->match('DELETE', '/V1/taxRates/3')['route'];
        $this->assertSame($record, $state->current($route, '/V1/taxRates/3', [], 0));
        $again = $state->recreate($route, '/V1/taxRates/3', $record);
        $this->assertSame('/V1/taxRates', $again['route']['url']);
        $this->assertSame(['taxRate' => ['code' => 'US', 'rate' => 8.25, 'region_id' => 7]], $again['body']);

        $product = $this->catalog->match('DELETE', '/V1/products/A')['route'];
        $this->assertNull($state->recreate($product, '/V1/products/A', ['sku' => 'A']));
    }

    /** @dataProvider pairs */
    public function testSame(mixed $a, mixed $b, bool $same): void
    {
        $this->assertSame($same, RecordState::same($a, $b));
    }

    public static function pairs(): array
    {
        return [
            ['10.0000', 10, true], [true, '1', true], [false, 0, true], [null, '', true], [null, [], true],
            ['007', '7', false], ['a', 'b', false], [null, 0, false], [[1, 2], ['1', '2'], true], [[1, 2], [2, 1], false],
            [['a' => 1], ['a' => 1, 'b' => 2], false], [[1], null, false],
        ];
    }
}
