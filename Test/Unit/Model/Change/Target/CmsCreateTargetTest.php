<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\Data\BlockInterfaceFactory;
use Magento\Cms\Api\Data\PageInterfaceFactory;
use Magento\Cms\Api\Data\PageSearchResultsInterface;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\Page;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\Target\CmsCreateTarget;

class CmsCreateTargetTest extends TestCase
{
    private ?\Scandiweb\Mcp\Model\Content\PageLayouts $layouts = null;
    /** @var Page[] */
    private array $existing = [];
    private ?Page $stored = null;
    private array $deleted = [];

    private function page(array $data): Page
    {
        $page = $this->getMockBuilder(Page::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $page->setData($data);
        return $page;
    }

    private function target(): CmsCreateTarget
    {
        $repo = $this->createMock(PageRepositoryInterface::class);
        $results = $this->createMock(PageSearchResultsInterface::class);
        $results->method('getItems')->willReturnCallback(fn() => $this->existing);
        $repo->method('getList')->willReturn($results);
        $repo->method('save')->willReturnCallback(function ($page) {
            $page->setId(7)->setData('update_time', '2026-12-14 10:00:00');
            return $this->stored = $page;
        });
        $repo->method('getById')->willReturnCallback(fn() => $this->stored ?? throw new \Magento\Framework\Exception\NoSuchEntityException());
        $repo->method('deleteById')->willReturnCallback(function ($id) {
            $this->deleted[] = $id;
            return true;
        });
        $factory = $this->createMock(PageInterfaceFactory::class);
        $factory->method('create')->willReturnCallback(fn() => $this->page([]));
        $builder = $this->createMock(SearchCriteriaBuilder::class);
        $builder->method('addFilter')->willReturnSelf();
        $builder->method('create')->willReturn($this->createMock(SearchCriteria::class));
        $scope = $this->createMock(CatalogScope::class);
        $scope->method('resolveStoreViews')->willReturnCallback(fn($v) => $v === ['all'] ? [0] : array_map('intval', $v));
        $scope->method('names')->willReturn('uk_view');
        $scope->method('run')->willReturnCallback(fn($fn) => $fn());
        return new CmsCreateTarget($repo, $factory, $this->createMock(BlockRepositoryInterface::class),
            $this->createMock(BlockInterfaceFactory::class), $builder, $scope, $this->layouts ?? $this->createMock(\Scandiweb\Mcp\Model\Content\PageLayouts::class), $this->createMock(\Scandiweb\Mcp\Model\Content\ThemeCss::class), 'page');
    }

    public function testAclForCreateAndForTheRevertDelete(): void
    {
        $t = $this->target();
        $this->assertSame('cms_page_create', $t->getType());
        $this->assertSame(['Magento_Cms::save'], $t->requiredPermissionsFor([]));
        $this->assertSame(['Magento_Cms::page_delete'], $t->getRevertAclResourcesFor([]));
    }

    public function testIdentifierMustBeAUrlKey(): void
    {
        $this->expectExceptionMessage('URL key');
        $this->target()->prepare(['identifier' => 'Summer Sale!', 'title' => 'x']);
    }

    public function testIdentifierTakenInAnOverlappingStoreIsRefused(): void
    {
        $this->existing = [$this->page(['id' => 3, 'identifier' => 'sale', 'store_id' => [2]])];
        try {
            $this->target()->prepare(['identifier' => 'sale', 'title' => 'x', 'stores' => [2]]);
            $this->fail('duplicate accepted');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('already uses identifier', $e->getMessage());
        }
        $p = $this->target()->prepare(['identifier' => 'sale', 'title' => 'x', 'stores' => [3]]);
        $this->assertSame([3], $p['payload']['params']['stores']);
    }

    public function testScriptInContentIsFlaggedToTheApprover(): void
    {
        $p = $this->target()->prepare(['identifier' => 'promo', 'title' => 'Promo', 'content' => '<p>Hi</p><script src="https://x.test/a.js"></script>']);
        $this->assertStringContainsString('<script>', $p['warnings'][0]);
        $this->assertSame($p['warnings'], $p['payload']['warnings']);
    }

    public function testRevertDeletesOnlyWhileUnchanged(): void
    {
        $t = $this->target();
        $p = $t->prepare(['identifier' => 'promo', 'title' => 'Promo', 'content' => '<p>Hi</p>']);
        $result = json_decode((string)json_encode($t->execute($p['payload'])), true);
        $this->assertSame(7, $result['page_id']);
        $this->assertSame('0', $result['snapshot']['stores']);

        $this->stored->setData('content', '<p>Edited in admin</p>');
        try {
            $t->revertAction($p['payload'], $result);
            $this->fail('edited page deleted');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('changed after it was created (content)', $e->getMessage());
        }
        $this->assertSame([], $this->deleted);
        $this->stored->setData('content', '<p>Hi</p>');
        $this->assertSame('CMS page #7 deleted.', $t->revertAction($p['payload'], $result)['note']);
        $this->assertSame([7], $this->deleted);
    }
}
