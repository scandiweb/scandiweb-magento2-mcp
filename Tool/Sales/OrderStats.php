<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Sales;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Magento\Store\Model\StoreManagerInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;

class OrderStats implements RoleScopedToolInterface
{
    private const MAX_ROWS = 400;

    public function __construct(
        private readonly CollectionFactory $collectionFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly AdminScope $adminScope
    ) {
    }

    public function toolName(): string
    {
        return 'sales_order_stats';
    }

    public function toolTitle(): string
    {
        return 'Order counts and revenue';
    }

    public function aiGuidance(): string
    {
        return 'Counts orders and sums revenue (base currency) in one call, grouped by status, day, month, store or currency, '
            . 'optionally within a date range or for one status/store. Use this for "how many orders / how much revenue" questions '
            . 'instead of paging through sales_order_search. Without a status filter canceled orders are left out of counts and revenue '
            . '(as in the report_* tools) and given as canceled_orders; with a status filter exactly that status is counted. Dates are compared in UTC.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'group_by' => ['type' => 'string', 'enum' => ['status', 'day', 'month', 'store', 'currency'], 'description' => 'Default: status.'],
                'created_from' => ['type' => 'string', 'maxLength' => 19, 'format' => 'datetime', 'description' => 'YYYY-MM-DD'],
                'created_to' => ['type' => 'string', 'maxLength' => 19, 'format' => 'datetime', 'description' => 'YYYY-MM-DD (inclusive)'],
                'status' => ['type' => 'string', 'maxLength' => 32],
                'store_id' => ['type' => 'integer', 'minimum' => 0],
            ],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Sales::actions_view';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $groupBy = $arguments['group_by'] ?? 'status';
        $key = match ($groupBy) {
            'day' => 'DATE(main_table.created_at)',
            'month' => "DATE_FORMAT(main_table.created_at, '%Y-%m')",
            'store' => 'main_table.store_id',
            'currency' => 'main_table.base_currency_code',
            default => 'main_table.status',
        };

        $collection = $this->filtered($arguments);
        $canceled = null;
        if (empty($arguments['status'])) {
            $canceled = (int)$this->filtered($arguments)->addFieldToFilter('main_table.state', Order::STATE_CANCELED)->getSize();
            $collection->addFieldToFilter('main_table.state', ['neq' => Order::STATE_CANCELED]);
        }

        $ordersTotal = (int)$collection->getSize();
        $select = $collection->getSelect();
        $select->reset(\Magento\Framework\DB\Select::COLUMNS)
            ->reset(\Magento\Framework\DB\Select::ORDER)
            ->columns([
                'group_key' => new \Zend_Db_Expr($key),
                'orders' => new \Zend_Db_Expr('COUNT(*)'),
                'revenue' => new \Zend_Db_Expr('SUM(main_table.base_grand_total)'),
                'currency' => 'main_table.base_currency_code',
            ])
            // Always split by currency: summing EUR and GBP into one number would be wrong.
            ->group(['group_key', 'currency'])
            ->order(in_array($groupBy, ['day', 'month'], true) ? 'group_key DESC' : 'orders DESC')
            ->limit(self::MAX_ROWS);

        $rows = [];
        foreach ($collection->getConnection()->fetchAll($select) as $row) {
            $item = [$groupBy => $row['group_key']];
            if ($groupBy === 'store') {
                $item['store_id'] = (int)$row['group_key'];
                unset($item['store']);
                $item['store_code'] = $this->storeCode((int)$row['group_key']);
            }
            $rows[] = $item + [
                'orders' => (int)$row['orders'],
                'revenue' => round((float)$row['revenue'], 2),
                'base_currency' => $row['currency'],
            ];
        }
        return ToolOutcome::ok([
            'group_by' => $groupBy,
            'filters' => array_diff_key($arguments, ['group_by' => 1]) ?: new \stdClass(),
            'orders_total' => $ordersTotal,
        ] + ($canceled !== null ? ['canceled_orders' => $canceled] : []) + [
            'rows' => $rows,
            'rows_truncated' => count($rows) === self::MAX_ROWS,
            'note' => 'Each row is one currency (sum of base_grand_total); never add up rows with different currencies. '
                . ($canceled !== null
                    ? 'Canceled orders are excluded from orders_total and the rows (counted in canceled_orders), as in the report_* tools.'
                    : 'Only orders with the given status are counted.')
                . ' Dates are compared in UTC.',
        ]);
    }

    private function filtered(array $arguments): Collection
    {
        $collection = $this->collectionFactory->create();
        if (!empty($arguments['created_from'])) {
            $collection->addFieldToFilter('main_table.created_at', ['gteq' => $arguments['created_from']]);
        }
        if (!empty($arguments['created_to'])) {
            $to = strlen($arguments['created_to']) === 10 ? $arguments['created_to'] . ' 23:59:59' : $arguments['created_to'];
            $collection->addFieldToFilter('main_table.created_at', ['lteq' => $to]);
        }
        if (!empty($arguments['status'])) {
            $collection->addFieldToFilter('main_table.status', $arguments['status']);
        }
        if (isset($arguments['store_id'])) {
            $collection->addFieldToFilter('main_table.store_id', $arguments['store_id']);
        }
        $scope = $this->adminScope->current();
        if ($scope->isRestricted()) {
            $collection->addFieldToFilter('main_table.store_id', ['in' => $scope->storeFilter()]);
        }
        return $collection;
    }

    private function storeCode(int $storeId): ?string
    {
        try {
            return $this->storeManager->getStore($storeId)->getCode();
        } catch (\Exception) {
            return null;
        }
    }
}
