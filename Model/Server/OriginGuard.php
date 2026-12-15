<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Server;

use Scandiweb\Mcp\Model\Config;

/**
 * The MCP Streamable HTTP transport asks servers to check the Origin header (DNS rebinding). AI desktop apps and
 * server-side clients send no Origin header, so only browser pages are held to the configured list.
 */
class OriginGuard
{
    public function __construct(private readonly Config $config)
    {
    }

    public function permits(?string $origin): bool
    {
        return (string)$origin === ''
            || in_array(rtrim((string)$origin, '/'), $this->config->getBrowserOrigins(), true);
    }
}
