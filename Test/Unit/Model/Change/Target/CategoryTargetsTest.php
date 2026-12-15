<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Catalog\Model\ResourceModel\Category\Collection;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\Target\CategoryCreateTarget;
use Scandiweb\Mcp\Model\Change\Target\CategoryMoveTarget;

class CategoryTargetsTest extends TestCase
{
    /** id => data */
    private array $rows = [
        1 => ['entity_id' => 1, 'name' => 'Root Catalog', 'level' => 0, 'path' => '1', 'parent_id' => 0, 'position' => 0],
        2 => ['entity_id' => 2, 'name' => 'Default', 'level' => 1, 'path' => '1/2', 'parent_id' => 1, 'position' => 1],
        10 => ['entity_id' => 10, 'name' => 'Men', 'url_key' => 'men', 'level' => 2, 'path' => '1/2/10', 'parent_id' => 2, 'position' => 1],
        11 => ['entity_id' => 11, 'name' => 'Women', 'url_key' => 'women', 'level' => 2, 'path' => '1/2/11', 'parent_id' => 2, 'position' => 2],
        12 => ['entity_id' => 12, 'name' => 'Shirts', 'url_key' => 'shirts', 'level' => 3, 'path' => '1/2/10/12', 'parent_id' => 10, 'position' => 1],
    ];
    private int $products = 0;
    private array $deleted = [];
    private array $moves = [];
    private array $storeValues = [];
    /** code => attribute, as the category resource lists them */
    private array $attributes = [];
    private array $saved = [];

    private function category(array $data = []): Category
    {
        $c = $this->getMockBuilder(Category::class)->disableOriginalConstructor()->onlyMethods(['setStoreId', 'move', 'setCustomAttribute', 'getCustomAttribute'])->getMock();
        $c->method('setStoreId')->willReturnCallback(fn($id) => $c->setData('store_id', $id));
        $c->method('setCustomAttribute')->willReturnCallback(fn($code, $value) => $c->setData($code, $value));
        $c->method('move')->willReturnCallback(function ($parentId, $afterId) use ($c) {
            $this->moves[] = [(int)$c->getId(), $parentId, $afterId];
            return $c;
        });
        $c->setData($data);
        return $c;
    }

    private function deps(): array
    {
        $factory = $this->createMock(CategoryInterfaceFactory::class);
        $factory->method('create')->willReturnCallback(fn() => $this->category());
        $resource = $this->createMock(CategoryResource::class);
        $resource->method('load')->willReturnCallback(function ($c, $id) use ($resource) {
            $c->setData($this->rows[$id] ?? []);
            $c->setId($this->rows[$id]['entity_id'] ?? null);
            return $resource;
        });
        $resource->method('getProductCount')->willReturnCallback(fn() => $this->products);
        $resource->method('loadAllAttributes')->willReturnSelf();
        $resource->method('getAttributesByCode')->willReturnCallback(fn() => $this->attributes);
        $collections = $this->createMock(CollectionFactory::class);
        $collections->method('create')->willReturnCallback(function () {
            $filter = null;
            $col = $this->createMock(Collection::class);
            foreach (['setStoreId', 'addAttributeToSelect', 'setOrder'] as $m) {
                $col->method($m)->willReturnSelf();
            }
            $col->method('addFieldToFilter')->willReturnCallback(function ($f, $v) use (&$filter, $col) {
                $filter = (int)$v;
                return $col;
            });
            $col->method('getIterator')->willReturnCallback(function () use (&$filter) {
                $rows = array_filter($this->rows, fn($r) => $r['parent_id'] === $filter);
                usort($rows, fn($a, $b) => $a['position'] <=> $b['position']);
                return new \ArrayIterator(array_map(fn($r) => new DataObject($r + ['id' => $r['entity_id']]), $rows));
            });
            return $col;
        });
        $scope = $this->createMock(CatalogScope::class);
        $scope->method('run')->willReturnCallback(fn($fn) => $fn());
        $scope->method('storeViews')->willReturn([2 => 'uk_view']);
        return [$factory, $resource, $collections, $scope];
    }

    private function create(): CategoryCreateTarget
    {
        [$factory, $resource, $collections, $scope] = $this->deps();
        $repo = $this->createMock(CategoryRepositoryInterface::class);
        $repo->method('get')->willReturnCallback(function ($id) {
            if (!isset($this->rows[$id])) {
                throw new \Magento\Framework\Exception\NoSuchEntityException();
            }
            $c = $this->category($this->rows[$id]);
            $c->setId($id);
            return $c;
        });
        $repo->method('save')->willReturnCallback(function ($c) {
            $this->saved = $c->getData();
            $this->rows[77] = ['entity_id' => 77, 'level' => 3, 'path' => '1/2/10/77', 'position' => 9] + $c->getData();
            $c->setId(77);
            return $c;
        });
        $repo->method('deleteByIdentifier')->willReturnCallback(function ($id) {
            $this->deleted[] = $id;
            return true;
        });
        $overridden = $this->createMock(\Magento\Catalog\Model\Attribute\ScopeOverriddenValue::class);
        $overridden->method('containsValue')->willReturnCallback(fn($type, $c, $field, $store) => in_array($field . '@' . $store, $this->storeValues, true));
        return new CategoryCreateTarget($repo, $factory, $resource, $collections, $scope, $overridden);
    }

    private function move(): CategoryMoveTarget
    {
        [$factory, $resource, $collections, $scope] = $this->deps();
        return new CategoryMoveTarget($factory, $resource, $collections, $scope);
    }

    public function testCreateChecksUrlKeyAndSiblings(): void
    {
        try {
            $this->create()->prepare(['name' => 'Kids', 'parent_id' => 2, 'url_key' => 'Kids Wear']);
            $this->fail('bad url key accepted');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('url_key may only contain', $e->getMessage());
        }
        try {
            $this->create()->prepare(['name' => 'Gents', 'parent_id' => 2, 'url_key' => 'men']);
            $this->fail('duplicate url key accepted');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('#10', $e->getMessage());
        }
        $p = $this->create()->prepare(['name' => 'women', 'parent_id' => 2, 'description' => '<p onclick="x()">Hi</p>']);
        $this->assertStringContainsString('already called "Women"', $p['warnings'][0]);
        $this->assertStringContainsString('inline event handler', $p['warnings'][1]);
        $this->assertStringContainsString('Revert deletes the category', implode(' ', $p['payload']['what_happens']));
        $this->expectExceptionMessage('No category with id 99');
        $this->create()->prepare(['name' => 'X', 'parent_id' => 99]);
    }

    private function attribute(array $data): DataObject
    {
        return new DataObject($data + ['is_required' => 1, 'is_visible' => 1, 'backend_type' => 'int', 'default_value' => null]);
    }

    public function testRequiredStoreAttributesAreFilledAndShownOrRefused(): void
    {
        $this->attributes = [
            'name' => $this->attribute(['frontend_label' => 'Name', 'backend_type' => 'varchar']),
            'default_sort_by' => $this->attribute(['frontend_label' => 'Default Sort', 'frontend_input' => 'select']),
            'include_in_parent_subcategory_slider' => $this->attribute(['frontend_label' => 'Include in Parent Subcategory Slider',
                'frontend_input' => 'select', 'source_model' => 'Magento\\Eav\\Model\\Entity\\Attribute\\Source\\Boolean']),
            'enable_subcategory_slider' => $this->attribute(['frontend_label' => 'Enable Subcategory Slider', 'frontend_input' => 'boolean']),
            'theme_layout' => $this->attribute(['frontend_label' => 'Theme Layout', 'frontend_input' => 'select', 'default_value' => '2']),
            'optional' => $this->attribute(['frontend_label' => 'Optional', 'is_required' => 0]),
            'hidden_flag' => $this->attribute(['frontend_label' => 'Hidden', 'is_visible' => 0]),
            'children_count' => $this->attribute(['backend_type' => 'static']),
        ];
        $p = $this->create()->prepare(['name' => 'Kids', 'parent_id' => 10]);
        $this->assertSame(['include_in_parent_subcategory_slider', 'enable_subcategory_slider', 'theme_layout'], array_keys($p['payload']['params']['fill']));
        $text = implode(' ', $p['payload']['what_happens']);
        $this->assertStringContainsString('Include in Parent Subcategory Slider (include_in_parent_subcategory_slider) = No', $text);
        $this->assertStringContainsString('Theme Layout (theme_layout) = "2" (its default)', $text);

        $this->create()->execute(json_decode((string)json_encode($p['payload']), true));
        $this->assertSame(0, $this->saved['include_in_parent_subcategory_slider']);
        $this->assertSame(0, $this->saved['enable_subcategory_slider']);
        $this->assertSame('2', $this->saved['theme_layout']);

        $this->attributes['banner_text'] = $this->attribute(['frontend_label' => 'Banner Text', 'frontend_input' => 'text', 'backend_type' => 'varchar']);
        $this->expectExceptionMessage('cannot set: "Banner Text" (banner_text)');
        $this->create()->prepare(['name' => 'Kids', 'parent_id' => 10]);
    }

    public function testRevertDeletesOnlyAnUnchangedEmptyCategory(): void
    {
        $t = $this->create();
        $this->rows[50] = ['entity_id' => 50, 'name' => 'Kids', 'level' => 2, 'path' => '1/2/50', 'parent_id' => 2, 'position' => 3,
            'is_active' => '1', 'include_in_menu' => '1', 'updated_at' => '2026-12-14 10:00:00', 'children_count' => 0];
        $result = json_decode((string)json_encode(['category_id' => 50, 'snapshot' => $t->snapshot(50)]), true);

        $this->products = 2;
        try {
            $t->revertAction([], $result);
            $this->fail('category with products deleted');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('2 products assigned', $e->getMessage());
        }
        $this->products = 0;
        $this->rows[50]['name'] = 'Kids & Baby';
        try {
            $t->revertAction([], $result);
            $this->fail('changed category deleted');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('changed after it was created (name)', $e->getMessage());
        }
        $this->rows[50]['name'] = 'Kids';
        $this->rows[50]['updated_at'] = '2026-12-14 11:00:00';
        $this->storeValues = ['name@2'];
        try {
            $t->revertAction([], $result);
            $this->fail('category with a store-view name deleted');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('(store_values)', $e->getMessage());
        }
        $this->storeValues = [];
        $this->assertSame('Category #50 deleted.', $t->revertAction([], $result)['note']);
        $this->assertSame([50], $this->deleted);
        unset($this->rows[50]);
        $this->assertStringContainsString('already deleted', $t->revertAction([], $result)['note']);
    }

    public function testMoveRemembersTheOldPlaceAndRefusesLoops(): void
    {
        $t = $this->move();
        $this->assertSame(['parent_id' => 2, 'after_id' => 10], $t->load('11', null)['values']);
        $this->assertSame(['parent_id' => 2, 'after_id' => 0], $t->load('10', null)['values']);
        $this->assertSame(11, $t->lastChild(2, 10));

        $t->load('10', null);
        try {
            $t->check(['parent_id' => 12, 'after_id' => 0], ['parent_id' => 12]);
            $this->fail('moved into own child');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('own subcategories', $e->getMessage());
        }
        $t->load('11', null);
        try {
            $t->check(['parent_id' => 10, 'after_id' => 11], ['parent_id' => 10]);
            $this->fail('after_id outside the parent accepted');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('is not a subcategory of #10', $e->getMessage());
        }
        $this->assertStringContainsString('URL path', $t->check(['parent_id' => 10, 'after_id' => 12], ['parent_id' => 10])[0]);

        $t->apply('11', null, ['parent_id' => 10, 'after_id' => 12]);
        $this->assertSame([[11, 10, 12]], $this->moves);
        $this->moves = [];
        $t->apply('11', null, ['after_id' => 0]);
        $this->assertSame([[11, 2, 0]], $this->moves, 'missing parent_id keeps the current one');
        try {
            $t->apply('11', null, ['parent_id' => 10]);
            $this->fail('after_id of the old parent used under the new one');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('is not a subcategory of #10', $e->getMessage());
        }
        $this->expectExceptionMessage('root categories cannot be moved');
        $t->load('2', null);
    }

    public function testMoveUsesTheGivenSiblingEvenWhenItHasTheHigherIdAndRevertRestoresThePlace(): void
    {
        // Core CategoryManagement::move swaps after_id for the last child when after_id is the larger id: 20 > 11 here.
        $this->rows[20] = ['entity_id' => 20, 'name' => 'Sale', 'level' => 2, 'path' => '1/2/20', 'parent_id' => 2, 'position' => 0];
        $t = $this->move();
        $before = $t->load('10', null)['values'];
        $this->assertSame(['parent_id' => 2, 'after_id' => 20], $before);
        $t->apply('10', null, ['parent_id' => 2, 'after_id' => 11]);
        $this->rows[10]['position'] = 3;
        $this->assertSame(['parent_id' => 2, 'after_id' => 11], $t->load('10', null)['values']);
        $t->apply('10', null, $before);
        $this->assertSame([[10, 2, 11], [10, 2, 20]], $this->moves);
    }
}
