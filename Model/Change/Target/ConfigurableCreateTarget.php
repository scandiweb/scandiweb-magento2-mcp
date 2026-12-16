<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductAttributeManagementInterface;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Catalog\ProductIndex;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;

/**
 * Creates a configurable product with its simple variants in one approval: the variants (not visible on their own,
 * one per combination of the given global dropdown attributes) first, then the parent linked to them.
 * The shared fields are validated exactly like catalog_product_create. Revert deletes the parent and every variant
 * while none was changed or ordered.
 */
class ConfigurableCreateTarget implements PreparingTargetInterface, RevertibleActionTargetInterface
{
    public const TYPE = 'product_configurable_create';
    public const MAX_VARIANTS = 100;
    // By name, so stores without Magento_ConfigurableProduct still compile; the tool says it is unavailable there.
    private const OPTIONS_FACTORY = 'Magento\\ConfigurableProduct\\Helper\\Product\\Options\\Factory';
    private const OPTIONS_FACTORY_TYPE = 'configurable';

    public static function available(): bool
    {
        return class_exists(self::OPTIONS_FACTORY);
    }

    public function __construct(
        private readonly ProductCreateTarget $simple,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ProductInterfaceFactory $productFactory,
        private readonly ProductResource $productResource,
        private readonly ProductAttributeManagementInterface $setAttributes,
        private readonly ProductAttributeRepositoryInterface $attributeRepository,
        private readonly ObjectManagerInterface $objectManager,
        private readonly CatalogScope $scope,
        private readonly ProductIndex $productIndex,
        private readonly LoggerInterface $logger
    ) {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return ProductCreateTarget::ACL;
    }

    public function getFields(): array
    {
        return ['action' => 'text', 'params' => 'text', 'what_happens' => 'text', 'undo' => 'text'];
    }

    public function load(string $ref, ?int $storeId): array
    {
        return ['label' => $ref, 'values' => []];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $this->execute($values);
    }

    public function requiredPermissionsFor(array $payload): array
    {
        return [ProductCreateTarget::ACL];
    }

    public function isRevertible(array $payload): bool
    {
        return true;
    }

    public function getRevertAclResourcesFor(array $payload): array
    {
        return [ProductCreateTarget::ACL];
    }

    public function prepare(array $in): array
    {
        if (!self::available()) {
            throw new LocalizedException(__('Configurable products need the Magento_ConfigurableProduct module, which this store does not have.'));
        }
        $base = $this->simple->prepare(['action' => 'create'] + array_intersect_key($in, array_flip(
            ['sku', 'name', 'price', 'attribute_set', 'websites', 'visibility', 'category_ids', 'url_key', 'description', 'short_description', 'enabled']
        )) + ['weight' => 0.0]);
        $p = $base['payload']['params'];
        $attributes = $this->attributes((array)($in['attributes'] ?? []), (int)$p['attribute_set_id']);
        $variants = (array)($in['variants'] ?? []);
        if (!$variants || count($variants) > self::MAX_VARIANTS) {
            throw new LocalizedException(__('Give 1 to %1 variants.', self::MAX_VARIANTS));
        }
        $children = [];
        $seen = [];
        foreach ($variants as $i => $variant) {
            $values = [];
            $labels = [];
            foreach ($attributes as $code => $attribute) {
                $given = $variant['values'][$code] ?? null;
                if ($given === null || $given === '') {
                    throw new LocalizedException(__('Variant %1 has no %2.', $i + 1, $code));
                }
                [$optionId, $label] = $this->option($attribute, (string)$given);
                $values[$code] = $optionId;
                $labels[] = $label;
            }
            $key = implode('|', $values);
            if (isset($seen[$key])) {
                throw new LocalizedException(__('Variants %1 and %2 have the same %3.', $seen[$key], $i + 1, implode('/', array_keys($attributes))));
            }
            $seen[$key] = $i + 1;
            $sku = trim((string)($variant['sku'] ?? '')) ?: $p['sku'] . '-' . self::slug(implode('-', $labels));
            if (isset($children[$sku]) || $sku === $p['sku'] || $this->productResource->getIdBySku($sku)) {
                throw new LocalizedException(__('Variant SKU %1 already exists.', $sku));
            }
            $price = isset($variant['price']) ? (float)$variant['price'] : (float)$p['price'];
            $qty = isset($variant['qty']) ? (float)$variant['qty'] : 0.0;
            if ($price < 0 || $qty < 0) {
                throw new LocalizedException(__('Variant %1: price and qty cannot be negative.', $i + 1));
            }
            $children[$sku] = [
                'sku' => $sku,
                'name' => $p['name'] . ' ' . implode(' ', $labels),
                'price' => $price,
                'qty' => $qty,
                'weight' => isset($variant['weight']) ? (float)$variant['weight'] : (isset($in['weight']) ? (float)$in['weight'] : null),
                'values' => $values,
            ];
        }
        $params = ['parent' => $p, 'attributes' => array_map(fn($a) => (int)$a->getAttributeId(), $attributes), 'children' => array_values($children)];
        $warnings = array_values(array_filter($base['warnings'], fn($w) => !str_starts_with($w, 'No weight')));
        if (array_filter($children, fn($c) => $c['weight'] === null)) {
            $warnings[] = 'Some variants have no weight: they are treated as virtual at checkout (no shipping). Give weight for all or per variant.';
        }
        $lines = [
            sprintf('Creates configurable product SKU %s "%s" with %d variants by %s.', $p['sku'], $p['name'], count($children), implode(', ', array_keys($attributes))),
            sprintf('%s; visibility: %s; websites: %s. Variants are not visible on their own.', $p['enabled'] ? 'Enabled' : 'Disabled (switch it on after checking it)', $p['visibility'], implode(',', $p['website_ids'])),
        ];
        foreach (array_slice($children, 0, 10) as $c) {
            $lines[] = sprintf('Variant %s: price %s, qty %s.', $c['sku'], $c['price'], $c['qty']);
        }
        if (count($children) > 10) {
            $lines[] = sprintf('… and %d more variants.', count($children) - 10);
        }
        $lines[] = 'Revert deletes the product and its variants again while none was changed or ordered.';
        return [
            'ref' => $p['sku'],
            'label' => sprintf('Create configurable product SKU %s', $p['sku']),
            'payload' => [
                'action' => 'create',
                'params' => $params,
                'what_happens' => $lines,
                'warnings' => $warnings,
                'undo' => 'deletes the product and its variants again if none was changed or ordered',
            ],
            'warnings' => $warnings,
        ];
    }

    public function execute(array $payload): mixed
    {
        $params = (array)$payload['params'];
        $p = (array)$params['parent'];
        $created = [];
        try {
            foreach ((array)$params['children'] as $c) {
                if ($this->productResource->getIdBySku((string)$c['sku'])) {
                    throw new LocalizedException(__('SKU %1 exists now', $c['sku']));
                }
                $created[$c['sku']] = $this->scope->run(fn() => $this->saveChild($p, (array)$c));
            }
            if ($this->productResource->getIdBySku((string)$p['sku'])) {
                throw new LocalizedException(__('SKU %1 exists now', $p['sku']));
            }
            $parentId = $this->scope->run(fn() => $this->saveParent($p, (array)$params['attributes'], (array)$params['children'], array_values($created)));
            $created = [$p['sku'] => $parentId] + $created;
        } catch (\Throwable $e) {
            $reason = $e instanceof LocalizedException ? rtrim((string)$e->getMessage(), '.') : 'Internal error';
            if (!$e instanceof LocalizedException) {
                $this->logger->error('MCP configurable create failed: ' . $e, ['exception' => $e]);
            }
            $left = $this->discard(array_reverse($created, true));
            throw new LocalizedException(__('%1. %2', $reason, $left ? 'These were saved and could not be deleted again; check them in the admin: ' . implode(', ', $left) . '.' : 'Nothing was created.'), $e);
        }
        $this->productIndex->refresh(array_values($created));
        $snapshots = [];
        foreach ($created as $sku => $id) {
            $snapshots[$sku] = ['id' => $id, 'snapshot' => $this->simple->snapshot($id)];
        }
        return ['product_id' => $created[$p['sku']], 'sku' => $p['sku'], 'variants' => array_keys(array_slice($created, 1, null, true)), 'products' => $snapshots];
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        $products = (array)($result['products'] ?? []);
        if (!$products) {
            throw new LocalizedException(__('The created products are not recorded; delete them in admin if needed.'));
        }
        $gone = [];
        foreach ($products as $sku => $info) {
            try {
                $now = $this->simple->snapshot((int)$info['id']);
            } catch (LocalizedException) {
                $gone[] = $sku;
                continue;
            }
            $changed = array_keys(array_diff_assoc((array)$info['snapshot'], $now) + array_diff_assoc($now, (array)$info['snapshot']));
            if ($changed) {
                throw new LocalizedException(__('SKU %1 was changed after it was created (%2). Nothing is deleted; delete them in admin if needed.', $sku, implode(', ', $changed)));
            }
            if (($ordered = $this->simple->orderedCount((int)$info['id'])) > 0) {
                throw new LocalizedException(__('SKU %1 is on %2 order lines. Nothing is deleted, so the order history stays intact; disable it instead.', $sku, $ordered));
            }
        }
        $deleted = [];
        foreach (array_keys($products) as $sku) {
            if (!in_array($sku, $gone, true)) {
                $this->scope->run(fn() => $this->productRepository->deleteById((string)$sku));
                $deleted[] = $sku;
            }
        }
        return ['note' => sprintf('Deleted %s.', implode(', ', $deleted)) . ($gone ? ' Already gone: ' . implode(', ', $gone) . '.' : '')];
    }

    private function saveChild(array $p, array $c): int
    {
        /** @var Product $product */
        $product = $this->productFactory->create();
        $product->setSku($c['sku'])->setName($c['name'])->setTypeId('simple')->setAttributeSetId((int)$p['attribute_set_id'])
            ->setPrice((float)$c['price'])->setStatus($p['enabled'] ? Status::STATUS_ENABLED : Status::STATUS_DISABLED)
            ->setVisibility(ProductCreateTarget::VISIBILITY['not_visible'])->setWebsiteIds(array_map('intval', $p['website_ids']))
            ->setUrlKey(self::slug($c['sku']))
            ->setStockData(['qty' => (float)$c['qty'], 'is_in_stock' => (int)((float)$c['qty'] > 0), 'use_config_manage_stock' => 1]);
        if ($c['weight'] !== null) {
            $product->setWeight((float)$c['weight']);
        }
        foreach ((array)$c['values'] as $code => $optionId) {
            $product->setData($code, (int)$optionId);
        }
        return (int)$this->productRepository->save($product)->getId();
    }

    private function saveParent(array $p, array $attributeIds, array $children, array $childIds): int
    {
        /** @var Product $product */
        $product = $this->productFactory->create();
        $product->setSku($p['sku'])->setName($p['name'])->setTypeId(self::OPTIONS_FACTORY_TYPE)->setAttributeSetId((int)$p['attribute_set_id'])
            ->setPrice((float)$p['price'])->setStatus($p['enabled'] ? Status::STATUS_ENABLED : Status::STATUS_DISABLED)
            ->setVisibility(ProductCreateTarget::VISIBILITY[$p['visibility']])->setWebsiteIds(array_map('intval', $p['website_ids']))
            ->setStockData(['is_in_stock' => 1, 'use_config_manage_stock' => 1]);
        foreach (['url_key', 'description', 'short_description'] as $field) {
            if ($p[$field] !== null) {
                $product->setData($field, $p[$field]);
            }
        }
        if ($p['category_ids']) {
            $product->setCategoryIds(array_map('intval', $p['category_ids']));
        }
        $data = [];
        foreach (array_values($attributeIds) as $position => $attributeId) {
            $attribute = $this->productResource->getAttribute((int)$attributeId);
            $used = array_map('intval', array_column(array_column($children, 'values'), $attribute->getAttributeCode()));
            $values = [];
            foreach ($attribute->getOptions() as $option) {
                if ((string)$option->getValue() !== '' && in_array((int)$option->getValue(), $used, true)) {
                    $values[] = ['label' => (string)$option->getLabel(), 'attribute_id' => (int)$attributeId, 'value_index' => (int)$option->getValue()];
                }
            }
            $data[] = ['attribute_id' => (int)$attributeId, 'code' => $attribute->getAttributeCode(), 'label' => $attribute->getStoreLabel() ?: $attribute->getFrontendLabel(),
                'position' => $position, 'values' => $values];
        }
        $extension = $product->getExtensionAttributes();
        $extension->setConfigurableProductOptions($this->objectManager->get(self::OPTIONS_FACTORY)->create($data));
        $extension->setConfigurableProductLinks(array_map('intval', $childIds));
        $product->setExtensionAttributes($extension);
        return (int)$this->productRepository->save($product)->getId();
    }

    /** @return string[] SKUs that could not be deleted */
    private function discard(array $created): array
    {
        $left = [];
        foreach ($created as $sku => $id) {
            try {
                if ((int)$this->productResource->getIdBySku((string)$sku) === (int)$id) {
                    $this->scope->run(fn() => $this->productRepository->deleteById((string)$sku));
                }
            } catch (\Throwable $e) {
                $this->logger->error('MCP could not delete ' . $sku . ' after a failed configurable create: ' . $e, ['exception' => $e]);
                $left[] = (string)$sku;
            }
        }
        return $left;
    }

    /**
     * @return array<string, \Magento\Catalog\Api\Data\ProductAttributeInterface> code => attribute
     */
    private function attributes(array $codes, int $setId): array
    {
        $codes = array_values(array_unique(array_map('strval', $codes)));
        if (!$codes || count($codes) > 3) {
            throw new LocalizedException(__('Give 1 to 3 attributes the variants differ by (e.g. ["color", "size"]).'));
        }
        $inSet = [];
        foreach ($this->setAttributes->getAttributes((string)$setId) as $attribute) {
            $inSet[(string)$attribute->getAttributeCode()] = $attribute;
        }
        $found = [];
        foreach ($codes as $code) {
            if (!isset($inSet[$code])) {
                throw new LocalizedException(__('Attribute "%1" is not in the attribute set of this product.', $code));
            }
            // The set API returns plain EAV attributes without the catalog scope; the repository has it.
            $attribute = $this->attributeRepository->get($code);
            if ($attribute->getFrontendInput() !== 'select' || !$attribute->getIsGlobal() || (int)$attribute->getIsGlobal() !== 1 || !$attribute->getIsUserDefined()) {
                throw new LocalizedException(__('Attribute "%1" cannot make variants: it must be a dropdown created for the store with scope Global.', $code));
            }
            $found[$code] = $attribute;
        }
        return $found;
    }

    /** @return array{0: int, 1: string} option id, label */
    private function option($attribute, string $given): array
    {
        $byLower = [];
        foreach ($attribute->getOptions() as $option) {
            $value = (string)$option->getValue();
            if ($value === '') {
                continue;
            }
            if ($value === $given) {
                return [(int)$value, (string)$option->getLabel()];
            }
            $byLower[mb_strtolower((string)$option->getLabel())] = [(int)$value, (string)$option->getLabel()];
        }
        return $byLower[mb_strtolower(trim($given))] ?? throw new LocalizedException(__(
            '"%1" is not an option of %2. Add the option in the admin first (Stores > Attributes > Product).', $given, $attribute->getAttributeCode()
        ));
    }

    public static function slug(string $text): string
    {
        return trim((string)preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($text)), '-') ?: 'variant';
    }
}
