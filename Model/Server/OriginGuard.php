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
 * Listed pages also get CORS headers naming their own origin (never "*", never credentials: the token is a header).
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

    /**
     * @return array<string, string>
     */
    public function corsHeaders(?string $origin, bool $preflight = false): array
    {
        if ((string)$origin === '' || !$this->permits($origin)) {
            return [];
        }
        $headers = [
            'Access-Control-Allow-Origin' => (string)$origin,
            'Vary' => 'Origin',
            'Access-Control-Expose-Headers' => 'WWW-Authenticate, Retry-After',
        ];
        return $preflight ? $headers + [
            'Access-Control-Allow-Methods' => 'POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Authorization, Content-Type, Accept, Mcp-Protocol-Version, Mcp-Session-Id',
            'Access-Control-Max-Age' => '600',
        ] : $headers;
    }
}
