<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Inventory;

use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Scandiweb\Mcp\Api\OptionalToolInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Acl\ScopeRules;
use Scandiweb\Mcp\Model\Clock;
use Scandiweb\Mcp\Model\Inventory\Msi;
use Scandiweb\Mcp\Model\Inventory\StockData;

class LowStock implements RoleScopedToolInterface, OptionalToolInterface
{
    private const GROUPS = [
        'out_of_stock' => 'Out of stock: status out of stock or quantity 0 or less. Best sellers first.',
        'low_stock' => 'In stock but quantity below the product\'s "Notify for Quantity Below" threshold (Magento\'s low stock rule). Lowest first.',
        'restock_candidates' => 'Products that sold in the last `days` days and whose available stock lasts fewer than `cover_days` days at that rate. Shortest cover first.',
    ];

    public function __construct(
        private readonly StockData $data,
        private readonly Msi $msi,
        private readonly StockConfigurationInterface $stockConfiguration,
        private readonly Clock $clock,
        private readonly AdminScope $adminScope,
        private readonly ScopeRules $scopeRules,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    public function toolName(): string
    {
        return 'inventory_low_stock_report';
    }

    public function toolTitle(): string
    {
        return 'Low stock, out of stock and restock candidates';
    }

    public function aiGuidance(): string
    {
        return 'Stock that needs attention, in three groups with a total count each: out of stock, low stock (below the notify threshold), '
            . 'and restock candidates (fewer than cover_days of stock left at the sales rate of the last `days` days, from order items). '
            . 'With Multi-Source Inventory, out/low are per source and restock is per stock (the stock a website sells from). '
            . 'Only enabled products that hold a quantity. Each item says whether stock is managed; unmanaged stock does not stop sales. '
            . 'Use inventory_stock_get for one SKU, inventory_stock_bulk_update to propose new quantities.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 365, 'description' => 'Sales window for the sales rate. Default 30.'],
                'cover_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 365, 'description' => 'Restock when stock lasts fewer days than this. Default 14.'],
                'source_code' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Only this source (out of stock and low stock).'],
                'stock_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only this stock (restock candidates).'],
                'website_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only products of this website, the sources it sells from and its orders.'],
                'managed_only' => ['type' => 'boolean', 'description' => 'Only products whose stock is managed. Default false.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Items listed per group. Default 20.'],
                'only' => ['type' => 'string', 'enum' => array_keys(self::GROUPS), 'description' => 'Return just this group.'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Catalog::products';
    }

    public function isOffered(): bool
    {
        return !$this->msi->isPartial();
    }

    public function notOfferedReason(): string
    {
        return $this->msi->partialReason();
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $days = (int)($arguments['days'] ?? 30);
        $cover = (int)($arguments['cover_days'] ?? 14);
        $limit = (int)($arguments['limit'] ?? 20);
        $managedOnly = (bool)($arguments['managed_only'] ?? false);
        $since = gmdate('Y-m-d H:i:s', $this->clock->now() - $days * 86400);
        $groups = [];
        $scope = $this->adminScope->current();
        $this->limit = $scope->isRestricted()
            ? ['stores' => $scope->storeIds(), 'websites' => $scope->relevantWebsiteIds(), 'sources' => $this->scopeRules->allowedSources($scope, false)]
            : null;
        if (isset($arguments['website_id'])) {
            $this->limit = $this->websiteLimit((int)$arguments['website_id'], $this->limit);
        }
        foreach (array_keys(self::GROUPS) as $group) {
            if (isset($arguments['only']) && $arguments['only'] !== $group) {
                continue;
            }
            $select = $group === 'restock_candidates'
                ? $this->restock($since, $days, $cover, $managedOnly, $arguments['stock_id'] ?? null)
                : $this->sourceLevel($group, $since, $managedOnly, $arguments['source_code'] ?? null);
            $total = (int)$this->data->connection()->fetchOne('SELECT COUNT(*) FROM (' . $select . ') t');
            $items = array_map(fn($r) => $this->item($r, $days), $this->data->connection()->fetchAll($select->limit($limit)));
            $groups[$group] = ['meaning' => self::GROUPS[$group], 'total_count' => $total, 'items' => $items, 'has_more' => $total > count($items)];
        }
        $manageDefault = (bool)$this->stockConfiguration->getManageStock();
        return ToolOutcome::ok([
            'multi_source_inventory' => $this->msi->isEnabled(),
            'sales_window' => ['days' => $days, 'since_utc' => $since],
            'cover_days' => $cover,
            'store_defaults' => [
                'manage_stock' => $manageDefault,
                'notify_stock_qty' => (float)$this->stockConfiguration->getNotifyStockQty(),
            ],
            'groups' => $groups,
            'note' => $manageDefault ? null
                : 'Manage Stock is off by default on this store: for products without their own setting, quantities do not limit sales (stock_managed false).',
        ]);
    }

    /** Role scopes: stores, websites and sources the admin may see; null when unrestricted. */
    private ?array $limit = null;

    /**
     * Narrows the role limit to one website: its store views' orders, its products and the sources its stock sells from.
     */
    private function websiteLimit(int $websiteId, ?array $role): array
    {
        if ($role !== null && !in_array($websiteId, array_map('intval', $role['websites']), true)) {
            throw new LocalizedException(__('Website %1 is outside the ones your admin role may access (role scopes).', $websiteId));
        }
        try {
            $stores = array_values(array_map('intval', $this->storeManager->getWebsite($websiteId)->getStoreIds()));
        } catch (\Magento\Framework\Exception\NoSuchEntityException|\DomainException) {
            throw new LocalizedException(__('No website with id %1.', $websiteId));
        }
        $sources = array_keys($this->msi->sourcesForWebsite($websiteId));
        return [
            'stores' => $role !== null ? array_values(array_intersect($stores, $role['stores'])) : $stores,
            'websites' => [$websiteId],
            'sources' => ($role !== null ? array_values(array_intersect($sources, $role['sources'])) : $sources) ?: [''],
        ];
    }

    private function sourceLevel(string $group, string $since, bool $managedOnly, ?string $sourceCode): Select
    {
        $c = $this->data->connection();
        $notifyDefault = (float)$this->stockConfiguration->getNotifyStockQty();
        if ($this->msi->isEnabled()) {
            $select = $c->select()
                ->from(['si' => $this->data->table('inventory_source_item')], ['sku' => 'si.sku', 'source_code' => 'si.source_code', 'qty' => 'si.quantity', 'in_stock' => 'si.status'])
                ->join(['src' => $this->data->table('inventory_source')], 'src.source_code = si.source_code AND src.enabled = 1', [])
                ->joinLeft(['lsc' => $this->data->table('inventory_low_stock_notification_configuration')], 'lsc.sku = si.sku AND lsc.source_code = si.source_code', []);
            $this->data->joinProduct($select, 'pe.sku = si.sku', $managedOnly, $this->limit['websites'] ?? null);
            if ($this->limit !== null) {
                $select->where('si.source_code IN (?)', $this->limit['sources']);
            }
            $qty = 'si.quantity';
            $inStock = 'si.status';
            $threshold = sprintf('IFNULL(lsc.notify_stock_qty, %F)', $notifyDefault);
            if ($sourceCode !== null) {
                $select->where('si.source_code = ?', $sourceCode);
            }
        } else {
            $select = $c->select()->from(['li' => $this->data->table('cataloginventory_stock_item')], ['qty' => 'li.qty', 'in_stock' => 'li.is_in_stock', 'source_code' => new \Zend_Db_Expr("'default'")])
                ->where('li.website_id = 0');
            $this->data->joinProduct($select, 'pe.entity_id = li.product_id', $managedOnly, $this->limit['websites'] ?? null);
            $select->columns(['sku' => 'pe.sku']);
            $qty = 'IFNULL(li.qty, 0)';
            $inStock = 'li.is_in_stock';
            $threshold = sprintf('IF(li.use_config_notify_stock_qty = 1, %F, IFNULL(li.notify_stock_qty, 0))', $notifyDefault);
        }
        $select->joinLeft(['sold' => $this->data->soldSelect($since, false, null, $this->limit['stores'] ?? null)], 'sold.sku = pe.sku', ['sold' => new \Zend_Db_Expr('IFNULL(sold.sold, 0)')])
            ->columns(['threshold' => new \Zend_Db_Expr($threshold)]);
        if ($group === 'out_of_stock') {
            $select->where("($inStock = 0 OR $qty <= 0)")->order(['sold DESC', 'sku ASC']);
        } else {
            $select->where("$inStock = 1 AND $qty > 0 AND $qty < $threshold")->order(['qty ASC', 'sold DESC']);
        }
        return $select;
    }

    private function restock(string $since, int $days, int $cover, bool $managedOnly, ?int $stockId): Select
    {
        $c = $this->data->connection();
        $msi = $this->msi->isEnabled();
        $select = $c->select()->from(['sold' => $this->data->soldSelect($since, true, null, $this->limit['stores'] ?? null)], ['sku' => 'sold.sku', 'sold' => 'sold.sold'])
            ->where('sold.sold > 0');
        $this->data->joinProduct($select, 'pe.sku = sold.sku', $managedOnly, $this->limit['websites'] ?? null);
        if ($msi) {
            $onHand = $c->select()
                ->from(['si' => $this->data->table('inventory_source_item')], ['sku' => 'si.sku', 'qty' => new \Zend_Db_Expr('SUM(si.quantity)')])
                ->join(['l' => $this->data->table('inventory_source_stock_link')], 'l.source_code = si.source_code', ['stock_id' => 'l.stock_id'])
                ->join(['src' => $this->data->table('inventory_source')], 'src.source_code = si.source_code AND src.enabled = 1', [])
                ->where('si.status = 1')
                ->group(['si.sku', 'l.stock_id']);
            $reserved = $c->select()
                ->from(['r' => $this->data->table('inventory_reservation')], ['sku' => 'r.sku', 'stock_id' => 'r.stock_id', 'qty' => new \Zend_Db_Expr('SUM(r.quantity)')])
                ->group(['r.sku', 'r.stock_id']);
            $select->columns(['stock_id' => 'sold.stock_id'])
                ->joinLeft(['oh' => $onHand], 'oh.sku = sold.sku AND oh.stock_id = sold.stock_id', [])
                ->joinLeft(['res' => $reserved], 'res.sku = sold.sku AND res.stock_id = sold.stock_id', [])
                ->joinLeft(['stk' => $this->data->table('inventory_stock')], 'stk.stock_id = sold.stock_id', ['stock' => 'stk.name']);
            $onHandExpr = 'IFNULL(oh.qty, 0)';
            $available = 'IFNULL(oh.qty, 0) + IFNULL(res.qty, 0)';
            if ($stockId !== null) {
                $select->where('sold.stock_id = ?', $stockId);
            }
        } else {
            $onHandExpr = 'IF(csi.is_in_stock = 1, IFNULL(csi.qty, 0), 0)';
            $available = $onHandExpr;
        }
        $coverExpr = sprintf('(%s) / (sold.sold / %d)', $available, $days);
        $select->columns([
            'qty' => new \Zend_Db_Expr($onHandExpr),
            'available' => new \Zend_Db_Expr($available),
            'days_of_cover' => new \Zend_Db_Expr($coverExpr),
        ])->where("$coverExpr < ?", $cover)->order(['days_of_cover ASC', 'sold DESC']);
        return $select;
    }

    private function item(array $r, int $days): array
    {
        $sold = (float)$r['sold'];
        $item = ['sku' => $r['sku'], 'name' => $r['name']];
        foreach (['source_code', 'stock_id', 'stock'] as $key) {
            if (isset($r[$key])) {
                $item[$key] = $key === 'stock_id' ? (int)$r[$key] : $r[$key];
            }
        }
        $item['qty'] = (float)$r['qty'];
        if (isset($r['in_stock'])) {
            $item['in_stock'] = (bool)$r['in_stock'];
        }
        if (isset($r['threshold'])) {
            $item['notify_below'] = (float)$r['threshold'];
        }
        if (isset($r['available'])) {
            $item['available_after_open_orders'] = (float)$r['available'];
            $item['days_of_cover'] = round((float)$r['days_of_cover'], 1);
        }
        $item['sold_in_window'] = $sold;
        $item['sold_per_day'] = round($sold / $days, 2);
        $item['stock_managed'] = (bool)$r['stock_managed'];
        return $item;
    }
}
