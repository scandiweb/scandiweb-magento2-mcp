<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Setup\Patch\Data;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * 2.0 renamed some settings and ACL ids (see docs/provenance.md). Moves stored values and role grants to the new
 * names so updated stores keep their configuration. Values pinned in app/etc/env.php or config.php are not touched.
 */
class AdoptRenamedSettingsAndPermissions implements DataPatchInterface
{
    public const CONFIG_PATHS = [
        'scandiweb_mcp/general/enabled' => 'scandiweb_mcp/endpoint/active',
        'scandiweb_mcp/general/allow_writes' => 'scandiweb_mcp/endpoint/write_tools',
        'scandiweb_mcp/security/allowed_origins' => 'scandiweb_mcp/security/browser_origins',
        'scandiweb_mcp/rate_limit/enabled' => 'scandiweb_mcp/throttle/active',
        'scandiweb_mcp/rate_limit/per_minute' => 'scandiweb_mcp/throttle/calls_per_minute',
        'scandiweb_mcp/audit/retention_days' => 'scandiweb_mcp/audit/keep_days',
    ];

    public const ACL_IDS = [
        'Scandiweb_Mcp::mcp' => 'Scandiweb_Mcp::connector',
        'Scandiweb_Mcp::config' => 'Scandiweb_Mcp::connector_settings',
        'Scandiweb_Mcp::audit' => 'Scandiweb_Mcp::call_log',
    ];

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function apply(): self
    {
        $db = $this->resource->getConnection();
        $config = $this->resource->getTableName('core_config_data');
        foreach (self::CONFIG_PATHS as $old => $new) {
            foreach ($db->fetchAll($db->select()->from($config)->where('path = ?', $old)) as $row) {
                $taken = (bool)$db->fetchOne($db->select()->from($config, 'config_id')
                    ->where('path = ?', $new)->where('scope = ?', $row['scope'])->where('scope_id = ?', $row['scope_id']));
                // A value already saved under the new path was set on purpose, so it wins.
                $taken
                    ? $db->delete($config, ['config_id = ?' => $row['config_id']])
                    : $db->update($config, ['path' => $new], ['config_id = ?' => $row['config_id']]);
            }
        }

        $rules = $this->resource->getTableName('authorization_rule');
        foreach (self::ACL_IDS as $old => $new) {
            $granted = $db->fetchCol($db->select()->from($rules, 'role_id')->where('resource_id = ?', $new));
            if ($granted) {
                $db->delete($rules, ['resource_id = ?' => $old, 'role_id IN (?)' => $granted]);
            }
            $db->update($rules, ['resource_id' => $new], ['resource_id = ?' => $old]);
        }
        return $this;
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
