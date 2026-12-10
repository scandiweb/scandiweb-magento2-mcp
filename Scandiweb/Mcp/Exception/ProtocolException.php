<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Exception;

/**
 * A JSON-RPC protocol error raised by the MCP server itself. Its message is
 * written for the client and is the only exception message returned verbatim;
 * anything a tool or library throws is logged and replaced by a generic one.
 */
class ProtocolException extends \RuntimeException
{
}
