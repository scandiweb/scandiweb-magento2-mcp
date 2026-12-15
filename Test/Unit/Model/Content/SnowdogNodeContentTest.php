<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Content;

use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\Target\SnowdogNodeTarget;
use Scandiweb\Mcp\Model\Content\SnowdogMenu;
use Scandiweb\Mcp\Model\Content\SnowdogNodeContent;

class SnowdogNodeContentTest extends TestCase
{
    use FakeDb;

    private function content(): SnowdogNodeContent
    {
        return new SnowdogNodeContent($this->fakeResource([
            'cms_page' => [['identifier' => 'about-us', 'page_id' => 5], ['identifier' => '404', 'page_id' => 9]],
            'cms_block' => [['identifier' => 'menu-promo', 'block_id' => 3]],
            'catalog_category_entity' => [['entity_id' => 11]],
            'catalog_product_entity' => [['entity_id' => 42]],
        ]));
    }

    public function testPagesAndBlocksAreStoredByIdentifier(): void
    {
        $c = $this->content();
        $this->assertSame('about-us', $c->normalise('cms_page', '5'));
        $this->assertSame('about-us', $c->normalise('cms_page', ' about-us '));
        $this->assertSame('404', $c->normalise('cms_page', '404'));
        $this->assertSame('menu-promo', $c->normalise('cms_block', 3));
        $this->assertSame('menu-promo', $c->normalise('cms_block', 'menu-promo'));
    }

    public function testEntitiesMustExistAndOtherTypesAreKept(): void
    {
        $c = $this->content();
        $this->assertSame('11', $c->normalise('category', ' 11'));
        $this->assertSame('11', $c->normalise('category_child', '11'));
        $this->assertSame('42', $c->normalise('product', 42));
        $this->assertSame(' /sale?x=1', $c->normalise('custom_url', ' /sale?x=1'));
        $this->assertNull($c->normalise('wrapper', null));
        $refused = [
            ['cms_page', 'missing', 'No CMS page with id or identifier missing.'],
            ['cms_page', '77', 'No CMS page with id or identifier 77.'],
            ['cms_block', '', 'content is required for a cms_block item'],
            ['category', 'shoes', 'No category with id shoes.'],
            ['category', '12', 'No category with id 12.'],
            ['product', null, 'content is required for a product item'],
        ];
        foreach ($refused as [$type, $value, $message]) {
            try {
                $c->normalise($type, $value);
                $this->fail($type . ' ' . $value . ' accepted');
            } catch (LocalizedException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testNodeUpdateNormalisesContentByTheLoadedNodeType(): void
    {
        $snowdog = $this->createMock(SnowdogMenu::class);
        $snowdog->method('node')->willReturn(new DataObject(['id' => 8, 'menu_id' => 1, 'type' => 'cms_page', 'title' => 'About', 'content' => '5']));
        $target = new SnowdogNodeTarget($snowdog, $this->content());
        $target->load('8', null);
        $this->assertSame('about-us', $target->validateValue('content', '5'));
        $this->assertSame('New title', $target->validateValue('title', 'New title'));
        $this->expectExceptionMessage('No CMS page with id or identifier nope.');
        $target->validateValue('content', 'nope');
    }
}
