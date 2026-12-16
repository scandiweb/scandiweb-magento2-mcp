<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Plugin\Backend;

use Magento\Backend\Model\Menu;
use Magento\Backend\Model\Menu\Builder;
use Magento\Backend\Model\Menu\Item;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Plugin\Backend\MergeScandiwebMenu as Plugin;

class MergeScandiwebMenuTest extends TestCase
{
    private function menu(array $present): Menu
    {
        $menu = $this->createMock(Menu::class);
        $menu->method('get')->willReturnCallback(fn($id) => in_array($id, $present, true) ? $this->createMock(Item::class) : null);
        return $menu;
    }

    public function testSectionMovesIntoCoreScandiwebAndOwnTopIsDropped(): void
    {
        $menu = $this->menu([Plugin::CORE_TOP, Plugin::OWN_TOP, Plugin::SECTION]);
        $menu->expects(self::once())->method('move')->with(Plugin::SECTION, Plugin::CORE_TOP, 200);
        $menu->expects(self::once())->method('remove')->with(Plugin::OWN_TOP);
        self::assertSame($menu, (new Plugin())->afterGetResult($this->createMock(Builder::class), $menu));
    }

    public function testWithoutCoreModuleOurOwnScandiwebItemStays(): void
    {
        $menu = $this->menu([Plugin::OWN_TOP, Plugin::SECTION]);
        $menu->expects(self::never())->method('move');
        $menu->expects(self::never())->method('remove');
        (new Plugin())->afterGetResult($this->createMock(Builder::class), $menu);
    }
}
