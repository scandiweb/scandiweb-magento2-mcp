<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Report;

use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Report\SalesReport;

class Bestsellers implements RoleScopedToolInterface
{
    public function __construct(private readonly SalesReport $report)
    {
    }

    public function toolName(): string
    {
        return 'report_bestsellers';
    }

    public function toolTitle(): string
    {
        return 'Bestsellers by units and by revenue';
    }

    public function aiGuidance(): string
    {
        return 'Best-selling products for a period from order lines: ranked by units ordered, and by net revenue (row total after discount, '
            . 'excluding tax) per currency. A configurable product counts once per line (not again for its child). '
            . 'Filter by store/website and by category (with its subcategories by default). group_by "sku" splits configurables into variants.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'period' => SalesReport::periodSchema('Default last_30_days.'),
                'sort_by' => ['type' => 'string', 'enum' => ['both', 'qty', 'revenue'], 'description' => 'Default both.'],
                'group_by' => ['type' => 'string', 'enum' => ['product', 'sku'], 'description' => 'product (default): a configurable is one row; sku: one row per ordered variant SKU.'],
                'category_id' => ['type' => 'integer', 'minimum' => 1],
                'include_subcategories' => ['type' => 'boolean', 'description' => 'Default true.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Rows per list. Default 10.'],
            ] + SalesReport::scopeSchema(),
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return SalesReport::BESTSELLERS_ACL;
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $storeIds = $this->report->storeIds($arguments);
        $period = $this->report->period($arguments['period'] ?? null, 'last_30_days', $storeIds);
        return ToolOutcome::ok([
            'scope' => $this->report->scopeLabel($storeIds),
            'period' => $period,
            'filters' => array_intersect_key($arguments, array_flip(['category_id', 'include_subcategories', 'group_by'])) ?: new \stdClass(),
        ] + $this->report->bestsellers($period, $storeIds, $arguments) + [
            'note' => SalesReport::NOTE . ' Units are qty ordered (refunded units shown separately). '
                . 'Category filter uses current category assignments.',
        ]);
    }
}
