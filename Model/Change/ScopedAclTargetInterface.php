<?php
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
