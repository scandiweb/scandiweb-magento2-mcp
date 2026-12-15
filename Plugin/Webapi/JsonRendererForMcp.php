<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Plugin\Webapi;

use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Framework\Webapi\Rest\Request;
use Magento\Framework\Webapi\Rest\Response\Renderer\Json;
use Magento\Framework\Webapi\Rest\Response\RendererFactory;
use Magento\Framework\Webapi\Rest\Response\RendererInterface;
use Scandiweb\Mcp\Model\Server\RequestProcessor;

/**
 * MCP clients probe the endpoint with "Accept: text/event-stream". Magento picks the response renderer
 * in Rest\Response::__construct and throws on unknown types, so the request would die with a 500
 * before our 405 is sent. For the MCP path only, fall back to JSON.
 */
class JsonRendererForMcp
{
    public function __construct(
        private readonly Request $request,
        private readonly ObjectManagerInterface $objectManager
    ) {
    }

    public function aroundGet(RendererFactory $subject, callable $proceed): RendererInterface
    {
        try {
            return $proceed();
        } catch (WebapiException $e) {
            if (!str_ends_with(rtrim((string)$this->request->getPathInfo(), '/'), RequestProcessor::PATH)) {
                throw $e;
            }
            return $this->objectManager->get(Json::class);
        }
    }
}
