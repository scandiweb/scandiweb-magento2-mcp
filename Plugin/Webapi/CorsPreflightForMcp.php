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
use Magento\Framework\Webapi\Rest\RequestValidatorInterface;
use Scandiweb\Mcp\Model\Server\RequestProcessor;

/**
 * A browser asks with OPTIONS before calling the endpoint from another origin. Magento's REST front controller
 * refuses OPTIONS (RequestMethodValidator → Request::getHttpMethod) before any processor runs, so for the
 * connector endpoint the check is skipped and the MCP processor answers the preflight itself.
 */
class CorsPreflightForMcp
{
    public function aroundValidate(RequestValidatorInterface $subject, callable $proceed, Request $request): void
    {
        if ($request->getMethod() === 'OPTIONS' && RequestProcessor::isEndpointPath((string)$request->getPathInfo())) {
            return;
        }
        $proceed($request);
    }
}
