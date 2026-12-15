<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Action as ProductAction;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Scandiweb\Mcp\Model\Change\CheckingTargetInterface;
use Scandiweb\Mcp\Model\Change\MultiApplyTargetInterface;
use Scandiweb\Mcp\Model\Change\ValidatingTargetInterface;
use Scandiweb\Mcp\Model\Config;

/**
 * Applies through Product\Action::updateAttributes (the admin "Update attributes" path): only the listed
 * attributes are written, in the given store scope, and indexers/caches are notified. A full repository save
 * in store scope would copy every attribute into that store.
 */
class ProductTarget implements ValidatingTargetInterface, CheckingTargetInterface, MultiApplyTargetInterface
{
    private const FIELDS = [
        'name' => 'string',
        'price' => 'price',
        'special_price' => 'price',
        'special_from_date' => 'date',
        'special_to_date' => 'date',
        'enabled' => 'bool',
        'description' => 'html',
        'short_description' => 'html',
        'meta_title' => 'text',
        'meta_description' => 'text',
        'meta_keyword' => 'text',
    ];

    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ProductAction $productAction,
        private readonly ProductAttributeRules $attributeRules,
        private readonly Config $config,
        private readonly ProductResource $productResource
    ) {
    }

    public function getType(): string
    {
        return 'product';
    }

    public function requiredPermission(): string
    {
        return 'Magento_Catalog::products';
    }

    /**
     * Built-in fields plus the store-configured extra attributes that pass ProductAttributeRules.
     */
    public function getFields(): array
    {
        $fields = self::FIELDS;
        foreach ($this->config->getExtraProductAttributes() as $code) {
            $rule = $this->attributeRules->resolve($code);
            if (is_array($rule) && !isset($fields[$code]) && $code !== 'status') {
                $fields[$code] = $rule['kind'];
            }
        }
        return $fields;
    }

    public function validateValue(string $field, mixed $value): mixed
    {
        $rule = isset(self::FIELDS[$field]) ? null : $this->attributeRules->resolve($field);
        if (!is_array($rule) || $rule['kind'] !== 'option' || $value === null || $value === '') {
            return $value;
        }
        $value = (string)$value;
        if (isset($rule['options'][$value])) {
            return $value;
        }
        $id = array_search(mb_strtolower($value), array_map('mb_strtolower', $rule['options']), true);
        if ($id === false) {
            throw new LocalizedException(__('"%1" is not a valid option for %2. Options: %3', $value, $field, implode(', ', array_slice($rule['options'], 0, 30))));
        }
        return (string)$id;
    }

    public function check(array $resulting, array $changed): array
    {
        $from = $resulting['special_from_date'] ?? null;
        $to = $resulting['special_to_date'] ?? null;
        if ($from !== null && $to !== null && $to < $from && (isset($changed['special_from_date']) || isset($changed['special_to_date']))) {
            throw new LocalizedException(__('special_to_date (%1) is before special_from_date (%2).', $to, $from));
        }
        $warnings = [];
        $price = $resulting['price'] ?? null;
        $special = $resulting['special_price'] ?? null;
        if ($special !== null && $price !== null && $special >= $price
            && (array_key_exists('special_price', $changed) || array_key_exists('price', $changed))) {
            $warnings[] = sprintf('Special price %s is not lower than the price %s, so customers will not see it.', $special, $price);
        }
        if (array_key_exists('price', $changed) && $changed['price'] !== null && (float)$changed['price'] === 0.0) {
            $warnings[] = 'The new price is 0: the product would be free.';
        }
        if ($to !== null && isset($changed['special_to_date']) && $to < date('Y-m-d')) {
            $warnings[] = sprintf('special_to_date %s is in the past, so the special price will not apply.', $to);
        }
        return $warnings;
    }

    public function load(string $ref, ?int $storeId): array
    {
        try {
            $product = $this->productRepository->get($ref, false, $storeId ?? 0, true);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No product with SKU "%1".', $ref));
        }
        $values = [];
        foreach ($this->getFields() as $field => $kind) {
            $value = $field === 'enabled' ? (int)$product->getStatus() === Status::STATUS_ENABLED : $product->getData($field);
            $values[$field] = $kind === 'option' && $value !== null ? (string)$value : $value;
        }
        return ['label' => sprintf('%s (SKU %s)', $product->getName(), $product->getSku()), 'values' => $values];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $product = $this->productRepository->get($ref, false, $storeId ?? 0, true);
        $data = $this->attributeData($values);
        $this->productAction->updateAttributes([(int)$product->getId()], $data, $storeId ?? 0);
        if ($storeId) {
            $this->dropEmptyStoreValues($product, array_keys(array_filter($data, fn($v) => $v === null)), $storeId);
        }
    }

    /**
     * Products that get exactly the same values are written in one updateAttributes call (one reindex, one cache clean).
     */
    public function applyMany(array $valuesByRef, ?int $storeId): void
    {
        $ids = $this->productResource->getProductsIdsBySkus(array_map('strval', array_keys($valuesByRef)));
        $groups = [];
        foreach ($valuesByRef as $ref => $values) {
            $ref = (string)$ref;
            $data = $this->attributeData($values);
            if (!isset($ids[$ref]) || ($storeId && in_array(null, $data, true))) {
                $this->apply($ref, $storeId, $values);
                continue;
            }
            $key = (string)json_encode($data);
            $groups[$key]['data'] = $data;
            $groups[$key]['ids'][] = (int)$ids[$ref];
        }
        foreach ($groups as $group) {
            $this->productAction->updateAttributes($group['ids'], $group['data'], $storeId ?? 0);
        }
    }

    private function attributeData(array $values): array
    {
        $data = [];
        foreach ($values as $field => $value) {
            if ($field === 'enabled') {
                $data['status'] = $value ? Status::STATUS_ENABLED : Status::STATUS_DISABLED;
            } elseif (is_bool($value)) {
                $data[$field] = (int)$value;
            } else {
                $data[$field] = $value;
            }
        }
        return $data;
    }

    /**
     * Empty at store-view level means "use the default value" (what the admin checkbox does). Magento reads
     * a NULL store row the same way, but raw readers (getAttributeRawValue, some extensions) see 0.
     */
    private function dropEmptyStoreValues(\Magento\Catalog\Api\Data\ProductInterface $product, array $codes, int $storeId): void
    {
        $linkField = $this->productResource->getLinkField();
        $connection = $this->productResource->getConnection();
        foreach ($codes as $code) {
            $attribute = $this->productResource->getAttribute($code);
            if (!$attribute || $attribute->isStatic()) {
                continue;
            }
            $connection->delete($attribute->getBackendTable(), [
                'attribute_id = ?' => (int)$attribute->getId(),
                'store_id = ?' => $storeId,
                $linkField . ' = ?' => (int)$product->getData($linkField),
                'value IS NULL',
            ]);
        }
    }
}
