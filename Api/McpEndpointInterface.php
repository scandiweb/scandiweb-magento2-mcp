<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Api;

/**
 * Route anchor for POST /V1/mcp. RequestValidator needs a matching webapi route;
 * the request itself is handled by Model\Server\RequestProcessor, never by this method.
 */
interface McpEndpointInterface
{
    /**
     * @return string
     */
    public function handle(): string;
}
