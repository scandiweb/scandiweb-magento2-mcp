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
 * A row target with something to tell after a write (e.g. catalog rules: when prices change). Stored with the change.
 */
interface NotingTargetInterface extends TargetInterface
{
    public function lastNote(): ?string;
}
