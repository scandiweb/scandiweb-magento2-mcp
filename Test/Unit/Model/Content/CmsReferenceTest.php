<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Content;

use Magento\Cms\Model\ResourceModel\Block\Collection as BlockCollection;
use Magento\Cms\Model\ResourceModel\Block\CollectionFactory as BlockCollectionFactory;
use Magento\Cms\Model\ResourceModel\Page\Collection as PageCollection;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as PageCollectionFactory;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\Target\SnowdogNodeTarget;
use Scandiweb\Mcp\Model\Content\CmsReference;
use Scandiweb\Mcp\Model\Content\SnowdogMenu;

class CmsReferenceTest extends TestCase
{
    private const PAGES = [['page_id' => 5, 'identifier' => 'about-us'], ['page_id' => 7, 'identifier' => '404']];
    private const BLOCKS = [['block_id' => 3, 'identifier' => 'footer-links']];

    private function factory(string $factoryClass, string $collectionClass, array $rows): object
    {
        $factory = $this->createMock($factoryClass);
        $factory->method('create')->willReturnCallback(function () use ($collectionClass, $rows) {
            $filter = [];
            $col = $this->createMock($collectionClass);
            $col->method('setPageSize')->willReturnSelf();
            $col->method('addFieldToFilter')->willReturnCallback(function ($f, $v) use (&$filter, $col) {
                $filter = [$f, (string)$v];
                return $col;
            });
            $col->method('getFirstItem')->willReturnCallback(function () use (&$filter, $rows) {
                foreach ($rows as $row) {
                    if ((string)$row[$filter[0]] === $filter[1]) {
                        return new DataObject($row + ['id' => $row['page_id'] ?? $row['block_id']]);
                    }
                }
                return new DataObject();
            });
            return $col;
        });
        return $factory;
    }

    private function reference(): CmsReference
    {
        return new CmsReference(
            $this->factory(PageCollectionFactory::class, PageCollection::class, self::PAGES),
            $this->factory(BlockCollectionFactory::class, BlockCollection::class, self::BLOCKS)
        );
    }

    public function testIdOrIdentifierBecomesIdentifier(): void
    {
        $r = $this->reference();
        $this->assertSame('about-us', $r->identifier('cms_page', '5'));
        $this->assertSame('about-us', $r->identifier('cms_page', ' about-us '));
        $this->assertSame('404', $r->identifier('cms_page', '404'), 'numeric identifier found when no page has that id');
        $this->assertSame('footer-links', $r->identifier('cms_block', '3'));
        $this->assertSame('footer-links', $r->identifier('cms_block', 'footer-links'));
    }

    public function testUnknownOrEmptyRefused(): void
    {
        $r = $this->reference();
        foreach ([['cms_page', 'no-such-page', 'No CMS page'], ['cms_block', '5', 'No CMS block'], ['cms_page', '', 'id or identifier']] as [$type, $value, $message]) {
            try {
                $r->identifier($type, $value);
                $this->fail('accepted ' . $value);
            } catch (LocalizedException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testNodeUpdateStoresIdentifierOnlyForCmsNodes(): void
    {
        $nodes = [
            1 => new DataObject(['id' => 1, 'menu_id' => 1, 'type' => 'cms_block', 'title' => 'Footer', 'content' => 'footer-links']),
            2 => new DataObject(['id' => 2, 'menu_id' => 1, 'type' => 'category', 'title' => 'Shop', 'content' => '3']),
        ];
        $snowdog = $this->createMock(SnowdogMenu::class);
        $snowdog->method('node')->willReturnCallback(fn($id) => $nodes[$id]);
        $target = new SnowdogNodeTarget($snowdog, $this->reference());
        $target->load('1', null);
        $this->assertSame('footer-links', $target->validateValue('content', '3'));
        $this->assertSame('New title', $target->validateValue('title', 'New title'));
        $target->load('2', null);
        $this->assertSame('5', $target->validateValue('content', '5'));
        $target->load('1', null);
        $this->expectExceptionMessage('No CMS block');
        $target->validateValue('content', 'gone');
    }
}
