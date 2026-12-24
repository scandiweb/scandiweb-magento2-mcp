<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Report;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Clock;

/**
 * Read-only sales aggregation for the report tools (no Magento API aggregates by period, store and currency).
 * Money is always base currency and always split by currency; canceled orders are left out.
 */
class SalesReport
{
    public const ORDERS_ACL = 'Magento_Reports::salesroot_sales';
    public const BESTSELLERS_ACL = 'Magento_Reports::bestsellers';
    public const COUPONS_ACL = 'Magento_Reports::coupons';
    public const REFUNDS_ACL = 'Magento_Reports::refunded';
    public const TAX_ACL = 'Magento_Reports::tax';
    public const PRESETS = ['today', 'yesterday', 'last_7_days', 'last_30_days', 'this_month', 'last_month', 'this_year', 'last_year'];
    public const NOTE = 'Money is in each store\'s base currency (base_grand_total etc.), one row per currency: never add up different currencies. '
        . 'Canceled orders are excluded. Periods are calendar days in the store timezone.';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly TimezoneInterface $timezone,
        private readonly StoreManagerInterface $storeManager,
        private readonly Clock $clock,
        private readonly ProductResource $productResource,
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly CategoryCollectionFactory $categoryCollectionFactory,
        private readonly AdminScope $adminScope
    ) {
    }

    public static function periodSchema(string $description): array
    {
        return [
            'type' => 'object',
            'description' => $description . ' Give a preset, or from/to (YYYY-MM-DD, inclusive, store timezone).',
            'properties' => [
                'preset' => ['type' => 'string', 'enum' => self::PRESETS],
                'from' => ['type' => 'string', 'format' => 'date', 'maxLength' => 10],
                'to' => ['type' => 'string', 'format' => 'date', 'maxLength' => 10],
            ],
            'additionalProperties' => false,
        ];
    }

    public static function scopeSchema(): array
    {
        return [
            'store_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only this store view.'],
            'website_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only the store views of this website.'],
        ];
    }

    public function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    public function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }

    /**
     * @param int[]|null $storeIds the report's store filter (see storeIds()); its timezone sets the day boundaries
     * @return array{label: string, from: string, to: string, from_utc: string, to_utc_exclusive: string, timezone: string, timezone_note?: string}
     */
    public function period(?array $spec, string $default = 'last_30_days', ?array $storeIds = null): array
    {
        [$tz, $tzNote] = $this->timezoneFor($storeIds);
        $today = (new \DateTimeImmutable('@' . $this->clock->now()))->setTimezone($tz)->setTime(0, 0);
        $spec = $spec ?: ['preset' => $default];
        if (isset($spec['from']) || isset($spec['to'])) {
            if (empty($spec['from']) || empty($spec['to'])) {
                throw new LocalizedException(__('Give both "from" and "to" for a custom period.'));
            }
            $from = new \DateTimeImmutable($spec['from'], $tz);
            $to = new \DateTimeImmutable($spec['to'], $tz);
            if ($to < $from) {
                throw new LocalizedException(__('"to" (%1) is before "from" (%2).', $spec['to'], $spec['from']));
            }
            $label = $spec['from'] . ' to ' . $spec['to'];
        } else {
            $label = (string)($spec['preset'] ?? $default);
            [$from, $to] = match ($label) {
                'today' => [$today, $today],
                'yesterday' => [$today->modify('-1 day'), $today->modify('-1 day')],
                'last_7_days' => [$today->modify('-6 days'), $today],
                'this_month' => [$today->modify('first day of this month'), $today],
                'last_month' => [$today->modify('first day of last month'), $today->modify('last day of last month')],
                'this_year' => [$today->setDate((int)$today->format('Y'), 1, 1), $today],
                'last_year' => [$today->setDate((int)$today->format('Y') - 1, 1, 1), $today->setDate((int)$today->format('Y') - 1, 12, 31)],
                default => [$today->modify('-29 days'), $today],
            };
        }
        $utc = new \DateTimeZone('UTC');
        return [
            'label' => $label,
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'from_utc' => $from->setTimezone($utc)->format('Y-m-d H:i:s'),
            'to_utc_exclusive' => $to->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'),
            'timezone' => $tz->getName(),
        ] + ($tzNote !== null ? ['timezone_note' => $tzNote] : []);
    }

    /**
     * @return array{0: \DateTimeZone, 1: ?string} the filtered stores' timezone, or the default one when they differ
     */
    private function timezoneFor(?array $storeIds): array
    {
        $default = $this->timezone->getConfigTimezone() ?: 'UTC';
        $zones = [];
        foreach ($storeIds ?? [] as $id) {
            try {
                $code = $this->storeManager->getStore($id)->getCode();
            } catch (NoSuchEntityException) {
                continue;
            }
            $zones[$this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, $code) ?: $default] = true;
        }
        if (count($zones) > 1) {
            return [new \DateTimeZone($default), sprintf(
                'The selected store views use different timezones (%s); days follow the default timezone %s.',
                implode(', ', array_keys($zones)),
                $default
            )];
        }
        return [new \DateTimeZone($zones ? array_key_first($zones) : $default), null];
    }

    /**
     * Store filter, limited to the admin's store views under role scopes.
     *
     * @return int[]|null store ids to filter on; null = all stores
     */
    public function storeIds(array $arguments): ?array
    {
        $ids = $this->requestedStoreIds($arguments);
        $scope = $this->adminScope->current();
        if (!$scope->isRestricted()) {
            return $ids;
        }
        if ($ids === null) {
            return $scope->storeFilter();
        }
        $allowed = array_values(array_intersect($ids, $scope->storeIds()));
        if (!$allowed) {
            throw new LocalizedException(__('That store view or website is outside the ones your admin role may access (role scopes).'));
        }
        return $allowed;
    }

    private function requestedStoreIds(array $arguments): ?array
    {
        if (isset($arguments['store_id'])) {
            try {
                $store = $this->storeManager->getStore((int)$arguments['store_id']);
            } catch (NoSuchEntityException) {
                throw new LocalizedException(__('No store view with id %1.', $arguments['store_id']));
            }
            if (isset($arguments['website_id']) && (int)$store->getWebsiteId() !== (int)$arguments['website_id']) {
                throw new LocalizedException(__('Store view %1 is not in website %2.', $arguments['store_id'], $arguments['website_id']));
            }
            return [(int)$store->getId()];
        }
        if (isset($arguments['website_id'])) {
            try {
                $ids = array_map('intval', $this->storeManager->getWebsite((int)$arguments['website_id'])->getStoreIds());
            } catch (NoSuchEntityException|\DomainException) {
                throw new LocalizedException(__('No website with id %1.', $arguments['website_id']));
            }
            return array_values($ids) ?: [-1];
        }
        return null;
    }

    /** @return array<int, array<string, mixed>>|string */
    public function scopeLabel(?array $storeIds): mixed
    {
        if ($storeIds === null) {
            return 'all stores';
        }
        $out = [];
        foreach ($storeIds as $id) {
            try {
                $store = $this->storeManager->getStore($id);
                $out[] = ['store_id' => $id, 'code' => $store->getCode(), 'website_id' => (int)$store->getWebsiteId()];
            } catch (NoSuchEntityException) {
                continue;
            }
        }
        return $out;
    }

    /**
     * Orders created in the period, canceled excluded, optional store filter. Alias "so".
     */
    public function orders(array $period, ?array $storeIds, array $columns = []): Select
    {
        $select = $this->connection()->select()
            ->from(['so' => $this->table('sales_order')], $columns)
            ->where('so.created_at >= ?', $period['from_utc'])
            ->where('so.created_at < ?', $period['to_utc_exclusive'])
            ->where('so.state <> ?', 'canceled');
        if ($storeIds !== null) {
            $select->where('so.store_id IN (?)', $storeIds);
        }
        return $select;
    }

    /**
     * Per base currency: orders, revenue, AOV, units, buying customers, discount, tax, shipping.
     *
     * @return array<string, array<string, float|int>>
     */
    public function totals(array $period, ?array $storeIds): array
    {
        $c = $this->connection();
        $select = $this->orders($period, $storeIds, [
            'currency' => 'so.base_currency_code',
            'orders' => new Expression('COUNT(*)'),
            'revenue' => new Expression('SUM(so.base_grand_total)'),
            'subtotal' => new Expression('SUM(so.base_subtotal)'),
            'discount' => new Expression('SUM(ABS(IFNULL(so.base_discount_amount, 0)))'),
            'tax' => new Expression('SUM(so.base_tax_amount)'),
            'shipping' => new Expression('SUM(so.base_shipping_amount)'),
            'refunded_on_these_orders' => new Expression('SUM(IFNULL(so.base_total_refunded, 0))'),
            'customers' => new Expression('COUNT(DISTINCT IF(so.customer_id IS NULL, CONCAT(\'g:\', LOWER(so.customer_email)), CONCAT(\'c:\', so.customer_id)))'),
            'guest_orders' => new Expression('SUM(so.customer_is_guest = 1)'),
        ])->group('so.base_currency_code');
        $units = $this->orders($period, $storeIds, ['currency' => 'so.base_currency_code'])
            ->join(['soi' => $this->table('sales_order_item')], 'soi.order_id = so.entity_id AND soi.parent_item_id IS NULL', [
                'units' => new Expression('SUM(soi.qty_ordered)'),
            ])->group('so.base_currency_code');
        $unitsBy = $c->fetchPairs($units);
        $out = [];
        foreach ($c->fetchAll($select) as $r) {
            $orders = (int)$r['orders'];
            $out[$r['currency']] = [
                'orders' => $orders,
                'revenue' => round((float)$r['revenue'], 2),
                'aov' => $orders ? round((float)$r['revenue'] / $orders, 2) : 0.0,
                'units' => (float)($unitsBy[$r['currency']] ?? 0),
                'customers' => (int)$r['customers'],
                'guest_orders' => (int)$r['guest_orders'],
                'subtotal' => round((float)$r['subtotal'], 2),
                'discount' => round((float)$r['discount'], 2),
                'tax' => round((float)$r['tax'], 2),
                'shipping' => round((float)$r['shipping'], 2),
                'refunded_on_these_orders' => round((float)$r['refunded_on_these_orders'], 2),
            ];
        }
        ksort($out);
        return $out;
    }

    /**
     * Customer accounts created in the period (registrations, not first orders).
     */
    public function newCustomers(array $period, ?array $storeIds): int
    {
        $c = $this->connection();
        $select = $c->select()->from($this->table('customer_entity'), [new Expression('COUNT(*)')])
            ->where('created_at >= ?', $period['from_utc'])
            ->where('created_at < ?', $period['to_utc_exclusive']);
        if ($storeIds !== null) {
            $websites = [];
            foreach ($storeIds as $id) {
                try {
                    $websites[] = (int)$this->storeManager->getStore($id)->getWebsiteId();
                } catch (NoSuchEntityException) {
                    continue;
                }
            }
            $select->where('website_id IN (?)', $websites ?: [-1]);
        }
        return (int)$c->fetchOne($select);
    }

    /**
     * Credit memos created in the period, per base currency.
     *
     * @return array<string, array<string, float|int>>
     */
    public function refunds(array $period, ?array $storeIds, ?string $groupBy = null): array
    {
        $c = $this->connection();
        $key = match ($groupBy) {
            'day' => 'DATE(cm.created_at)',
            'month' => "DATE_FORMAT(cm.created_at, '%Y-%m')",
            'store' => 'cm.store_id',
            default => "'total'",
        };
        $select = $c->select()->from(['cm' => $this->table('sales_creditmemo')], [
            'group_key' => new Expression($key),
            'currency' => 'cm.base_currency_code',
            'creditmemos' => new Expression('COUNT(*)'),
            'refunded' => new Expression('SUM(cm.base_grand_total)'),
            'tax_refunded' => new Expression('SUM(cm.base_tax_amount)'),
            'shipping_refunded' => new Expression('SUM(cm.base_shipping_amount)'),
            'adjustments' => new Expression('SUM(IFNULL(cm.base_adjustment, 0))'),
            'orders' => new Expression('COUNT(DISTINCT cm.order_id)'),
        ])
            ->where('cm.created_at >= ?', $period['from_utc'])
            ->where('cm.created_at < ?', $period['to_utc_exclusive'])
            ->group(['group_key', 'currency'])
            ->order(['group_key ASC', 'currency ASC']);
        if ($storeIds !== null) {
            $select->where('cm.store_id IN (?)', $storeIds);
        }
        $out = [];
        foreach ($c->fetchAll($select) as $r) {
            $row = [
                'creditmemos' => (int)$r['creditmemos'],
                'orders' => (int)$r['orders'],
                'refunded' => round((float)$r['refunded'], 2),
                'tax_refunded' => round((float)$r['tax_refunded'], 2),
                'shipping_refunded' => round((float)$r['shipping_refunded'], 2),
                'adjustments' => round((float)$r['adjustments'], 2),
            ];
            if ($groupBy === null) {
                $out[$r['currency']] = $row;
            } else {
                $out[] = [$groupBy => $groupBy === 'store' ? (int)$r['group_key'] : $r['group_key'], 'base_currency' => $r['currency']] + $row;
            }
        }
        return $out;
    }

    /**
     * Top products from top-level order items (parent_item_id IS NULL): a configurable counts once (its child row
     * is the same unit), a bundle once. A dynamic-price bundle keeps its money on the child rows, so those are summed.
     *
     * @return array{by_qty?: array, by_revenue?: array}
     */
    public function bestsellers(array $period, ?array $storeIds, array $options): array
    {
        $c = $this->connection();
        $limit = (int)($options['limit'] ?? 10);
        $bySku = ($options['group_by'] ?? 'product') === 'sku';
        $categoryIds = isset($options['category_id']) ? $this->categoryIds((int)$options['category_id'], (bool)($options['include_subcategories'] ?? true)) : null;
        $items = $this->table('sales_order_item');
        $revenue = "IF(soi.product_type = 'bundle' AND soi.base_row_total = 0, "
            . "(SELECT IFNULL(SUM(ch.base_row_total - IFNULL(ch.base_discount_amount, 0)), 0) FROM {$items} AS ch WHERE ch.parent_item_id = soi.item_id), "
            . 'soi.base_row_total - IFNULL(soi.base_discount_amount, 0))';
        $key = $bySku ? 'soi.sku' : 'IFNULL(soi.product_id, soi.sku)';
        $base = function () use ($period, $storeIds, $categoryIds, $key): Select {
            $select = $this->orders($period, $storeIds)
                ->join(['soi' => $this->table('sales_order_item')], 'soi.order_id = so.entity_id AND soi.parent_item_id IS NULL', [
                    'item_key' => new Expression($key),
                    'product_id' => new Expression('MAX(soi.product_id)'),
                    'sku' => new Expression('MAX(soi.sku)'),
                    'name' => new Expression('MAX(soi.name)'),
                    'product_type' => new Expression('MAX(soi.product_type)'),
                ])
                ->group('item_key');
            if ($categoryIds !== null) {
                $select->where(
                    'EXISTS (SELECT 1 FROM ' . $this->table('catalog_category_product')
                    . ' AS ccp WHERE ccp.product_id = soi.product_id AND ccp.category_id IN (?))',
                    $categoryIds ?: [-1]
                );
            }
            return $select;
        };
        $out = [];
        $sort = $options['sort_by'] ?? 'both';
        if ($sort !== 'revenue') {
            $select = $base()->columns([
                'qty' => new Expression('SUM(soi.qty_ordered)'),
                'qty_refunded' => new Expression('SUM(IFNULL(soi.qty_refunded, 0))'),
                'orders' => new Expression('COUNT(DISTINCT so.entity_id)'),
            ])->order(['qty DESC', 'item_key ASC'])->limit($limit);
            $rows = $c->fetchAll($select);
            $keys = array_column($rows, 'item_key');
            $money = [];
            if ($keys) {
                $m = $base()->reset(Select::COLUMNS)->columns([
                    'item_key' => new Expression($key),
                    'currency' => 'so.base_currency_code',
                    'revenue' => new Expression("SUM($revenue)"),
                ])->where("$key IN (?)", $keys)->group('currency');
                foreach ($c->fetchAll($m) as $r) {
                    $money[$r['item_key']][$r['currency']] = round((float)$r['revenue'], 2);
                }
            }
            $out['by_qty'] = $this->decorate(array_map(fn($r) => $this->bestsellerRow($r) + [
                'qty' => (float)$r['qty'],
                'qty_refunded' => (float)$r['qty_refunded'],
                'orders' => (int)$r['orders'],
                'net_revenue_by_currency' => $money[$r['item_key']] ?? new \stdClass(),
            ], $rows), $bySku);
        }
        if ($sort !== 'qty') {
            $currencies = $c->fetchCol($this->orders($period, $storeIds, ['so.base_currency_code'])->distinct());
            sort($currencies);
            foreach ($currencies as $currency) {
                $select = $base()->columns([
                    'net_revenue' => new Expression("SUM($revenue)"),
                    'qty' => new Expression('SUM(soi.qty_ordered)'),
                    'orders' => new Expression('COUNT(DISTINCT so.entity_id)'),
                ])->where('so.base_currency_code = ?', $currency)->order(['net_revenue DESC', 'item_key ASC'])->limit($limit);
                $out['by_revenue'][$currency] = $this->decorate(array_map(fn($r) => $this->bestsellerRow($r) + [
                    'net_revenue' => round((float)$r['net_revenue'], 2),
                    'qty' => (float)$r['qty'],
                    'orders' => (int)$r['orders'],
                ], $c->fetchAll($select)), $bySku);
            }
            $out['by_revenue'] ??= new \stdClass();
        }
        return $out;
    }

    private function bestsellerRow(array $r): array
    {
        return [
            'product_id' => $r['product_id'] !== null ? (int)$r['product_id'] : null,
            'sku' => $r['sku'],
            'name' => $r['name'],
            'product_type' => $r['product_type'],
        ];
    }

    /**
     * For product grouping, show the catalog SKU (the order line keeps the SKU as ordered: a configurable's line carries the chosen child's SKU, and SKUs can change after the order).
     */
    private function decorate(array $rows, bool $bySku): array
    {
        if ($bySku || !$rows) {
            return $rows;
        }
        $skus = [];
        foreach ($this->productResource->getProductsSku(array_filter(array_column($rows, 'product_id'))) as $r) {
            $skus[(int)$r['entity_id']] = $r['sku'];
        }
        foreach ($rows as &$row) {
            if (isset($skus[$row['product_id']]) && $skus[$row['product_id']] !== $row['sku']) {
                $row['ordered_sku'] = $row['sku'];
                $row['sku'] = $skus[$row['product_id']];
            }
        }
        return $rows;
    }

    /**
     * @return int[]
     */
    private function categoryIds(int $categoryId, bool $withChildren): array
    {
        try {
            $category = $this->categoryRepository->get($categoryId);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No category with id %1.', $categoryId));
        }
        if (!$withChildren) {
            return [$categoryId];
        }
        $ids = $this->categoryCollectionFactory->create()
            ->addFieldToFilter('path', ['like' => $category->getPath() . '/%'])
            ->getAllIds();
        return array_values(array_unique(array_merge([$categoryId], array_map('intval', $ids))));
    }
}
