<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\StoreConfig;

use Magento\Framework\Config\ScopeInterface;

/**
 * A private, fixed "adminhtml" scope for reading system.xml from the webapi area. Changing Magento's
 * global config scope mid-request breaks interception (plugin lists), so it is never touched.
 */
class AdminhtmlConfigScope implements ScopeInterface
{
    public function getCurrentScope()
    {
        return 'adminhtml';
    }

    public function setCurrentScope($scope)
    {
    }
}
