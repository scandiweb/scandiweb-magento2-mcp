<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Health;

use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\ConnectorToolInterface;
use Scandiweb\Mcp\Model\Health\StoreHealth;

class CronStatus implements ConnectorToolInterface
{
    public function __construct(private readonly StoreHealth $health)
    {
    }

    public function toolName(): string
    {
        return 'health_cron_status';
    }

    public function toolTitle(): string
    {
        return 'Cron status';
    }

    public function aiGuidance(): string
    {
        return 'Whether cron ran in the last 15 minutes, and per cron group: last success, last error with its message, running and stuck jobs '
            . '(running longer than stuck_minutes), missed and pending counts; plus the jobs with problems. From cron_schedule, which keeps only recent history. '
            . 'Times are UTC. Error messages are redacted.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'stuck_minutes' => ['type' => 'integer', 'minimum' => 5, 'maximum' => 1440, 'description' => 'A "running" job older than this counts as stuck. Default 60.'],
                'group' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Only this cron group (e.g. default, index, consumers).'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return StoreHealth::TOOLS_ACL;
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        return ToolOutcome::ok($this->health->cron((int)($arguments['stuck_minutes'] ?? 60), $arguments['group'] ?? null));
    }
}
