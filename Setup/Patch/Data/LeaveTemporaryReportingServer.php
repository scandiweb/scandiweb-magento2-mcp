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
use Scandiweb\Mcp\Model\Telemetry\Registration;
use Scandiweb\Mcp\Model\Telemetry\ServerMove;

/**
 * 2.4.5: usage reporting left its first, temporary server. A store with that address saved goes back to the default
 * address and forgets the key made for the old server; the next scheduled report registers it again. Any other saved
 * address is a deliberate choice and stays.
 */
class LeaveTemporaryReportingServer implements DataPatchInterface
{
    /** SHA-256 of the retired host name. */
    public const RETIRED_HOST = 'a885ea7bf7982637b310ee4d7997596422b241a0c983f011541cff0f66974f80';

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function apply(): self
    {
        $db = $this->resource->getConnection();
        $config = $this->resource->getTableName('core_config_data');
        $endpoint = (string)$db->fetchOne($db->select()->from($config, ['value'])
            ->where('path = ?', ServerMove::ENDPOINT_PATH)->where('scope = ?', 'default')->where('scope_id = ?', 0));
        $host = strtolower((string)parse_url(trim($endpoint), PHP_URL_HOST));
        if ($host === '' || !hash_equals(self::RETIRED_HOST, hash('sha256', $host))) {
            return $this;
        }
        $db->delete($config, ['path IN (?)' => [ServerMove::ENDPOINT_PATH, Registration::KEY_PATH]]);
        $db->delete($this->resource->getTableName('flag'), ['flag_code = ?' => Registration::FLAG_REGISTERED_FOR]);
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
