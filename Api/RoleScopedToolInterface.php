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
 * Marks a tool that applies Adobe Commerce role scopes itself (filters what it reads, refuses writes outside the
 * admin's websites). Tools without it are hidden from admins whose role is limited to some websites.
 */
interface RoleScopedToolInterface extends ConnectorToolInterface
{
}
