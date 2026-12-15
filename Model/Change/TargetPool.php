<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change;

class TargetPool
{
    /** @var TargetInterface[] */
    private array $targets = [];

    public function __construct(array $targets = [])
    {
        foreach ($targets as $target) {
            if ($target instanceof TargetInterface) {
                $this->targets[$target->getType()] = $target;
            }
        }
    }

    public function get(string $type): ?TargetInterface
    {
        return $this->targets[$type] ?? null;
    }
}
