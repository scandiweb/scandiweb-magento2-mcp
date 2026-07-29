<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Api;

/**
 * The authenticated admin identity for an MCP request. Injected into tools via
 * setAuthContext() so they can enforce native Magento ACLs and attribute writes.
 */
interface AuthContextInterface
{
    public function getAdminUserId(): ?int;

    public function getAdminRoleId(): ?int;
}
