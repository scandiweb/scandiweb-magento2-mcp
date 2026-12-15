<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Webapi\Request;
use Scandiweb\Mcp\Model\Server\RequestProcessor;

/**
 * Magento_AdminGws turns a role's gws_websites / gws_store_groups into arrays when the role loads, but only in the
 * admin area. In the REST area B2B's SharedCatalog CollectionFilter plugin still reads them as arrays and dies with a
 * TypeError (e.g. on customer search) for a website-limited admin. On the MCP endpoint, give it the arrays it expects.
 */
class RoleScopeArrays implements ObserverInterface
{
    public function __construct(private readonly Request $request)
    {
    }

    public function execute(Observer $observer): void
    {
        $role = $observer->getEvent()->getObject();
        if (!$role || rtrim((string)$this->request->getPathInfo(), '/') !== RequestProcessor::PATH) {
            return;
        }
        foreach (['gws_websites', 'gws_store_groups'] as $key) {
            $value = $role->getData($key);
            if (is_string($value) || $value === null) {
                $role->setData($key, array_values(array_map('intval', array_filter(explode(',', (string)$value), fn($v) => trim($v) !== ''))));
            }
        }
    }
}
