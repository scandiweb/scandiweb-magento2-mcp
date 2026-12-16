<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Plugin\Backend;

use Magento\Backend\Model\Menu;
use Magento\Backend\Model\Menu\Builder;

/**
 * One "Scandiweb" item in the admin sidebar: when scandiweb/module-core already has one, our section moves into it
 * and our own top item is dropped. Menu XML cannot declare the same id twice, so this is done on the built menu.
 */
class MergeScandiwebMenu
{
    public const CORE_TOP = 'Scandiweb_Core::all';
    public const OWN_TOP = 'Scandiweb_Mcp::scandiweb';
    public const SECTION = 'Scandiweb_Mcp::top';

    public function afterGetResult(Builder $subject, Menu $menu): Menu
    {
        if ($menu->get(self::CORE_TOP) !== null && $menu->get(self::SECTION) !== null) {
            $menu->move(self::SECTION, self::CORE_TOP, 200);
            $menu->remove(self::OWN_TOP);
        }
        return $menu;
    }
}
