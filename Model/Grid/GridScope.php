<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Grid;

use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Acl\RoleScope;

/**
 * Keeps the rows of a grid within the websites of the admin's role. The condition goes into the grid's own query, so
 * totals and pages are right too. A grid whose table does not say where its rows belong is refused: Magento would show
 * it whole. One instance per AdminContext.
 */
class GridScope
{
    public const NO_PROOF = 'Your admin role is limited to some websites (role scopes), and this grid does not say which website or store view its rows belong to.';
    private const WEBSITE_COLUMNS = ['website_id', 'store_website_id', 'website_ids', 'websites'];
    private const STORE_COLUMNS = ['store_id', 'store_ids', 'stores'];
    private const TEXT_TYPES = ['varchar', 'char', 'text', 'mediumtext', 'longtext', 'tinytext'];
    /** Link tables that do not follow the <table>_store / <table>_website name. */
    private const LINKS = ['catalog_product_entity' => ['catalog_product_website', 'product_id', 'entity_id', 'website_id']];

    /** The same for every website. */
    private const SHARED = ['customer_group_listing', 'product_attributes_listing', 'product_attributes_grid'];

    private ?RoleScope $scope = null;
    private bool $shared = false;
    /** @var array<int, array{0: AbstractDb, 1: string}> */
    private array $limited = [];

    public function set(RoleScope $scope): void
    {
        $this->scope = $scope;
    }

    public function open(string $grid): void
    {
        $this->shared = in_array($grid, self::SHARED, true);
        $this->limited = [];
    }

    public function isRestricted(): bool
    {
        return $this->scope !== null && !$this->scope->isAll() && !$this->shared;
    }

    /** @throws LocalizedException */
    public function limit(mixed $collection): void
    {
        if (!$this->isRestricted()) {
            return;
        }
        if (!$collection instanceof AbstractDb || $collection->isLoaded()) {
            throw new LocalizedException(__(self::NO_PROOF));
        }
        foreach ($this->limited as [$known]) {
            if ($known === $collection) {
                return;
            }
        }
        $condition = $this->condition($collection->getConnection(), $collection->getSelect());
        if ($condition === null) {
            throw new LocalizedException(__(self::NO_PROOF));
        }
        $collection->getSelect()->where($condition);
        $this->limited[] = [$collection, $condition];
    }

    /**
     * After the rows were read: they came from a limited query, and nothing took the condition out again.
     *
     * @throws LocalizedException
     */
    public function assertLimited(): void
    {
        if (!$this->isRestricted()) {
            return;
        }
        $loaded = 0;
        foreach ($this->limited as [$collection, $condition]) {
            if (!$collection->isLoaded()) {
                continue;
            }
            $loaded++;
            $where = (array)$collection->getSelect()->getPart(Select::WHERE);
            $present = array_filter($where, static fn($part): bool => str_contains((string)$part, $condition));
            // One "OR" beside it would let other rows in.
            $or = array_filter($where, static fn($part): bool => preg_match('/^\s*OR\b/i', (string)$part) === 1);
            if (!$present || $or || $collection->getSelect()->getPart(Select::UNION)) {
                throw new LocalizedException(__('This grid cannot be limited to the websites of your admin role (role scopes)%1.', $or ? ' with this search or filter' : ''));
            }
        }
        if ($loaded === 0) {
            throw new LocalizedException(__(self::NO_PROOF));
        }
    }

    /** Choices of a website or store view filter, without those of others. 0 means all. */
    public function options(string $column, array $options): array
    {
        if (!$this->isRestricted()) {
            return $options;
        }
        $own = in_array($column, self::WEBSITE_COLUMNS, true) ? $this->scope->relevantWebsiteIds()
            : (in_array($column, self::STORE_COLUMNS, true) ? $this->scope->storeIds() : null);
        return $own === null ? $options : array_filter(
            $options,
            static fn($id): bool => !is_numeric($id) || (int)$id === 0 || in_array((int)$id, $own, true),
            ARRAY_FILTER_USE_KEY
        );
    }

    private function condition(AdapterInterface $connection, Select $select): ?string
    {
        $alias = $table = null;
        foreach ((array)$select->getPart(Select::FROM) as $name => $from) {
            if ($from['joinType'] === Select::FROM) {
                if ($alias !== null) {
                    return null;
                }
                [$alias, $table] = [(string)$name, $from['tableName']];
            }
        }
        if ($alias === null || !is_string($table) || !$connection->isTableExists($table)) {
            return null;
        }
        $columns = $connection->describeTable($table);
        $conditions = [];
        foreach ([[self::WEBSITE_COLUMNS, $this->scope->websiteFilter()], [self::STORE_COLUMNS, $this->scope->storeFilter()]] as [$names, $ids]) {
            foreach (array_intersect($names, array_keys($columns)) as $column) {
                $conditions[] = $this->own($connection, $alias . '.' . $column, $columns[$column], $ids, $conditions !== []);
                break;
            }
        }
        if ($conditions) {
            return implode(' AND ', $conditions);
        }
        return $this->byLink($connection, $alias, $table, array_keys($columns));
    }

    /** The role's own ids and 0 (all). A second condition also takes rows that leave its column empty. */
    private function own(AdapterInterface $connection, string $field, array $column, array $ids, bool $orEmpty): string
    {
        $ids = array_map('intval', array_merge([0], $ids));
        $field = $connection->quoteIdentifier($field);
        $sql = in_array(strtolower((string)$column['DATA_TYPE']), self::TEXT_TYPES, true)
            ? implode(' OR ', array_map(static fn(int $id): string => sprintf("FIND_IN_SET('%d', REPLACE(%s, ' ', ''))", $id, $field), $ids))
            : sprintf('%s IN (%s)', $field, implode(', ', $ids));
        return '(' . $sql . ($orEmpty ? sprintf(' OR %s IS NULL', $field) : '') . ')';
    }

    private function byLink(AdapterInterface $connection, string $alias, string $table, array $columns): ?string
    {
        $links = [];
        foreach (self::LINKS as $main => [$link, $key, $id, $scopeColumn]) {
            if (str_ends_with($table, $main)) {
                $links[] = [substr($table, 0, -strlen($main)) . $link, $key, $id, $scopeColumn];
            }
        }
        foreach (['_website' => 'website_id', '_store' => 'store_id'] as $suffix => $scopeColumn) {
            if (!$connection->isTableExists($table . $suffix)) {
                continue;
            }
            $linkColumns = array_keys($connection->describeTable($table . $suffix));
            $keys = array_values(array_diff(array_intersect($linkColumns, $columns), ['store_id', 'website_id']));
            if (in_array($scopeColumn, $linkColumns, true) && count($keys) === 1) {
                $links[] = [$table . $suffix, $keys[0], $keys[0], $scopeColumn];
            }
        }
        $conditions = [];
        foreach ($links as [$link, $key, $id, $scopeColumn]) {
            $ids = array_merge([0], $scopeColumn === 'website_id' ? $this->scope->websiteFilter() : $this->scope->storeFilter());
            $conditions[] = sprintf(
                'EXISTS (SELECT 1 FROM %s AS mcp_scope WHERE mcp_scope.%s = %s AND mcp_scope.%s IN (%s))',
                $connection->quoteIdentifier($link), $connection->quoteIdentifier($key),
                $connection->quoteIdentifier($alias . '.' . $id), $connection->quoteIdentifier($scopeColumn), implode(', ', array_map('intval', $ids))
            );
        }
        return $conditions ? implode(' AND ', $conditions) : null;
    }
}
