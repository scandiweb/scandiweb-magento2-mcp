<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change;

/**
 * A row target with something to tell after a write (e.g. catalog rules: when prices change). Stored with the change.
 */
interface NotingTargetInterface extends TargetInterface
{
    public function lastNote(): ?string;
}
