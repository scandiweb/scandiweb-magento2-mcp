<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Grid;

use Magento\Framework\Session\SessionStartChecker;

/** Keeps the admin session objects in memory: no PHP session, no cookie. */
class NoSession extends SessionStartChecker
{
    public function check(): bool
    {
        return false;
    }
}
