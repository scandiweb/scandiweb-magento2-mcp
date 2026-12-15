<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Model;

class Clock
{
    public function now(): int
    {
        return time();
    }
}
