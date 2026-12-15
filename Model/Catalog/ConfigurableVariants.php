<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Catalog;

use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;

/**
 * The options of a configurable product and its child products (variants), read in the store view the product was
 * loaded in, so labels, status and prices match the rest of catalog_product_get.
 */
class ConfigurableVariants
{
    public const MAX_VARIANTS = 100;

    /**
     * @return array{configurable_options: array, variants: array, variants_total: int, variants_truncated: bool}|null
     *   null when the product is not configurable
     */
    public function describe(Product $product, int $storeId): ?array
    {
        $type = $product->getTypeInstance();
        if (!$type instanceof Configurable) {
            return null;
        }
        $options = [];
        $labels = [];
        foreach ($type->getConfigurableAttributes($product) as $attribute) {
            $eav = $attribute->getProductAttribute();
            if (!$eav) {
                continue;
            }
            $code = (string)$eav->getAttributeCode();
            $values = [];
            foreach ((array)$attribute->getOptions() as $option) {
                $values[] = ['value_index' => (int)$option['value_index'], 'label' => (string)($option['label'] ?? '')];
                $labels[$code][(int)$option['value_index']] = (string)($option['label'] ?? '');
            }
            $options[] = [
                'attribute_id' => (int)$eav->getId(),
                'attribute_code' => $code,
                'label' => (string)$attribute->getLabel(),
                'position' => (int)$attribute->getPosition(),
                'values' => $values,
            ];
        }
        $collection = $type->getUsedProductCollection($product);
        $collection->setStoreId($storeId)
            ->addAttributeToSelect(array_merge(['status', 'price'], array_keys($labels)))
            ->setOrder('entity_id', 'ASC')
            ->setPageSize(self::MAX_VARIANTS)
            ->setCurPage(1);
        $total = (int)$collection->getSize();
        $variants = [];
        foreach ($collection as $child) {
            $values = [];
            foreach ($labels as $code => $map) {
                $value = $child->getData($code);
                $values[$code] = $value === null || $value === '' ? null : ($map[(int)$value] ?? (string)$value);
            }
            $variants[] = [
                'id' => (int)$child->getId(),
                'sku' => (string)$child->getSku(),
                'options' => $values,
                'status' => (int)$child->getData('status') === 1 ? 'enabled' : 'disabled',
                'price' => $child->getData('price') !== null ? (float)$child->getData('price') : null,
            ];
        }
        return [
            'configurable_options' => $options,
            'variants' => $variants,
            'variants_total' => $total,
            'variants_truncated' => $total > count($variants),
        ];
    }
}
