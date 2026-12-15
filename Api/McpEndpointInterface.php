<?php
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
