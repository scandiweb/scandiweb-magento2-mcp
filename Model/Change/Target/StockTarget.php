<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Change\CheckingTargetInterface;
use Scandiweb\Mcp\Model\Change\ScopedAclTargetInterface;
use Scandiweb\Mcp\Model\Change\ValidatingTargetInterface;
use Scandiweb\Mcp\Model\Inventory\Msi;

/**
 * Stock of one product. qty / is_in_stock / manage_stock are the classic stock item (= the default source with MSI;
 * Magento keeps the two in sync). "<source_code>:qty" and "<source_code>:in_stock" are MSI source items, only for
 * sources already assigned to the product (assigning a new source is left to the admin product page).
 */
class StockTarget implements ValidatingTargetInterface, CheckingTargetInterface, ScopedAclTargetInterface
{
    public const TYPE = 'stock';
    public const MSI_ACL = 'Magento_InventoryApi::stock_source_item_assign';
    private const MANAGE = ['yes', 'no', 'config'];

    private ?array $fields = null;

    public function __construct(
        private readonly StockRegistryInterface $stockRegistry,
        private readonly StockConfigurationInterface $stockConfiguration,
        private readonly ProductResource $productResource,
        private readonly Msi $msi
    ) {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return 'Magento_Catalog::products';
    }

    /**
     * With MSI every quantity is a source item, so also Magento's own "Source Item Assigning" (the REST source-items write ACL).
     */
    public function requiredPermissionsForRef(string $ref): array
    {
        return $this->msi->isEnabled() ? [$this->requiredPermission(), self::MSI_ACL] : [$this->requiredPermission()];
    }

    public function getFields(): array
    {
        if ($this->fields === null) {
            $this->fields = ['qty' => 'number', 'is_in_stock' => 'bool', 'manage_stock' => 'option'];
            $default = $this->msi->defaultSourceCode();
            foreach (array_keys($this->msi->sources()) as $code) {
                if ($code !== $default) {
                    $this->fields[$code . ':qty'] = 'number';
                    $this->fields[$code . ':in_stock'] = 'bool';
                }
            }
        }
        return $this->fields;
    }

    public function validateValue(string $field, mixed $value): mixed
    {
        if ($field !== 'manage_stock') {
            return $value;
        }
        $value = match (true) {
            $value === null, $value === 'use_config' => 'config',
            $value === true, $value === 1, $value === '1' => 'yes',
            $value === false, $value === 0, $value === '0' => 'no',
            default => is_string($value) ? strtolower($value) : $value,
        };
        if (!in_array($value, self::MANAGE, true)) {
            throw new LocalizedException(__('manage_stock must be true, false or "config" (use the store setting).'));
        }
        return $value;
    }

    public function check(array $resulting, array $changed): array
    {
        $warnings = [];
        $managed = $this->effectiveManage($resulting['manage_stock'] ?? 'config');
        $qtyChanged = (bool)array_filter(array_keys($changed), fn($f) => $f === 'qty' || str_ends_with($f, ':qty'));
        if ($qtyChanged && !$managed) {
            $warnings[] = 'Manage Stock is off for this product, so the quantity is recorded but does not limit what customers can buy.';
        }
        foreach ($resulting as $field => $value) {
            if ($field === 'qty' || str_ends_with($field, ':qty')) {
                $flag = $field === 'qty' ? 'is_in_stock' : substr($field, 0, -4) . ':in_stock';
                $where = $field === 'qty' ? 'the default source' : 'source ' . substr($field, 0, -4);
                if ($value !== null && $value > 0 && ($resulting[$flag] ?? null) === false && (isset($changed[$field]) || isset($changed[$flag]))) {
                    $warnings[] = sprintf('%s: quantity %s but marked out of stock, so it will not sell from there.', $where, $value);
                }
                if ($value !== null && $value < 0 && isset($changed[$field])) {
                    $warnings[] = sprintf('%s: negative quantity %s (only meaningful with backorders).', $where, $value);
                }
            }
        }
        return $warnings;
    }

    public function load(string $ref, ?int $storeId): array
    {
        $product = $this->product($ref);
        $item = $this->stockRegistry->getStockItem($product['entity_id']);
        $values = [
            'qty' => $item->getQty() !== null ? (float)$item->getQty() : null,
            'is_in_stock' => (bool)$item->getIsInStock(),
            'manage_stock' => $item->getUseConfigManageStock() ? 'config' : ((int)$item->getData('manage_stock') ? 'yes' : 'no'),
        ];
        $sourceItems = $this->msi->sourceItems($product['sku']);
        foreach ($this->getFields() as $field => $kind) {
            if (str_contains($field, ':')) {
                [$code, $what] = explode(':', $field, 2);
                $item = $sourceItems[$code] ?? null;
                $values[$field] = $item === null ? null
                    : ($what === 'qty' ? (float)$item->getQuantity() : (int)$item->getStatus() === 1);
            }
        }
        $name = (string)$this->productResource->getAttributeRawValue($product['entity_id'], 'name', 0);
        return ['label' => sprintf('Stock of %s (SKU %s)', $name, $product['sku']), 'values' => $values];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $product = $this->product($ref);
        $legacy = array_intersect_key($values, ['qty' => 1, 'is_in_stock' => 1, 'manage_stock' => 1]);
        if ($legacy) {
            $item = $this->stockRegistry->getStockItem($product['entity_id']);
            if (array_key_exists('qty', $legacy)) {
                $item->setQty($legacy['qty']);
            }
            if (array_key_exists('is_in_stock', $legacy)) {
                $item->setIsInStock((bool)$legacy['is_in_stock']);
            }
            if (array_key_exists('manage_stock', $legacy)) {
                $item->setUseConfigManageStock($legacy['manage_stock'] === 'config');
                // Like the admin form, "use config" also stores the config value in the item's own column.
                $item->setManageStock($legacy['manage_stock'] === 'config'
                    ? (bool)$this->stockConfiguration->getManageStock()
                    : $legacy['manage_stock'] === 'yes');
            }
            $this->stockRegistry->updateStockItemBySku($product['sku'], $item);
        }
        $sourceItems = $this->msi->sourceItems($product['sku']);
        $save = [];
        foreach (array_diff_key($values, $legacy) as $field => $value) {
            [$code, $what] = explode(':', $field, 2) + [1 => ''];
            $item = $sourceItems[$code] ?? throw new LocalizedException(__('Source "%1" is not assigned to SKU %2.', $code, $product['sku']));
            $what === 'qty' ? $item->setQuantity((float)$value) : $item->setStatus($value ? 1 : 0);
            $save[$code] = $item;
        }
        $this->msi->saveSourceItems($save);
    }

    /**
     * Turns the tool input (qty, is_in_stock, manage_stock, sources[]) into field changes, refusing what cannot apply
     * to this product: quantities on types without quantity, unknown or unassigned sources.
     */
    public function changesFromInput(string $sku, array $input): array
    {
        $product = $this->product($sku);
        $changes = array_intersect_key($input, ['qty' => 1, 'is_in_stock' => 1, 'manage_stock' => 1]);
        $default = $this->msi->defaultSourceCode();
        $sources = (array)($input['sources'] ?? []);
        if ($sources && !$this->msi->isEnabled()) {
            throw new LocalizedException(__('This store has no Multi-Source Inventory; use qty and is_in_stock.'));
        }
        $assigned = $this->msi->sourceItems($product['sku']);
        foreach ($sources as $source) {
            $code = (string)$source['source_code'];
            if ($code === $default) {
                foreach (['qty' => 'qty', 'in_stock' => 'is_in_stock'] as $from => $to) {
                    if (array_key_exists($from, $source)) {
                        if (array_key_exists($to, $changes)) {
                            throw new LocalizedException(__('%1 is given twice (top level and source "%2").', $to, $code));
                        }
                        $changes[$to] = $source[$from];
                    }
                }
                continue;
            }
            if (!isset($this->msi->sources()[$code])) {
                throw new LocalizedException(__('Unknown source "%1". Sources: %2', $code, implode(', ', array_keys($this->msi->sources()))));
            }
            if (!isset($assigned[$code])) {
                throw new LocalizedException(__('Source "%1" is not assigned to SKU %2; assign it on the admin product page first.', $code, $product['sku']));
            }
            foreach (['qty', 'in_stock'] as $what) {
                if (array_key_exists($what, $source)) {
                    if (array_key_exists($code . ':' . $what, $changes)) {
                        throw new LocalizedException(__('Source "%1" is listed twice.', $code));
                    }
                    $changes[$code . ':' . $what] = $source[$what];
                }
            }
        }
        $hasQty = (bool)array_filter(array_keys($changes), fn($f) => $f === 'qty' || str_ends_with($f, ':qty'));
        if ($hasQty && !$this->stockConfiguration->isQty($product['type_id'])) {
            throw new LocalizedException(__('%1 is a %2 product: it has no quantity of its own (its child products do). Only is_in_stock can be set.', $product['sku'], $product['type_id']));
        }
        if ($this->msi->isEnabled() && (isset($changes['qty']) || isset($changes['is_in_stock'])) && !isset($assigned[$default])
            && $this->stockConfiguration->isQty($product['type_id'])) {
            throw new LocalizedException(__('SKU %1 is not assigned to the default source; set the quantity of its own sources instead.', $product['sku']));
        }
        if (!$changes) {
            throw new LocalizedException(__('No stock change given for SKU %1.', $product['sku']));
        }
        return $changes;
    }

    private function effectiveManage(?string $manage): bool
    {
        return $manage === 'yes' || ($manage !== 'no' && (bool)$this->stockConfiguration->getManageStock());
    }

    /**
     * @return array{entity_id: int, sku: string, type_id: string}
     */
    private function product(string $sku): array
    {
        if ($this->msi->isPartial()) {
            throw new LocalizedException(__($this->msi->partialReason()));
        }
        $connection = $this->productResource->getConnection();
        $row = $connection->fetchRow($connection->select()
            ->from($this->productResource->getEntityTable(), ['entity_id', 'sku', 'type_id'])
            ->where('sku = ?', $sku));
        if (!$row) {
            throw new LocalizedException(__('No product with SKU "%1".', $sku));
        }
        return ['entity_id' => (int)$row['entity_id'], 'sku' => (string)$row['sku'], 'type_id' => (string)$row['type_id']];
    }
}
