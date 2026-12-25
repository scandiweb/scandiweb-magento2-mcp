<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Acl;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Acl\ApiScope;
use Scandiweb\Mcp\Model\Acl\RoleScope;
use Scandiweb\Mcp\Model\Acl\ScopeRules;
use Scandiweb\Mcp\Model\Api\RecordState;
use Scandiweb\Mcp\Model\Api\RouteCatalog;
use Scandiweb\Mcp\Model\Promo\Promo;

class ApiScopeTest extends TestCase
{
    /** order => store; the other tables answer the same way */
    private const PLACES = [21 => '2', 27 => '3'];
    private const PRODUCTS = ['uk' => [10, [2]], 'both' => [11, [2, 3]], 'roi' => [12, [3]]];

    private ?array $current = null;

    private function uk(): RoleScope
    {
        return RoleScope::limited([2], [], [2 => ['website_id' => 2, 'group_id' => 2], 3 => ['website_id' => 3, 'group_id' => 3]],
            [2 => ['website_id' => 2, 'root_category_id' => 2], 3 => ['website_id' => 3, 'root_category_id' => 2]]);
    }

    private function api(array $fields = []): ApiScope
    {
        $rules = $this->getMockBuilder(ScopeRules::class)->disableOriginalConstructor()
            ->onlyMethods(['productWebsiteIds', 'productIdBySku', 'categoryPath', 'cmsStoreIds', 'assertProductChange', 'storeWebsiteId', 'allowedSources'])->getMock();
        $rules->method('productIdBySku')->willReturnCallback(static fn($sku) => self::PRODUCTS[$sku][0] ?? throw new LocalizedException(__('No product %1', $sku)));
        $rules->method('productWebsiteIds')->willReturnCallback(static fn($id) => array_column(self::PRODUCTS, 1, 0)[$id] ?? []);
        $rules->method('categoryPath')->willReturn('1/2/15');
        $rules->method('storeWebsiteId')->willReturnCallback(static fn($id) => $id);
        $select = $this->createMock(Select::class);
        $id = 0;
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnCallback(function ($sql, $value) use ($select, &$id) {
            $id = $value;
            return $select;
        });
        $connection = $this->createMock(Mysql::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturnCallback(function () use (&$id) {
            return self::PLACES[$id] ?? false;
        });
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $catalog = $this->createMock(RouteCatalog::class);
        $catalog->method('returnType')->willReturn('Acme\Api\Data\ThingInterface');
        $catalog->method('fields')->willReturn($fields);
        $records = $this->createMock(RecordState::class);
        $records->method('current')->willReturnCallback(fn() => $this->current);
        $records->method('full')->willReturnCallback(fn() => $this->current === null ? null : ['thing' => $this->current]);
        $promo = $this->createMock(Promo::class);
        $promo->method('cartRule')->willReturnCallback(static fn($rule) => new \Magento\Framework\DataObject(['website_ids' => $rule === 7 ? [2] : [2, 3]]));
        return new ApiScope($rules, $catalog, $records, $resource, $promo);
    }

    private function match(string $method, string $url, array $params = [], string $class = 'Magento\X'): array
    {
        return ['route' => ['method' => $method, 'url' => $url, 'class' => $class, 'service_method' => 'x', 'resources' => []], 'path_params' => $params];
    }

    private function refused(callable $call, string $why): void
    {
        try {
            $call();
        } catch (LocalizedException $e) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail('accepted: ' . $why);
    }

    public function testSearchGetsTheWebsiteFilterWhateverTheSpelling(): void
    {
        $orders = $this->match('GET', '/V1/orders');
        foreach (['searchCriteria', 'search_criteria', 'SearchCriteria'] as $name) {
            foreach (['filterGroups', 'filter_groups', 'filtergroups'] as $groups) {
                $query = $this->api()->prepareRead($this->uk(), $orders, [$name => [$groups => [['filters' => [['field' => 'status', 'value' => 'new']]]], 'pageSize' => 5]]);
                $this->assertSame(['searchCriteria'], array_keys($query));
                $this->assertSame(['pageSize', 'filterGroups'], array_keys($query['searchCriteria']));
                $this->assertSame(['field' => 'store_id', 'condition_type' => 'in', 'value' => '2'], $query['searchCriteria']['filterGroups'][1]['filters'][0]);
            }
        }
        $this->refused(fn() => $this->api()->prepareRead($this->uk(), $orders, ['searchCriteria' => ['filterGroups' => [], 'filter_groups' => []]]), 'two filter lists');
        $this->refused(fn() => $this->api()->prepareRead($this->uk(), $orders, ['searchCriteria' => ['a' => 1], 'search_criteria' => ['a' => 1]]), 'two criteria');
    }

    public function testOneRecordOfAnotherWebsiteIsRefused(): void
    {
        $order = fn(int $id) => $this->api()->prepareRead($this->uk(), $this->match('GET', '/V1/orders/:id', ['id' => (string)$id]), []);
        $this->assertSame([], $order(21));
        $this->refused(fn() => $order(27), 'order of another store view');
        $product = $this->match('GET', '/V1/products/:sku', ['sku' => 'both']);
        $this->assertSame(['storeId' => 2], $this->api()->prepareRead($this->uk(), $product, ['storeId' => 2]));
        foreach (['storeId', 'store_id'] as $name) {
            $this->refused(fn() => $this->api()->prepareRead($this->uk(), $product, [$name => 3]), 'values of another store view');
        }
        $this->refused(fn() => $this->api()->prepareRead($this->uk(), $this->match('GET', '/V1/products/:sku', ['sku' => 'roi']), []), 'product of another website');
    }

    public function testRowsAndNestedRowsOfOthersAreLeftOut(): void
    {
        [$out] = $this->api()->filterRead($this->uk(), $this->match('GET', '/V1/orders')['route'], ['items' => [['entity_id' => 21], ['entity_id' => 27], ['entity_id' => 99]], 'total_count' => 1]);
        $this->assertSame([['entity_id' => 21]], $out['items']);
        [$out] = $this->api()->filterRead($this->uk(), $this->match('GET', '/V1/products/:sku')['route'],
            ['sku' => 'both', 'tier_prices' => [['value' => 1, 'extension_attributes' => ['website_ids' => [3]]], ['value' => 2, 'website_id' => 0], ['value' => 3, 'store_id' => 3]]]);
        $this->assertSame([['value' => 2, 'website_id' => 0]], $out['tier_prices']);
    }

    public function testExtensionDataMustSayWhereItBelongs(): void
    {
        $route = $this->match('GET', '/V1/acme/things', [], 'Acme\X')['route'];
        $this->assertNotNull($this->api(['id' => 'int'])->denialReason($this->uk(), $route));
        $api = $this->api(['id' => 'int', 'store_ids' => 'string']);
        $this->assertNull($api->denialReason($this->uk(), $route));
        [$out, $note] = $api->filterRead($this->uk(), $route, ['items' => [['id' => 1, 'store_ids' => '2,3'], ['id' => 2, 'store_ids' => '3'], ['id' => 3, 'store_ids' => '0']], 'total_count' => 3]);
        $this->assertSame([1, 3], array_column($out['items'], 'id'));
        $this->assertArrayNotHasKey('total_count', $out, 'the count would tell about the others');
        $this->assertSame(ApiScope::LIST_NOTE, $note);
        $this->refused(fn() => $api->filterRead($this->uk(), $route, [['id' => 1]]), 'a row that does not say');
        $this->assertNull($api->denialReason(RoleScope::all(), $route));
    }

    /** @return array<string, array{0: bool, 1: string, 2: string, 3: array, 4: array}> */
    public function writes(): array
    {
        $rule = ['ruleId' => '7'];
        return [
            'own product websites' => [true, 'PUT', '/V1/products/:sku', ['sku' => 'uk'], ['product' => ['price' => 1, 'extension_attributes' => ['website_ids' => [2]]]]],
            'product to another website' => [false, 'PUT', '/V1/products/:sku', ['sku' => 'uk'], ['product' => ['extension_attributes' => ['website_ids' => [2, 3]]]]],
            'the same in another spelling' => [false, 'PUT', '/V1/products/:sku', ['sku' => 'uk'], ['product' => ['extensionAttributes' => ['websiteIds' => [3]]]]],
            'the same without separators' => [false, 'PUT', '/V1/products/:sku', ['sku' => 'uk'], ['product' => ['extensionattributes' => ['websiteids' => [3]]]]],
            'one field in two spellings' => [false, 'PUT', '/V1/products/:sku', ['sku' => 'uk'], ['product' => ['extension_attributes' => ['website_ids' => [2], 'websiteIds' => [3]]]]],
            'body names another product' => [false, 'PUT', '/V1/products/:sku', ['sku' => 'uk'], ['product' => ['id' => 12, 'price' => 1]]],
            'unknown product field' => [false, 'PUT', '/V1/products/:sku', ['sku' => 'uk'], ['product' => ['surprise' => 1]]],
            'delete a shared product' => [false, 'DELETE', '/V1/products/:sku', ['sku' => 'both'], []],
            'delete an own product' => [true, 'DELETE', '/V1/products/:sku', ['sku' => 'uk'], []],
            'own order' => [true, 'POST', '/V1/orders/:id/hold', ['id' => '21'], []],
            'order of others' => [false, 'POST', '/V1/orders/:id/hold', ['id' => '27'], []],
            'comment on another order' => [false, 'POST', '/V1/orders/:id/comments', ['id' => '21'], ['statusHistory' => ['parentId' => 27]]],
            'overwrite a comment' => [false, 'POST', '/V1/orders/:id/comments', ['id' => '21'], ['statusHistory' => ['entityId' => 5]]],
            'own rule' => [true, 'PUT', '/V1/salesRules/:ruleId', $rule, ['rule' => ['name' => 'x']]],
            'own rule made wider' => [false, 'PUT', '/V1/salesRules/:ruleId', $rule, ['rule' => ['websiteIds' => [2, 3]]]],
            'shared rule' => [false, 'PUT', '/V1/salesRules/:ruleId', ['ruleId' => '8'], ['rule' => ['name' => 'x']]],
            'new rule for no website' => [false, 'POST', '/V1/salesRules', [], ['rule' => ['name' => 'x']]],
            'coupon of a shared rule' => [false, 'POST', '/V1/coupons', [], ['coupon' => ['rule_id' => 8]]],
            'bulk prices' => [false, 'POST', '/V1/products/base-prices', [], ['prices' => []]],
            'customer group' => [false, 'PUT', '/V1/customerGroups/:id', ['id' => '1'], ['group' => ['code' => 'x']]],
            'new record of an extension' => [false, 'POST', '/V1/acme/things', [], ['thing' => ['store_ids' => '2']]],
        ];
    }

    /** @dataProvider writes */
    public function testWrites(bool $allowed, string $method, string $url, array $params, array $body): void
    {
        $call = fn() => $this->api()->assertWrite($this->uk(), $this->match($method, $url, $params), $url, $body, 0);
        if ($allowed) {
            $this->assertNotSame([], $call());
        } else {
            $this->refused($call, $method . ' ' . $url);
        }
    }

    public function testRecordOfAnExtension(): void
    {
        $put = fn(array $thing) => $this->api()->assertWrite($this->uk(), $this->match('PUT', '/V1/acme/things/:id', ['id' => '5'], 'Acme\X'), '/V1/acme/things/5', ['thing' => $thing], 0);
        $this->current = ['id' => 5, 'store_ids' => '2', 'name' => 'x', 'parent_id' => 1];
        $this->assertSame(['store_ids' => [2]], $put(['name' => 'y']));
        $this->refused(fn() => $put(['storeIds' => '2,3']), 'moved to others');
        $this->refused(fn() => $put(['store_ids' => '']), 'moved nowhere');
        $this->refused(fn() => $put(['id' => 6]), 'another record');
        $this->refused(fn() => $put(['parentId' => 9]), 'another parent');
        foreach (['2,3', '0', '3'] as $stores) {
            $this->current = ['id' => 5, 'store_ids' => $stores];
            $this->refused(fn() => $put(['name' => 'y']), 'record of store views ' . $stores);
        }
        $this->current = ['id' => 5, 'name' => 'x'];
        $this->refused(fn() => $put(['name' => 'y']), 'record that does not say');
        $this->current = null;
        $this->refused(fn() => $put(['name' => 'y']), 'record that cannot be read');
    }

    public function testDeletedRecordBelongedToTheRole(): void
    {
        $this->api()->assertBelonged($this->uk(), ['website_ids' => [2]]);
        foreach ([[], ['website_ids' => [2, 3]], ['store_ids' => [3]]] as $belongs) {
            $this->refused(fn() => $this->api()->assertBelonged($this->uk(), $belongs), (string)json_encode($belongs));
        }
    }
}
