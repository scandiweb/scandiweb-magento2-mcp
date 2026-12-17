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
use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory as AttributeCollectionFactory;
use Magento\Tax\Model\TaxClass\Source\Product as ProductTaxClasses;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Catalog\ProductIndex;
use Scandiweb\Mcp\Model\Catalog\ProductPageCache;
use Scandiweb\Mcp\Model\Change\CheckingTargetInterface;
use Scandiweb\Mcp\Model\Change\MultiApplyTargetInterface;
use Scandiweb\Mcp\Model\Change\ValidatingTargetInterface;
use Scandiweb\Mcp\Model\Config;

/**
 * Applies through Product\Action::updateAttributes (the admin "Update attributes" path): only the listed
 * attributes are written, in the given store scope, and indexers/caches are notified. A full repository save
 * in store scope would copy every attribute into that store. updateAttributes does not rebuild URL rewrites, so
 * url_key (All Store Views only) is saved alone through the product resource in store 0, like the admin product form,
 * with a 301 from the old URL when the store's "Create Permanent Redirect" setting is on.
 */
class ProductTarget implements ValidatingTargetInterface, CheckingTargetInterface, MultiApplyTargetInterface
{
    private const FIELDS = [
        'name' => 'string',
        'url_key' => 'text',
        'price' => 'price',
        'special_price' => 'price',
        'special_from_date' => 'date',
        'special_to_date' => 'date',
        'enabled' => 'bool',
        'visibility' => 'visibility',
        'weight' => 'number',
        'news_from_date' => 'date',
        'news_to_date' => 'date',
        'tax_class_id' => 'option',
        'description' => 'html',
        'short_description' => 'html',
        'meta_title' => 'text',
        'meta_description' => 'text',
        'meta_keyword' => 'text',
    ];

    /** The product of the last load(): check() runs right after it in ChangeService::propose(). */
    private int $loadedId = 0;

    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ProductAction $productAction,
        private readonly ProductAttributeRules $attributeRules,
        private readonly Config $config,
        private readonly ProductResource $productResource,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly CatalogScope $scope,
        private readonly ProductPageCache $pageCache,
        private readonly ProductIndex $productIndex,
        private readonly AttributeCollectionFactory $attributeCollectionFactory,
        private readonly ProductTaxClasses $taxClasses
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
    /** @var array<string, string>|null */
    private ?array $storeAttributes = null;

    /**
     * What the tool schema lists: built-in fields and the configured extras. getFields() also accepts the store's own
     * attributes (when allowed), which would make the schema hundreds of properties long.
     */
    public function schemaFields(): array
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

    /** Why a field cannot be proposed, for the "skipped" list. */
    public function whyNot(string $code): string
    {
        $rule = $this->attributeRules->resolve($code);
        if (is_string($rule)) {
            return $rule;
        }
        return $this->config->isAllProductAttributesAllowed() ? 'not changeable here' : 'not in the store\'s list of attributes the AI may change';
    }

    public function getFields(): array
    {
        $fields = self::FIELDS;
        if ($this->config->isAllProductAttributesAllowed()) {
            $fields += $this->storeAttributes ??= $this->storeAttributes();
        }
        foreach ($this->config->getExtraProductAttributes() as $code) {
            $rule = $this->attributeRules->resolve($code);
            if (is_array($rule) && !isset($fields[$code]) && $code !== 'status') {
                $fields[$code] = $rule['kind'];
            }
        }
        return $fields;
    }

    /** catalog_product_update names => Magento\Catalog\Model\Product\Visibility ids */
    public const VISIBILITY = ['not_visible' => 1, 'catalog' => 2, 'search' => 3, 'catalog_search' => 4];

    /** @return array<string, string> code => kind of the user-defined attributes ProductAttributeRules accepts */
    private function storeAttributes(): array
    {
        $collection = $this->attributeCollectionFactory->create();
        $collection->addFieldToFilter('is_user_defined', 1)->addFieldToFilter('backend_type', ['neq' => 'static']);
        $fields = [];
        foreach ($collection as $attribute) {
            $code = (string)$attribute->getAttributeCode();
            $rule = $this->attributeRules->resolve($code);
            if (is_array($rule) && $code !== 'status') {
                $fields[$code] = $rule['kind'];
            }
        }
        return $fields;
    }

    public function validateValue(string $field, mixed $value): mixed
    {
        if ($field === 'price' && ($value === null || $value === '')) {
            throw new LocalizedException(__('price cannot be removed; set a number.'));
        }
        if ($field === 'tax_class_id') {
            $classes = [];
            foreach ($this->taxClasses->getAllOptions(true) as $option) {
                $classes[(string)$option['value']] = (string)$option['label'];
            }
            $value = (string)$value;
            if (isset($classes[$value])) {
                return $value;
            }
            $id = array_search(mb_strtolower(trim($value)), array_map('mb_strtolower', $classes), true);
            if ($id === false) {
                throw new LocalizedException(__('"%1" is not a product tax class. Classes: %2', $value, implode(', ', array_map(fn($i, $l) => "$l ($i)", array_keys($classes), $classes))));
            }
            return (string)$id;
        }
        if ($field === 'visibility') {
            if (!isset(self::VISIBILITY[$value])) {
                throw new LocalizedException(__('visibility must be one of: %1.', implode(', ', array_keys(self::VISIBILITY))));
            }
            return $value;
        }
        if ($field === 'url_key') {
            $value = strtolower(trim((string)$value));
            if (!preg_match(CategoryTarget::URL_KEY_PATTERN, $value)) {
                throw new LocalizedException(__('url_key may only contain a-z and 0-9, with single "-" between them (e.g. "blue-summer-dress"), and cannot be empty.'));
            }
            return $value;
        }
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
        if (isset($changed['url_key']) && $changed['url_key'] !== '' && $this->urlKeyTaken((string)$changed['url_key'])) {
            throw new LocalizedException(__('Another product or category already uses the URL "%1".', $changed['url_key']));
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
        $this->loadedId = (int)$product->getId();
        $values = [];
        foreach ($this->getFields() as $field => $kind) {
            $value = $field === 'enabled' ? (int)$product->getStatus() === Status::STATUS_ENABLED : $product->getData($field);
            $values[$field] = match (true) {
                $value === null => null,
                $kind === 'option' => (string)$value,
                $kind === 'visibility' => array_search((int)$value, self::VISIBILITY, true) ?: (string)$value,
                default => $value,
            };
        }
        return ['label' => sprintf('%s (SKU %s)', $product->getName(), $product->getSku()), 'values' => $values];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        if ($storeId && array_key_exists('url_key', $values)) {
            throw new LocalizedException(__('URL keys can only be changed for All Store Views (without store_id) here.'));
        }
        $product = $this->productRepository->get($ref, false, $storeId ?? 0, true);
        if (array_key_exists('url_key', $values)) {
            $this->saveUrlKey($ref, $values['url_key']);
            unset($values['url_key']);
        }
        if (!$values) {
            return;
        }
        $data = $this->attributeData($values);
        $this->productAction->updateAttributes([(int)$product->getId()], $data, $storeId ?? 0);
        if ($storeId) {
            $this->dropEmptyStoreValues($product, array_keys(array_filter($data, fn($v) => $v === null)), $storeId);
        }
        $this->productIndex->refresh([(int)$product->getId()]);
        $this->pageCache->clean([(int)$product->getId()]);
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
            if (!isset($ids[$ref]) || array_key_exists('url_key', $values) || ($storeId && in_array(null, $data, true))) {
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
        $written = array_merge([], ...array_column($groups, 'ids'));
        $this->productIndex->refresh($written);
        $this->pageCache->clean($written);
    }

    /**
     * A resource save in store 0 writes only the changed values there and runs the save events (URL rewrites, index,
     * cache), as the admin product form does.
     */
    private function saveUrlKey(string $ref, mixed $urlKey): void
    {
        $this->scope->run(function () use ($ref, $urlKey) {
            /** @var \Magento\Catalog\Model\Product $product */
            $product = $this->productRepository->get($ref, true, 0, true);
            $product->setData('save_rewrites_history', $this->scopeConfig->isSetFlag(CategoryTarget::SAVE_REWRITES_HISTORY));
            $product->setUrlKey($urlKey);
            $this->productResource->save($product);
        });
    }

    /**
     * Magento keeps product URLs unique, not URL keys: a configurable's hidden children often share its key. So the
     * check looks for a live URL of another product or category under this key, with or without the URL suffix.
     */
    private function urlKeyTaken(string $urlKey): bool
    {
        $connection = $this->productResource->getConnection();
        $select = $connection->select()
            ->from($this->productResource->getTable('url_rewrite'), ['url_rewrite_id'])
            ->where($connection->quoteInto('request_path = ?', $urlKey) . ' OR ' . $connection->quoteInto('request_path LIKE ?', $urlKey . '.%'))
            ->where('redirect_type = ?', 0)
            ->limit(1);
        if ($this->loadedId) {
            $select->where("NOT (entity_type = 'product' AND entity_id = ?)", $this->loadedId);
        }
        return (bool)$connection->fetchOne($select);
    }

    private function attributeData(array $values): array
    {
        $data = [];
        foreach ($values as $field => $value) {
            if ($field === 'enabled') {
                $data['status'] = $value ? Status::STATUS_ENABLED : Status::STATUS_DISABLED;
            } elseif ($field === 'visibility') {
                $data['visibility'] = self::VISIBILITY[$value];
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
