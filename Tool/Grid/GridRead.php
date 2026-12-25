<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Grid;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManagerInterface;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\OptionalToolInterface;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Grid\AdminContext;
use Scandiweb\Mcp\Model\Grid\CellFormatter;
use Scandiweb\Mcp\Model\Grid\GridCatalog;
use Scandiweb\Mcp\Model\Grid\GridPolicy;
use Scandiweb\Mcp\Model\Grid\GridReader;
use Scandiweb\Mcp\Model\Privacy\CustomerDataGuard;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;

class GridRead implements OptionalToolInterface, RoleScopedToolInterface
{
    private const MAX_OUTPUT = 60000;

    public function __construct(
        private readonly AdminContext $adminContext,
        private readonly GridPolicy $policy,
        private readonly CellFormatter $formatter,
        private readonly Config $config,
        private readonly McpTokenUserContext $userContext,
        private readonly LoggerInterface $logger,
        private readonly AdminScope $adminScope
    ) {
    }

    public function toolName(): string
    {
        return 'admin_grid_read';
    }

    public function toolTitle(): string
    {
        return 'Read a Magento admin grid';
    }

    public function aiGuidance(): string
    {
        return 'Reads rows of one admin grid by its name from admin_grid_list, as the admin page shows them. The answer names the columns and the possible filters. '
            . 'Filters: {"status":"1"} for text and select (value or label), {"price":{"from":"10","to":"20"}} for ranges, dates as YYYY-MM-DD. '
            . 'Prefer a dedicated tool when there is one (orders, products, CMS). Read-only. Personal data is redacted unless your role may see it.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'grid' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 120],
                'filters' => ['type' => 'object', 'description' => 'Filter name => value, or {"from","to"}.'],
                'search' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Keyword search, when the grid has it.'],
                'sort_by' => ['type' => 'string', 'maxLength' => 100],
                'sort_direction' => ['type' => 'string', 'enum' => ['ASC', 'DESC']],
                'columns' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 60, 'description' => 'Only these columns.'],
                'page_size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                'page' => ['type' => 'integer', 'minimum' => 1],
            ],
            'required' => ['grid'],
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
        return 'The REST bridge is switched off on this store; it also covers the admin grids.';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $name = (string)$arguments['grid'];
        try {
            $data = $this->adminContext->run(
                (int)$this->userContext->getIdentity()['admin_user_id'],
                ['namespace' => $name, 'isAjax' => 'true'],
                function (ObjectManagerInterface $admin) use ($name, $arguments): array {
                    $grid = $admin->create(GridCatalog::class)->all()[$name] ?? null;
                    if ($grid === null) {
                        throw new LocalizedException(__('There is no admin grid "%1". Find one with admin_grid_list.', $name));
                    }
                    if ($reason = $this->policy->denialReason($grid)) {
                        throw new LocalizedException(__($reason));
                    }
                    return $admin->create(GridReader::class)->read($name, function (array $described) use ($grid, $arguments): array {
                        if ($this->policy->refusesPeople($grid, array_keys($described['columns']))) {
                            throw new LocalizedException(__(CustomerDataGuard::REASON));
                        }
                        return $this->requestParams($described, $arguments);
                    });
                }
            );
        } catch (LocalizedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('MCP admin grid %s: %s', $name, $e->getMessage()), ['exception' => $e]);
            return ToolOutcome::fail(sprintf('The grid %s cannot be read outside its own admin page. Details are in the store log.', $name));
        }
        return $this->answer($name, $data, $arguments);
    }

    /**
     * Unknown names are refused: Magento would ignore them and return unfiltered rows.
     *
     * @throws LocalizedException
     */
    private function requestParams(array $grid, array $arguments): array
    {
        $names = array_unique(array_merge(array_keys($grid['columns']), array_keys($grid['filters'])));
        $personal = $this->policy->personalColumns($names);
        $refuse = static fn(string $field) => throw new LocalizedException(
            __('Filtering, sorting or searching by "%1" needs the role permission to see personal data; the values are hidden anyway.', $field)
        );
        $params = ['paging' => ['pageSize' => (int)($arguments['page_size'] ?? 20), 'current' => (int)($arguments['page'] ?? 1)], 'filters' => ['placeholder' => 'true']];
        foreach ((array)($arguments['filters'] ?? []) as $field => $value) {
            $field = (string)$field;
            if (!isset($grid['filters'][$field])) {
                throw new LocalizedException(__('This grid has no filter "%1". Filters: %2.', $field, implode(', ', array_keys($grid['filters'])) ?: 'none'));
            }
            if (in_array($field, $personal, true)) {
                $refuse($field);
            }
            $params['filters'][$field] = self::filterValue($field, $value, $grid['filters'][$field]);
        }
        if (isset($arguments['sort_by'])) {
            $field = (string)$arguments['sort_by'];
            if (!($grid['columns'][$field]['sortable'] ?? false)) {
                throw new LocalizedException(__('This grid cannot be sorted by "%1".', $field));
            }
            if (in_array($field, $personal, true)) {
                $refuse($field);
            }
            $params['sorting'] = ['field' => $field, 'direction' => $arguments['sort_direction'] ?? 'ASC'];
        }
        if (($arguments['search'] ?? '') !== '') {
            if (!$grid['search']) {
                throw new LocalizedException(__('This grid has no keyword search; use its filters: %1.', implode(', ', array_keys($grid['filters'])) ?: 'none'));
            }
            // The keyword also searches hidden columns, so counts would give their values away.
            if ($personal) {
                $refuse($personal[0]);
            }
            $params['search'] = $arguments['search'];
        }
        return $params;
    }

    /** @throws LocalizedException */
    private static function filterValue(string $field, mixed $value, array $filter): mixed
    {
        $range = (bool)preg_match('/range|date/i', $filter['type']);
        if ($range !== is_array($value)) {
            throw new LocalizedException($range
                ? __('The filter "%1" needs {"from": …, "to": …}.', $field)
                : __('The filter "%1" needs one value.', $field));
        }
        if ($range) {
            $value = array_filter(array_intersect_key($value, ['from' => 1, 'to' => 1]), static fn($v): bool => is_scalar($v) && $v !== '');
            if (!$value) {
                throw new LocalizedException(__('The filter "%1" needs {"from": …, "to": …}.', $field));
            }
            foreach (GridReader::isDate($filter['type']) ? $value : [] as $date) {
                $parsed = \DateTime::createFromFormat('!Y-m-d', (string)$date);
                if (!$parsed || $parsed->format('Y-m-d') !== (string)$date) {
                    throw new LocalizedException(__('The filter "%1" needs dates as YYYY-MM-DD.', $field));
                }
            }
            return array_map('strval', $value);
        }
        $value = is_bool($value) ? (string)(int)$value : (string)$value;
        if ($filter['options'] && !isset($filter['options'][$value])) {
            foreach ($filter['options'] as $key => $label) {
                if (mb_strtolower($label) === mb_strtolower(trim($value))) {
                    return (string)$key;
                }
            }
            throw new LocalizedException(__('The filter "%1" has no value "%2". Values: %3.', $field, $value, implode(', ', array_slice($filter['options'], 0, 40))));
        }
        return $value;
    }

    private function answer(string $name, array $data, array $arguments): ToolOutcome
    {
        $columns = $data['columns'];
        if ($only = (array)($arguments['columns'] ?? [])) {
            if ($unknown = array_diff($only, array_keys($columns))) {
                return ToolOutcome::fail(sprintf('This grid has no column %s. Columns: %s.', implode(', ', $unknown), implode(', ', array_keys($columns))));
            }
            $columns = array_intersect_key($columns, array_flip($only));
        }
        $personal = $this->policy->personalColumns(array_keys($data['columns']));
        $rows = [];
        foreach ($data['rows'] as $row) {
            $cells = [];
            foreach ($columns as $column => $info) {
                $cell = $this->formatter->format($row[$column], $info['options'], in_array($column, $personal, true), (string)$column);
                if ($cell !== null) {
                    $cells[$column] = $cell;
                }
            }
            $rows[] = $cells;
        }
        $filters = [];
        foreach ($data['filters'] as $filter => $info) {
            if (!in_array($filter, $personal, true)) {
                $filters[$filter] = ['type' => $info['type']] + ($info['options'] ? ['values' => GridReader::shortOptions($info['options'])] : []);
            }
        }
        $result = [
            'grid' => $name,
            'total' => $data['total'],
            'page' => (int)($arguments['page'] ?? 1),
            'columns' => array_map(static fn(array $c): string => $c['label'], $columns),
            'rows' => $rows,
            'filters' => $filters,
            'keyword_search' => $data['search'] && !$personal,
            'pii_redacted' => $personal !== [],
        ] + ($this->adminScope->current()->isRestricted() ? ['websites' => 'Only rows of the websites your admin role covers. Rows for all store views may be left out, as on the admin page.'] : []);
        $size = strlen((string)json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $size > self::MAX_OUTPUT
            ? ToolOutcome::fail(sprintf('The result is too large (%d bytes). Ask for fewer columns or a smaller page_size.', $size))
            : ToolOutcome::ok($result);
    }
}
