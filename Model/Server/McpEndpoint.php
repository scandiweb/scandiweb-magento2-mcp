<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Server;

use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Api\McpEndpointInterface;

class McpEndpoint implements McpEndpointInterface
{
    public function handle(): string
    {
        throw new LocalizedException(__('MCP requests are handled by the MCP request processor.'));
    }
}
