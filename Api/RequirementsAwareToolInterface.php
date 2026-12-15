<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Api;

use Scandiweb\Mcp\Api\Data\Requirement;

/**
 * A tool that only works on some Magento versions, editions or with some modules. When a requirement is unmet the
 * tool stays out of tools/list and a call gets "Not supported in this store: needs …".
 */
interface RequirementsAwareToolInterface extends ConnectorToolInterface
{
    /** @return Requirement[] all must hold */
    public function requirements(): array;
}
