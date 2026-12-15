<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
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
