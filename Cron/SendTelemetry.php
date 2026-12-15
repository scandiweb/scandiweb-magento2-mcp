<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Cron;

use Scandiweb\Mcp\Model\Telemetry\Sender;

class SendTelemetry
{
    public function __construct(private readonly Sender $sender)
    {
    }

    public function execute(): void
    {
        $this->sender->send();
    }
}
