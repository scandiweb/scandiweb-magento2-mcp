<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Content;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\EntityManager\EntityMetadataInterface;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Indexer\CacheContext;
use Magento\Framework\Indexer\CacheContextFactory;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Content\CmsBlockUsage;
use Scandiweb\Mcp\Model\Content\SnowdogMenu;

class CmsBlockUsageTest extends TestCase
{
    use FakeDb;

    private array $tags = [];
    private array $flushed = [];
    private array $menus = [];

    private function usage(array $rows, bool $snowdog = true): CmsBlockUsage
    {
        $metadata = $this->createMock(EntityMetadataInterface::class);
        $metadata->method('getLinkField')->willReturn('entity_id');
        $pool = $this->createMock(MetadataPool::class);
        $pool->method('getMetadata')->willReturn($metadata);
        $factory = $this->createMock(CacheContextFactory::class);
        $factory->method('create')->willReturnCallback(fn() => new CacheContext());
        $events = $this->createMock(ManagerInterface::class);
        $events->method('dispatch')->willReturnCallback(function ($name, $data) {
            $this->assertSame('clean_cache_by_tags', $name);
            $this->tags = array_merge($this->tags, $data['object']->getIdentities());
        });
        $types = $this->createMock(TypeListInterface::class);
        $types->method('cleanType')->willReturnCallback(function ($type) {
            $this->flushed[] = $type;
        });
        $menu = $this->createMock(SnowdogMenu::class);
        $menu->method('isAvailable')->willReturn($snowdog);
        $menu->method('cleanCache')->willReturnCallback(function ($id) {
            $this->menus[] = $id;
        });
        return new CmsBlockUsage($this->fakeResource($rows), $pool, $factory, $events, $types, $menu);
    }

    public function testFindsReferencesInAnyDirectiveQuoting(): void
    {
        $id = 12;
        $yes = [
            '{{widget type="Magento\\Cms\\Block\\Widget\\Block" template="widget/static_block/default.phtml" block_id="12"}}',
            "{{widget type='Magento\\\\Cms\\\\Block\\\\Widget\\\\Block' block_id='promo-top'}}",
            '<div>{{widget type=&quot;Magento\Cms\Block\Widget\Block&quot; block_id=&quot;12&quot;}}</div>',
            '{{widget type=\"Magento\\\\Cms\\\\Block\\\\Widget\\\\Block\" block_id=\"Promo-Top\"}}',
            '{{block id="promo-top"}}',
            '{{block class="Magento\Cms\Block\Block" block_id=12}}',
        ];
        foreach ($yes as $content) {
            $this->assertTrue(CmsBlockUsage::references($content, $id, 'promo-top'), $content);
        }
        $no = [
            '<div id="promo-top">x</div>',
            '{{widget type="Magento\Cms\Block\Widget\Block" block_id="120"}}',
            '{{widget type="Magento\CatalogWidget\Block\Product\ProductsList" id="promo-top"}}',
            '{{block id="promo-top-2"}}',
            '{{block class="Magento\Cms\Block\Block" class_id="12"}}',
        ];
        foreach ($no as $content) {
            $this->assertFalse(CmsBlockUsage::references($content, $id, 'promo-top'), $content);
        }
    }

    public function testEnablePurgesPagesParentBlocksCategoriesAndMenus(): void
    {
        $usage = $this->usage([
            'cms_page' => [
                ['page_id' => 3, 'content' => '{{widget type="Magento\Cms\Block\Widget\Block" block_id="12"}}'],
                ['page_id' => 4, 'content' => '{{widget type="Magento\Cms\Block\Widget\Block" block_id="121"}}'],
            ],
            'cms_block' => [['block_id' => 20, 'identifier' => 'footer', 'content' => '{{block id="promo-top"}}']],
            'catalog_category_entity_int' => [['entity_id' => 7]],
            'widget_instance' => [],
            'snowmenu_node' => [['menu_id' => 2, 'type' => 'cms_block']],
        ]);
        $usage->refreshAfterEnable(12, 'promo-top');
        sort($this->tags);
        $this->assertSame(['cat_c_7', 'cms_b_20', 'cms_b_footer', 'cms_p_3'], $this->tags);
        $this->assertSame([2], $this->menus);
        $this->assertSame([], $this->flushed);
    }

    public function testUntracedOrWidgetInstanceBlockCleansFullPageCache(): void
    {
        $this->usage(['widget_instance' => []], false)->refreshAfterEnable(12, 'promo-top');
        $this->assertSame(['full_page'], $this->flushed);
        $this->assertSame([], $this->tags);

        $this->flushed = [];
        $usage = $this->usage([
            'cms_page' => [['page_id' => 3, 'content' => '{{block id="12"}}']],
            'widget_instance' => [['widget_parameters' => '{"block_id":"12","title":"Promo"}']],
        ], false);
        $usage->refreshAfterEnable(12, 'promo-top');
        $this->assertSame(['cms_p_3'], $this->tags);
        $this->assertSame(['full_page'], $this->flushed);
    }
}
