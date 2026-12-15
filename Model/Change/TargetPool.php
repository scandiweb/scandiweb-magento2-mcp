<?php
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
