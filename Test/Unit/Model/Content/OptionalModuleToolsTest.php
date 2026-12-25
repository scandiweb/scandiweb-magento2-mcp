<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Content;

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Indexer\CacheContextFactory;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\Target\HyvaCmsTarget;
use Scandiweb\Mcp\Model\Compat\Environment;
use Scandiweb\Mcp\Model\Inventory\Msi;
use Scandiweb\Mcp\Model\Content\HyvaCms;
use Scandiweb\Mcp\Model\Content\SnowdogMenu;
use Scandiweb\Mcp\Tool\Content\HyvaCmsGet;
use Scandiweb\Mcp\Tool\Content\SnowdogMenuGet;

/**
 * Hyvä CMS and Snowdog Menu are optional: without them the tools are hidden with a reason and nothing touches their classes.
 */
class OptionalModuleToolsTest extends TestCase
{
    private function modules(bool $enabled): Environment
    {
        $m = $this->createMock(Manager::class);
        $m->method('isEnabled')->willReturn($enabled);
        return new Environment($this->createMock(ProductMetadataInterface::class), $m, $this->createMock(Msi::class));
    }

    public function testHyvaToolsHiddenWithoutTheModule(): void
    {
        $om = $this->createMock(ObjectManagerInterface::class);
        $om->expects($this->never())->method('get');
        $hyva = new HyvaCms($this->modules(false), $om, $this->createMock(PageRepositoryInterface::class),
            $this->createMock(BlockRepositoryInterface::class), $this->createMock(SearchCriteriaBuilder::class));
        $environment = $this->modules(false);
        $this->assertSame('Not supported in this store: needs Hyvä CMS (Hyva_CmsMagento).', $environment->unmetReason((new HyvaCmsGet($hyva, $this->createMock(\Magento\Framework\AuthorizationInterface::class)))->requirements()));
        $this->assertSame('Not supported in this store: needs Hyvä CMS (Hyva_CmsMagento).', $hyva->unavailableReason());
        $this->expectExceptionMessage('needs Hyvä CMS');
        $hyva->companion('page', 1);
    }

    public function testHyvaModuleEnabledButCodeMissingStaysHidden(): void
    {
        $hyva = new HyvaCms($this->modules(true), $this->createMock(ObjectManagerInterface::class), $this->createMock(PageRepositoryInterface::class),
            $this->createMock(BlockRepositoryInterface::class), $this->createMock(SearchCriteriaBuilder::class));
        $this->assertSame(interface_exists('Hyva\CmsMagento\Api\PageRepositoryInterface'), $hyva->isAvailable());
    }

    public function testHyvaTargetAclFollowsPageOrBlock(): void
    {
        $t = new HyvaCmsTarget($this->createMock(HyvaCms::class));
        $this->assertSame(['Magento_Cms::save'], $t->requiredPermissionsForRef('page:3'));
        $this->assertSame(['Magento_Cms::block'], $t->requiredPermissionsForRef('block:3'));
        $this->expectExceptionMessage('Invalid Hyvä CMS reference');
        $t->requiredPermissionsForRef('product:3');
    }

    public function testHyvaTargetWritesDraftPublishedAndSwitch(): void
    {
        $companion = new class {
            public array $data = ['draft' => '{"a":1}', 'published' => '{"a":1}', 'live' => false];
            public function getDraftContent(): ?string { return $this->data['draft']; }
            public function getPublishedContent(): ?string { return $this->data['published']; }
            public function isLiveviewEnabled(): ?bool { return $this->data['live']; }
            public function setDraftContent(?string $v): self { $this->data['draft'] = $v; return $this; }
            public function setPublishedContent(?string $v): self { $this->data['published'] = $v; return $this; }
            public function setIsLiveviewEnabled(bool|int $v): self { $this->data['live'] = (bool)$v; return $this; }
        };
        $hyva = $this->createMock(HyvaCms::class);
        $hyva->method('companion')->willReturn($companion);
        $hyva->expects($this->once())->method('save')->with('block', $companion);
        $t = new HyvaCmsTarget($hyva);
        $this->assertSame(['draft_content' => '{"a":1}', 'published_content' => '{"a":1}', 'is_liveview_enabled' => false], $t->load('block:5', null)['values']);
        $t->apply('block:5', null, ['published_content' => '{"a":2}', 'is_liveview_enabled' => true]);
        $this->assertSame(['draft' => '{"a":1}', 'published' => '{"a":2}', 'live' => true], $companion->data);
    }

    public function testSnowdogToolsHiddenWithoutTheModule(): void
    {
        $om = $this->createMock(ObjectManagerInterface::class);
        $om->expects($this->never())->method('get');
        $snowdog = new SnowdogMenu($this->modules(false), $om, $this->createMock(CacheInterface::class),
            $this->createMock(CacheContextFactory::class), $this->createMock(ManagerInterface::class), $this->createMock(\Magento\Framework\App\ResourceConnection::class));
        $this->assertSame('Not supported in this store: needs Snowdog Menu (Snowdog_Menu).',
            $this->modules(false)->unmetReason((new SnowdogMenuGet($snowdog))->requirements()));
        $this->assertFalse($snowdog->isAvailable());
        $this->expectExceptionMessage('needs Snowdog Menu');
        $snowdog->menuRepository();
    }
}
