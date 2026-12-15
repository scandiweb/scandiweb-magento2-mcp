<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Acl;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Store\Model\StoreManagerInterface;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;

/**
 * Resolves an admin's role scopes (Magento_AdminGws columns on authorization_role). AdminGws only acts in the
 * admin area and the Web API ignores it, so every tool asks this service and filters or refuses on its own.
 */
class AdminScope
{
    public const DENIED_MESSAGE = 'Your admin user has no role, so it cannot use the AI connector.';

    /** @var array<int, RoleScope> */
    private array $cache = [];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $storeManager,
        private readonly McpTokenUserContext $userContext,
        private readonly ModuleManager $moduleManager
    ) {
    }

    /** Scope of the admin behind the current MCP token; no token means no access. */
    public function current(): RoleScope
    {
        $id = $this->userContext->getIdentity()['admin_user_id'] ?? null;
        return $id === null ? RoleScope::denied() : $this->forAdmin((int)$id);
    }

    public function forAdmin(int $adminUserId): RoleScope
    {
        return $this->cache[$adminUserId] ??= $this->lookup($adminUserId);
    }

    private function lookup(int $adminUserId): RoleScope
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('authorization_role');
        if (!$connection->tableColumnExists($table, 'gws_is_all')) {
            // Open Source has no role scopes (the ACL alone decides); AdminGws on without its columns is broken: block.
            return $this->moduleManager->isEnabled('Magento_AdminGws') ? RoleScope::denied() : RoleScope::all();
        }
        $row = $connection->fetchRow(
            $connection->select()
                ->from(['g' => $table], ['gws_is_all', 'gws_websites', 'gws_store_groups'])
                ->join(['u' => $table], 'u.parent_id = g.role_id', [])
                ->where('u.user_id = ?', $adminUserId)
                ->where('u.role_type = ?', 'U')
                ->where('g.role_type = ?', 'G')
                ->order('u.role_id DESC')
                ->limit(1)
        );
        if (!$row) {
            return RoleScope::denied();
        }
        if ((int)$row['gws_is_all'] === 1) {
            return RoleScope::all();
        }
        $stores = [];
        foreach ($this->storeManager->getStores() as $store) {
            $stores[(int)$store->getId()] = ['website_id' => (int)$store->getWebsiteId(), 'group_id' => (int)$store->getStoreGroupId()];
        }
        $groups = [];
        foreach ($this->storeManager->getGroups() as $group) {
            $groups[(int)$group->getId()] = ['website_id' => (int)$group->getWebsiteId(), 'root_category_id' => (int)$group->getRootCategoryId()];
        }
        return RoleScope::limited(self::ids($row['gws_websites']), self::ids($row['gws_store_groups']), $stores, $groups);
    }

    /** @return int[] */
    private static function ids(?string $csv): array
    {
        return array_values(array_map('intval', array_filter(explode(',', (string)$csv), fn($v) => trim($v) !== '')));
    }
}
