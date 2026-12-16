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
 * 2.1: the REST bridge is on by default and its settings left the admin page. A value saved under the old,
 * visible "off" default would otherwise keep it off with no way to change it there, so upgrading clears it once.
 * Owner choices that are still on the page (connections, proposals, chat approval) are left as saved.
 */
class ApplyRestBridgeDefault implements DataPatchInterface
{
    public const PATHS = ['scandiweb_mcp/api_bridge/enabled', 'scandiweb_mcp/api_bridge/allowed_routes'];

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function apply(): self
    {
        $this->resource->getConnection()->delete(
            $this->resource->getTableName('core_config_data'),
            ['path IN (?)' => self::PATHS]
        );
        return $this;
    }

    public static function getDependencies(): array
    {
        return [AdoptRenamedSettingsAndPermissions::class];
    }

    public function getAliases(): array
    {
        return [];
    }
}
