<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Tool\Record;

use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\OptionalToolInterface;
use Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Privacy\UnknownFields;
use Scandiweb\Mcp\Model\Record\RecordCatalog;
use Scandiweb\Mcp\Model\Record\RecordFields;
use Scandiweb\Mcp\Model\Record\RecordPolicy;
use Scandiweb\Mcp\Model\Record\RecordStore;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

class RecordRead implements OptionalToolInterface
{
    private const MAX_OUTPUT = 60000;
    private const CONDITIONS = ['eq', 'neq', 'like', 'in', 'nin', 'gt', 'lt', 'gteq', 'lteq', 'null', 'notnull'];

    public function __construct(
        private readonly RecordCatalog $catalog,
        private readonly RecordPolicy $policy,
        private readonly RecordFields $fields,
        private readonly RecordStore $store,
        private readonly PiiMasker $piiMasker,
        private readonly SensitiveDataScrubber $scrubber,
        private readonly LoggerInterface $logger,
        private readonly Config $config
    ) {
    }

    public function toolName(): string
    {
        return 'record_read';
    }

    public function toolTitle(): string
    {
        return 'Read records of an extension without an API';
    }

    public function aiGuidance(): string
    {
        return 'Reads one record by id, or searches when record_type_list says can_search. Values are raw (ids, not labels). '
            . 'When searching is not possible, find the id in the extension\'s admin grid (admin_grid_read).';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'record' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Name from record_type_list, e.g. "MageWorx_SeoRedirects/CustomRedirect"'],
                'id' => ['type' => 'string', 'maxLength' => 200],
                'filters' => ['type' => 'array', 'maxItems' => 10, 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'field' => ['type' => 'string', 'maxLength' => 100],
                        'value' => ['description' => 'Text or number; a list for in and nin; "%" as wildcard for like'],
                        'condition' => ['type' => 'string', 'enum' => self::CONDITIONS],
                    ],
                    'required' => ['field'],
                    'additionalProperties' => false,
                ]],
                'sort_by' => ['type' => 'string', 'maxLength' => 100],
                'sort_direction' => ['type' => 'string', 'enum' => ['ASC', 'DESC']],
                'page_size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                'page' => ['type' => 'integer', 'minimum' => 1],
            ],
            'required' => ['record'],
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
        $type = $this->catalog->get((string)$arguments['record']);
        if ($type === null) {
            return ToolOutcome::fail(sprintf('This store has no records "%s" without an API. Use record_type_list.', $arguments['record']));
        }
        if ($reason = $this->policy->readDenial($type)) {
            return ToolOutcome::fail($reason);
        }
        $about = ['record' => $type['name']];
        try {
            if (($arguments['id'] ?? '') !== '') {
                return $this->answer($about + ['id' => (string)$arguments['id'], 'values' => $this->clean($this->store->read($type, (string)$arguments['id']))]);
            }
            if (!$type['search']) {
                return ToolOutcome::fail('These records can only be read one by one: give an id. The extension\'s admin grid may list them (admin_grid_list).');
            }
            $filters = $this->filters($type, (array)($arguments['filters'] ?? []));
            $sortBy = isset($arguments['sort_by']) ? $this->field($type, (string)$arguments['sort_by']) : null;
            $page = (int)($arguments['page'] ?? 1);
            $found = $this->store->search($type, $filters, $sortBy, (string)($arguments['sort_direction'] ?? 'ASC'), (int)($arguments['page_size'] ?? 20), $page);
        } catch (LocalizedException $e) {
            return ToolOutcome::fail($e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->error('MCP record_read ' . $type['name'] . ': ' . $e->getMessage(), ['exception' => $e]);
            return ToolOutcome::fail('The extension\'s own code failed on this read; the error is in the store log. Try without filters and sorting, or read one record by id. Its admin grid may work too (admin_grid_list).');
        }
        return $this->answer($about + ['total' => $found['total'], 'page' => $page, 'records' => array_map($this->clean(...), $found['records'])]);
    }

    private function answer(array $data): ToolOutcome
    {
        $size = strlen((string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $size > self::MAX_OUTPUT
            ? ToolOutcome::fail(sprintf('The result is too large (%d bytes). Use a smaller page_size or more filters.', $size))
            : ToolOutcome::ok($data);
    }

    private function clean(array $values): array
    {
        $values = RecordPolicy::withoutSecrets($values);
        return $this->piiMasker->canSeePii() ? $values : (array)UnknownFields::hide($this->scrubber->scrub($values), true);
    }

    private function filters(array $type, array $filters): array
    {
        $out = [];
        foreach ($filters as $filter) {
            $condition = (string)($filter['condition'] ?? 'eq');
            $value = $filter['value'] ?? null;
            if (in_array($condition, ['null', 'notnull'], true)) {
                $value = true;
            } elseif (in_array($condition, ['in', 'nin'], true)) {
                $value = array_values(array_filter((array)$value, 'is_scalar'));
            }
            if ($value === null || $value === [] || (is_array($value) && !in_array($condition, ['in', 'nin'], true))) {
                throw new LocalizedException(__('The filter on "%1" needs a value.', $filter['field']));
            }
            $out[] = ['field' => $this->field($type, (string)$filter['field']), 'value' => $value, 'condition' => $condition];
        }
        return $out;
    }

    /** Hidden values could be rebuilt from counts, so filtering and sorting on them is refused. */
    private function field(array $type, string $field): string
    {
        $fields = array_keys($this->fields->describe($type['entity']));
        if (!in_array($field, $fields, true)) {
            throw new LocalizedException(__('These records have no field "%1". Fields: %2.', $field, implode(', ', $fields)));
        }
        if (RecordPolicy::isSecret($field) || (!$this->piiMasker->canSeePii() && $field !== 'name' && SensitiveDataScrubber::isPersonal($field))) {
            throw new LocalizedException(__('Filtering or sorting by "%1" is not possible: its values are hidden.', $field));
        }
        return $field;
    }
}
