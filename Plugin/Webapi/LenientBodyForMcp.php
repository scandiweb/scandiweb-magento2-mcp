<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Plugin\Webapi;

use Magento\Framework\Webapi\Rest\Request;
use Scandiweb\Mcp\Model\Server\RequestProcessor;

/**
 * Other modules (e.g. Magento_Staging on Adobe Commerce) parse the body before dispatch; malformed JSON
 * would then end as HTTP 500 instead of a JSON-RPC parse error. The MCP processor reads the raw body itself.
 */
class LenientBodyForMcp
{
    public function aroundGetBodyParams(Request $subject, callable $proceed): array
    {
        if (rtrim((string)$subject->getPathInfo(), '/') !== RequestProcessor::PATH) {
            return $proceed();
        }
        try {
            return $proceed();
        } catch (\Exception) {
            return [];
        }
    }
}
