<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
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
