<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Catalog\Model\Product\Link;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\ResourceModel\Product\Link as LinkResource;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Catalog\ProductPageCache;
use Scandiweb\Mcp\Model\Change\CheckingTargetInterface;

/**
 * Related, up-sell and cross-sell products of one SKU. Each field is the whole ordered list, one SKU per line, so
 * Revert puts back the same products in the same order. Links are the same in every store view.
 */
class ProductLinksTarget implements CheckingTargetInterface
{
    public const TYPE = 'product_links';
    public const ACL = 'Magento_Catalog::products';
    public const KINDS = ['related' => Link::LINK_TYPE_RELATED, 'up_sell' => Link::LINK_TYPE_UPSELL, 'cross_sell' => Link::LINK_TYPE_CROSSSELL];

    private string $loadedSku = '';

    public function __construct(
        private readonly ProductResource $productResource,
        private readonly LinkResource $linkResource,
        private readonly ProductPageCache $pageCache
    ) {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return self::ACL;
    }

    public function getFields(): array
    {
        return array_fill_keys(array_keys(self::KINDS), 'text');
    }

    public function load(string $ref, ?int $storeId): array
    {
        $parent = $this->parent($ref);
        $this->loadedSku = $ref;
        $db = $this->productResource->getConnection();
        $values = [];
        foreach (self::KINDS as $kind => $typeId) {
            $values[$kind] = self::join($db->fetchCol($db->select()
                ->from(['l' => $this->linkResource->getMainTable()], [])
                ->join(['e' => $this->productResource->getEntityTable()], 'e.entity_id = l.linked_product_id', ['sku'])
                ->join(['a' => $this->productResource->getTable('catalog_product_link_attribute')],
                    "a.link_type_id = l.link_type_id AND a.product_link_attribute_code = 'position'", [])
                ->joinLeft(['p' => $this->productResource->getTable('catalog_product_link_attribute_int')],
                    'p.link_id = l.link_id AND p.product_link_attribute_id = a.product_link_attribute_id', [])
                ->where('l.product_id = ?', $parent['link_id'])->where('l.link_type_id = ?', $typeId)
                ->group(['l.link_id', 'e.sku', 'p.value'])->order(['p.value', 'l.link_id'])));
        }
        return ['label' => 'Product links of SKU ' . $ref, 'values' => $values];
    }

    public function check(array $resulting, array $changed): array
    {
        foreach ($changed as $kind => $list) {
            $skus = self::split($list);
            if (count($skus) > 100) {
                throw new LocalizedException(__('At most 100 %1 products.', $kind));
            }
            if (in_array(mb_strtolower($this->loadedSku), array_map('mb_strtolower', $skus), true)) {
                throw new LocalizedException(__('A product cannot be linked to itself.'));
            }
            $this->ids($skus);
        }
        return [];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $parent = $this->parent($ref);
        foreach ($values as $kind => $list) {
            $data = [];
            foreach (array_values($this->ids(self::split($list))) as $position => $id) {
                $data[$id] = ['position' => $position + 1];
            }
            // saveProductLinks only adds and updates.
            $db = $this->linkResource->getConnection();
            $now = $db->fetchPairs($db->select()->from($this->linkResource->getMainTable(), ['link_id', 'linked_product_id'])
                ->where('product_id = ?', $parent['link_id'])->where('link_type_id = ?', self::KINDS[$kind]));
            foreach (array_keys(array_filter($now, static fn($id) => !isset($data[(int)$id]))) as $linkId) {
                $this->linkResource->deleteProductLink($linkId);
            }
            $this->linkResource->saveProductLinks($parent['link_id'], $data, self::KINDS[$kind]);
        }
        $this->pageCache->clean([$parent['entity_id']]);
    }

    public static function join(array $skus): string
    {
        return implode("\n", array_values(array_unique(array_filter(array_map('trim', array_map('strval', $skus)), 'strlen'))));
    }

    /** @return string[] */
    public static function split(?string $list): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", (string)$list)), 'strlen'));
    }

    /** @return array<string, int> sku => id, in the given order */
    private function ids(array $skus): array
    {
        $found = $skus ? array_change_key_case(array_map('intval', $this->productResource->getProductsIdsBySkus($skus))) : [];
        $ids = [];
        foreach ($skus as $sku) {
            $ids[$sku] = $found[strtolower($sku)] ?? throw new LocalizedException(__('No product with SKU "%1".', $sku));
        }
        return $ids;
    }

    /** @return array{entity_id: int, link_id: int} link_id is row_id on Adobe Commerce with staging */
    private function parent(string $sku): array
    {
        $db = $this->productResource->getConnection();
        $row = $db->fetchRow($db->select()->from($this->productResource->getEntityTable(), ['entity_id', 'link_id' => $this->productResource->getLinkField()])->where('sku = ?', $sku));
        if (!$row) {
            throw new LocalizedException(__('No product with SKU "%1".', $sku));
        }
        return ['entity_id' => (int)$row['entity_id'], 'link_id' => (int)$row['link_id']];
    }
}
