<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Tool;

use Scandiweb\Mcp\Model\AbstractTool;

/**
 * Returns the authenticated admin identity — a zero-privilege smoke test that any
 * authenticated MCP client can call to confirm the connection and its permissions.
 */
class WhoAmITool extends AbstractTool
{
    public function getDescription(): string
    {
        return 'Return the authenticated admin user id, role id, and whether the role is a super-admin. '
            . 'Use to verify the MCP connection and permissions.';
    }

    public function getInputSchema(): array
    {
        return ['type' => 'object', 'properties' => (object)[]];
    }

    public function execute(array $arguments): array
    {
        return $this->success([
            'admin_user_id' => $this->authContext?->getAdminUserId(),
            'admin_role_id' => $this->authContext?->getAdminRoleId(),
            'is_super_admin' => $this->isAllowed('Magento_Backend::all'),
            'server' => 'Scandiweb_Mcp',
        ]);
    }
}
