<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Tool\Record;

use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\OptionalToolInterface;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Record\RecordCatalog;
use Scandiweb\Mcp\Model\Record\RecordFields;
use Scandiweb\Mcp\Model\Record\RecordPolicy;

class RecordTypeList implements OptionalToolInterface
{
    public function __construct(
        private readonly RecordCatalog $catalog,
        private readonly RecordPolicy $policy,
        private readonly RecordFields $fields,
        private readonly Config $config
    ) {
    }

    public function toolName(): string
    {
        return 'record_type_list';
    }

    public function toolTitle(): string
    {
        return 'Find records of extensions without an API';
    }

    public function aiGuidance(): string
    {
        return 'Lists the kinds of records installed modules store that have no REST route, with their fields and whether you may read or change them. '
            . 'Use it when no dedicated tool and no REST route (api_routes_search) fits; then record_read and record_propose. '
            . 'For a list as the admin shows it, see admin_grid_list.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Part of the module or record name, e.g. "mageworx redirect"'],
                'only_usable' => ['type' => 'boolean', 'description' => 'Default true: hide records you cannot read.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Scandiweb_Mcp::use';
    }

    public function isOffered(): bool
    {
        return $this->config->isApiBridgeEnabled();
    }

    public function notOfferedReason(): string
    {
        return 'The REST bridge is switched off on this store; it also covers the records of extensions.';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $words = preg_split('/[\s_\/]+/', mb_strtolower(trim((string)($arguments['query'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $found = [];
        foreach ($this->catalog->all() as $type) {
            $subject = mb_strtolower($type['name']);
            if (array_filter($words, static fn(string $word): bool => !str_contains($subject, $word))) {
                continue;
            }
            $reason = $this->policy->readDenial($type);
            if ($reason !== null && ($arguments['only_usable'] ?? true)) {
                continue;
            }
            $row = ['record' => $type['name'], 'usable' => $reason === null];
            if ($reason !== null) {
                $found[] = $row + ['why_not' => $reason];
                continue;
            }
            $fields = $this->fields->describe($type['entity']);
            $found[] = $row + [
                'can_search' => $type['search'],
                'can_change' => $this->policy->writeDenial($type) === null,
                'fields' => array_keys($fields),
                'read_only_fields' => array_values(array_diff(array_keys($fields), RecordFields::writable($fields))),
            ];
        }
        $shown = array_slice($found, 0, (int)($arguments['limit'] ?? 30));
        return ToolOutcome::ok(['total' => count($found), 'shown' => count($shown), 'records' => $shown]);
    }
}
