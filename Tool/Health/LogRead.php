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
use Scandiweb\Mcp\Model\Health\LogExcerpt;
use Scandiweb\Mcp\Model\Health\StoreHealth;

class LogRead implements ConnectorToolInterface
{
    public function __construct(private readonly LogExcerpt $logs)
    {
    }

    public function toolName(): string
    {
        return 'health_log_read';
    }

    public function toolTitle(): string
    {
        return 'Read a store log';
    }

    public function aiGuidance(): string
    {
        return 'The newest entries of one Magento log in var/log (only the listed files). Max ' . LogExcerpt::MAX_LINES . ' lines / 64 KB. '
            . 'Optional plain-text filter (contains, case-insensitive) and since (UTC time or "30m", "6h", "2d"); with a filter the last 8 MB are searched. '
            . 'Passwords, tokens, keys and card numbers are redacted; e-mails are masked unless the role may see personal data.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'file' => ['type' => 'string', 'enum' => $this->logs->files()],
                'lines' => ['type' => 'integer', 'minimum' => 1, 'maximum' => LogExcerpt::MAX_LINES, 'description' => 'Default 50.'],
                'contains' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'description' => 'Only entries containing this text (not a regex).'],
                'since' => ['type' => 'string', 'maxLength' => 40, 'description' => 'Only entries at or after this time (UTC), e.g. "2026-12-14 10:00" or "2h".'],
            ],
            'required' => ['file'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return StoreHealth::LOGS_ACL;
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        return ToolOutcome::ok($this->logs->read(
            (string)$arguments['file'],
            (int)($arguments['lines'] ?? 50),
            $arguments['contains'] ?? null,
            $arguments['since'] ?? null
        ));
    }
}
