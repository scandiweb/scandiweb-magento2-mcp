<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change;

/**
 * A target whose required ACL depends on what is changed (e.g. the config section).
 */
interface ScopedAclTargetInterface extends TargetInterface
{
    /**
     * @return string[]
     */
    public function requiredPermissionsForRef(string $ref): array;
}
