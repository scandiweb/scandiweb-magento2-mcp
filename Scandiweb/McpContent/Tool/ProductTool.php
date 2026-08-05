<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_McpContent
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\McpContent\Tool;

use Throwable;
use Magento\Catalog\Api\Data\ProductAttributeMediaGalleryEntryInterfaceFactory;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductAttributeMediaGalleryManagementInterface;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\Api\Data\ImageContentInterfaceFactory;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * MCP tool for catalog products.
 *
 * Wraps the native product service contracts (repository, stock registry, media
 * gallery management) for read and write access. Writes are limited to a
 * whitelist of default Magento product attributes; project-specific attributes
 * are added per project via di.xml (the `additionalAttributes` constructor
 * argument) rather than baked into this module.
 */
class ProductTool extends AbstractContentTool
{
    private const PRODUCT_MEDIA_PATH = 'catalog/product';

    private const ALLOWED_IMAGE_TYPES = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_GIF  => 'gif',
        IMAGETYPE_WEBP => 'webp',
    ];

    private const MAX_IMAGE_BYTES = 12 * 1024 * 1024;

    private const MEDIA_ROLE_TYPES = ['image', 'small_image', 'thumbnail', 'swatch_image'];

    /**
     * Default Magento (CE) product attributes writable through this tool — the
     * set shipped by the core modules (Catalog, Bundle, Downloadable,
     * GiftMessage, Msrp), verified against CategorySetup::getDefaultEntities().
     * Project-specific attributes are NOT listed here on purpose — extend the
     * set via di.xml (`additionalAttributes` argument) per project.
     *
     * Deliberately excluded: sku/type_id/attribute_set_id (identity), media
     * path attributes + gallery (managed via upload_image/remove_image),
     * tier_price (structured; not supported yet), quantity_and_stock_status
     * (use the "stock" parameter), custom_layout_update (raw layout XML,
     * blocked in the admin for security since 2.3.4), and system-managed
     * fields (url_path, minimal_price, has_options, required_options, ...).
     */
    private const EDITABLE_ATTRIBUTES = [
        // main
        'name', 'description', 'short_description', 'status', 'visibility',
        'price', 'special_price', 'special_from_date', 'special_to_date',
        'cost', 'msrp', 'msrp_display_actual_price_type',
        'weight', 'tax_class_id', 'url_key',
        'meta_title', 'meta_keyword', 'meta_description',
        'news_from_date', 'news_to_date', 'country_of_manufacture',
        'gift_message_available', 'options_container',
        // core select attributes (values are option IDs — see attribute_options)
        'color', 'manufacturer',
        // media alt-text labels (the image files themselves go via upload_image)
        'image_label', 'small_image_label', 'thumbnail_label',
        // design tab
        'page_layout', 'custom_design', 'custom_design_from', 'custom_design_to',
        'custom_layout', 'custom_layout_update_file',
        // bundle
        'price_type', 'sku_type', 'weight_type', 'price_view', 'shipment_type',
        // downloadable
        'links_purchased_separately', 'links_title', 'samples_title',
    ];

    /** Structural / identity fields that must never be set from `data`. */
    private const PROTECTED_FIELDS = [
        'entity_id', 'id', 'row_id', 'sku', 'type_id', 'attribute_set_id',
        'has_options', 'required_options', 'created_at', 'updated_at',
        'website_ids', 'category_ids', 'media_gallery', 'quantity_and_stock_status',
    ];

    /** @var string[] */
    private array $editableAttributes;

    /**
     * @param string[] $additionalAttributes Per-project attribute codes merged
     *                                       into the editable whitelist via di.xml.
     */
    public function __construct(
        AclBuilder $aclBuilder,
        Registry $registry,
        ModuleManager $moduleManager,
        ObjectManagerInterface $objectManager,
        private ProductRepositoryInterface $productRepository,
        private ProductInterfaceFactory $productFactory,
        private SearchCriteriaBuilder $searchCriteriaBuilder,
        private SortOrderBuilder $sortOrderBuilder,
        private StockRegistryInterface $stockRegistry,
        private ProductAttributeMediaGalleryManagementInterface $mediaGalleryManagement,
        private ProductAttributeRepositoryInterface $productAttributeRepository,
        private ProductAttributeMediaGalleryEntryInterfaceFactory $mediaGalleryEntryFactory,
        private ImageContentInterfaceFactory $imageContentFactory,
        private StoreManagerInterface $storeManager,
        array $additionalAttributes = []
    ) {
        parent::__construct(
            $aclBuilder,
            $registry,
            $moduleManager,
            $objectManager
        );

        $this->editableAttributes = array_values(array_unique(array_merge(
            self::EDITABLE_ATTRIBUTES,
            array_map('strval', $additionalAttributes)
        )));
    }

    public function getTitle(): string
    {
        return (string)__('Product');
    }

    public function getDescription(): string
    {
        return 'Read and edit catalog products. '
            . 'Actions: list | get | create | update | delete | upload_image | remove_image | attribute_options. '
            . 'Identify a product by "sku" (preferred) or "product_id". '
            . 'list supports filters (sku, name, status, type_id, visibility, category_id) with pagination and sorting. '
            . 'get returns default attributes, stock, websites, categories and the media gallery. '
            . 'Pass editable fields inside "data" — only whitelisted default Magento attributes are applied '
            . '(name, description, short_description, status, visibility, price, special_price/–from/–to, cost, msrp, '
            . 'weight, tax_class_id, url_key, meta_*, news_*, country_of_manufacture, color, manufacturer, '
            . 'image/small_image/thumbnail labels, design fields, bundle/downloadable type fields, ...); '
            . 'unknown/project-specific attributes are reported back as ignored. '
            . 'Select attributes (color, manufacturer, ...) take option value IDs — use attribute_options '
            . '(attribute_code) to list the value/label pairs first. '
            . 'Stock is updated via the "stock" object (qty, is_in_stock). '
            . 'Use "store_id" (single int) to write per-store-view attribute overrides; default 0 = All Store Views. '
            . 'create makes a simple/virtual product (requires sku, data.name, data.price). '
            . 'delete requires confirm=true. '
            . 'upload_image accepts a base64 image and can assign roles (image, small_image, thumbnail).';
    }

    public function getInputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'action' => [
                    'type'        => 'string',
                    'enum'        => ['list', 'get', 'create', 'update', 'delete', 'upload_image', 'remove_image', 'attribute_options'],
                    'description' => 'Operation to perform.',
                    'default'     => 'list',
                ],
                'sku' => [
                    'type'        => 'string',
                    'description' => 'Product SKU. Identifier for get/update/delete/media actions; a LIKE filter for list; '
                        . 'required for create.',
                ],
                'product_id' => [
                    'type'        => 'integer',
                    'description' => 'Product entity ID — alternative identifier for get/update/delete/media actions.',
                ],
                'name' => [
                    'type'        => 'string',
                    'description' => 'For list: filter by name (LIKE match).',
                ],
                'status' => [
                    'type'        => 'integer',
                    'description' => 'For list: filter by status (1 = Enabled, 2 = Disabled).',
                ],
                'type_id' => [
                    'type'        => 'string',
                    'description' => 'For list: filter by product type (simple, configurable, virtual, bundle, grouped, downloadable). '
                        . 'For create: product type to create — "simple" (default) or "virtual".',
                ],
                'visibility' => [
                    'type'        => 'integer',
                    'description' => 'For list: filter by visibility (1 = Not Visible, 2 = Catalog, 3 = Search, 4 = Catalog+Search).',
                ],
                'category_id' => [
                    'type'        => 'integer',
                    'description' => 'For list: only products assigned to this category.',
                ],
                'sort_by' => [
                    'type'        => 'string',
                    'description' => 'For list: sort field (e.g. entity_id, sku, name, price, created_at). Default entity_id.',
                ],
                'sort_direction' => [
                    'type'        => 'string',
                    'enum'        => ['asc', 'desc'],
                    'description' => 'For list: sort direction (default asc).',
                ],
                'page_size' => [
                    'type'        => 'integer',
                    'description' => 'List page size (default 20, max 200).',
                ],
                'current_page' => [
                    'type'        => 'integer',
                    'description' => 'List page number (default 1).',
                ],
                'store_id' => [
                    'type'        => 'integer',
                    'description' => 'Store-view scope for reading/writing EAV attribute values. Default 0 = All Store '
                        . 'Views (global, what the admin edits at the default scope). Pass a store-view id (e.g. 1) to '
                        . 'read or write a per-store-view override for that view only.',
                ],
                'data' => [
                    'type'        => 'object',
                    'description' => 'Attribute map for create/update. Only whitelisted default Magento attributes are '
                        . 'applied: ' . implode(', ', self::EDITABLE_ATTRIBUTES) . '. Anything else is ignored and '
                        . 'reported back in "ignored_attributes". Booleans are accepted for flag attributes; for '
                        . 'status true = Enabled / false = Disabled, for visibility true = Catalog+Search / '
                        . 'false = Not Visible Individually.',
                ],
                'stock' => [
                    'type'        => 'object',
                    'description' => 'For create/update: stock data — {"qty": number, "is_in_stock": boolean, '
                        . '"manage_stock": boolean}. Applied via the stock registry (default source/stock).',
                ],
                'website_ids' => [
                    'type'        => 'array',
                    'items'       => ['type' => 'integer'],
                    'description' => 'For create/update: website IDs the product is assigned to (entity-level, not store-scoped).',
                ],
                'category_ids' => [
                    'type'        => 'array',
                    'items'       => ['type' => 'integer'],
                    'description' => 'For create/update: category IDs the product is assigned to (replaces existing assignment).',
                ],
                'attribute_set_id' => [
                    'type'        => 'integer',
                    'description' => 'For create: attribute set ID (defaults to the default product attribute set).',
                ],
                'image_base64' => [
                    'type'        => 'string',
                    'description' => 'For upload_image: base64-encoded image bytes, optionally as a data: URI '
                        . '(data:image/png;base64,...). JPG/PNG/GIF/WEBP, max 12 MB.',
                ],
                'filename' => [
                    'type'        => 'string',
                    'description' => 'For upload_image: desired file name (optional; sanitized, extension enforced from the image type).',
                ],
                'label' => [
                    'type'        => 'string',
                    'description' => 'For upload_image: image label / alt text (optional).',
                ],
                'types' => [
                    'type'        => 'array',
                    'items'       => ['type' => 'string'],
                    'description' => 'For upload_image: image roles to assign — any of image, small_image, thumbnail, '
                        . 'swatch_image. Pass ["image","small_image","thumbnail"] for a main product image.',
                ],
                'position' => [
                    'type'        => 'integer',
                    'description' => 'For upload_image: gallery sort position (optional).',
                ],
                'entry_id' => [
                    'type'        => 'integer',
                    'description' => 'For remove_image: media gallery entry ID (see the "media_gallery" of get).',
                ],
                'attribute_code' => [
                    'type'        => 'string',
                    'description' => 'For attribute_options: the attribute to describe (e.g. color, manufacturer, '
                        . 'tax_class_id). Returns its input type and the value/label option list — select/multiselect '
                        . 'attributes are written with option value IDs, so call this first to map labels to values.',
                ],
                'confirm' => [
                    'type'        => 'boolean',
                    'description' => 'Required (true) to delete a product.',
                ],
            ],
            'required' => [],
        ];
    }

    public function execute(array $arguments): array
    {
        $action = $arguments['action'] ?? 'list';

        try {
            return match ($action) {
                'list'         => $this->listProducts($arguments),
                'get'          => $this->getProduct($arguments),
                'create'       => $this->saveProduct($arguments, true),
                'update'       => $this->saveProduct($arguments, false),
                'delete'       => $this->deleteProduct($arguments),
                'upload_image' => $this->uploadImage($arguments),
                'remove_image' => $this->removeImage($arguments),
                'attribute_options' => $this->getAttributeOptions($arguments),
                default        => $this->error(sprintf('Unknown action "%s".', $action)),
            };
        } catch (NoSuchEntityException $e) {
            return $this->error($e->getMessage());
        } catch (Throwable $e) {
            return $this->error('Product operation failed: ' . $e->getMessage());
        }
    }

    private function listProducts(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Catalog::products')) {
            return $deny;
        }

        $pageSize    = min(200, max(1, (int)($arguments['page_size'] ?? 20)));
        $currentPage = max(1, (int)($arguments['current_page'] ?? 1));

        $this->searchCriteriaBuilder->setPageSize($pageSize);
        $this->searchCriteriaBuilder->setCurrentPage($currentPage);

        if (!empty($arguments['sku'])) {
            $this->searchCriteriaBuilder->addFilter('sku', '%' . $arguments['sku'] . '%', 'like');
        }
        if (!empty($arguments['name'])) {
            $this->searchCriteriaBuilder->addFilter('name', '%' . $arguments['name'] . '%', 'like');
        }
        if (!empty($arguments['status'])) {
            $this->searchCriteriaBuilder->addFilter('status', (int)$arguments['status']);
        }
        if (!empty($arguments['type_id'])) {
            $this->searchCriteriaBuilder->addFilter('type_id', (string)$arguments['type_id']);
        }
        if (!empty($arguments['visibility'])) {
            $this->searchCriteriaBuilder->addFilter('visibility', (int)$arguments['visibility']);
        }
        if (!empty($arguments['category_id'])) {
            $this->searchCriteriaBuilder->addFilter('category_id', (int)$arguments['category_id']);
        }

        $sortField     = !empty($arguments['sort_by']) ? (string)$arguments['sort_by'] : 'entity_id';
        $sortDirection = strtolower((string)($arguments['sort_direction'] ?? 'asc')) === 'desc' ? 'DESC' : 'ASC';
        $sortOrder     = $this->sortOrderBuilder->setField($sortField)->setDirection($sortDirection)->create();
        $this->searchCriteriaBuilder->setSortOrders([$sortOrder]);

        $result = $this->productRepository->getList($this->searchCriteriaBuilder->create());

        $items = [];
        foreach ($result->getItems() as $product) {
            $items[] = [
                'product_id' => (int)$product->getId(),
                'sku'        => $product->getSku(),
                'name'       => $product->getName(),
                'type_id'    => $product->getTypeId(),
                'status'     => (int)$product->getStatus(),
                'visibility' => (int)$product->getVisibility(),
                'price'      => $product->getPrice() !== null ? (float)$product->getPrice() : null,
            ];
        }

        return $this->success([
            'total_count'  => $result->getTotalCount(),
            'page_size'    => $pageSize,
            'current_page' => $currentPage,
            'items'        => $items,
        ]);
    }

    private function getProduct(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Catalog::products')) {
            return $deny;
        }

        $storeId = isset($arguments['store_id']) ? (int)$arguments['store_id'] : 0;
        $product = $this->resolveProduct($arguments, $storeId);
        if ($product === null) {
            return $this->error('Provide "sku" or "product_id" to load a product.');
        }

        return $this->success($this->productToArray($product, $storeId));
    }

    private function saveProduct(array $arguments, bool $isCreate): array
    {
        if ($deny = $this->requireAnyResource('Magento_Catalog::products')) {
            return $deny;
        }

        $data = $arguments['data'] ?? [];
        if (!is_array($data)) {
            return $this->error('"data" must be an object of product fields.');
        }

        // Which EAV scope to write to. Default 0 = All Store Views (global),
        // matching the admin default scope. ProductRepository::save() writes
        // attribute values against the *current* store, so the save must run
        // inside the target store context. Creates always run globally.
        $targetStore = $isCreate ? 0 : (isset($arguments['store_id']) ? (int)$arguments['store_id'] : 0);

        if ($isCreate) {
            if (empty($arguments['sku'])) {
                return $this->error('"sku" is required to create a product.');
            }
            if (empty($data['name'])) {
                return $this->error('data.name is required to create a product.');
            }
            if (!isset($data['price'])) {
                return $this->error('data.price is required to create a product.');
            }
            $type = (string)($arguments['type_id'] ?? 'simple');
            if (!in_array($type, ['simple', 'virtual'], true)) {
                return $this->error('create supports type_id "simple" or "virtual" only.');
            }
        } elseif (empty($arguments['sku']) && empty($arguments['product_id'])) {
            return $this->error('Provide "sku" or "product_id" to update a product.');
        }

        $ignored = array_values(array_filter(
            array_keys($data),
            fn($field) => !in_array((string)$field, $this->editableAttributes, true)
                || in_array((string)$field, self::PROTECTED_FIELDS, true)
        ));

        $saved = $this->runInStore($targetStore, function () use ($isCreate, $arguments, $data, $targetStore) {
            if ($isCreate) {
                /** @var ProductInterface $product */
                $product = $this->productFactory->create();
                $product->setSku((string)$arguments['sku']);
                $product->setTypeId((string)($arguments['type_id'] ?? 'simple'));
                $product->setAttributeSetId(
                    (int)($arguments['attribute_set_id'] ?? $product->getDefaultAttributeSetId())
                );
                // Sensible defaults so a new product is usable immediately.
                $product->setStatus((int)($data['status'] ?? Status::STATUS_ENABLED));
                $product->setVisibility((int)($data['visibility'] ?? Visibility::VISIBILITY_BOTH));
            } else {
                $product = $this->resolveProduct($arguments, $targetStore);
                if ($product === null) {
                    throw new NoSuchEntityException(__('Product not found.'));
                }
            }

            foreach ($data as $field => $value) {
                $field = (string)$field;
                if (!in_array($field, $this->editableAttributes, true)
                    || in_array($field, self::PROTECTED_FIELDS, true)
                ) {
                    continue;
                }
                // status/visibility are 1-based enums, NOT 0/1 flags — map booleans
                // to the intuitive enum value instead of a blind (int) cast.
                if ($field === 'status' && is_bool($value)) {
                    $value = $value ? Status::STATUS_ENABLED : Status::STATUS_DISABLED;
                } elseif ($field === 'visibility' && is_bool($value)) {
                    $value = $value ? Visibility::VISIBILITY_BOTH : Visibility::VISIBILITY_NOT_VISIBLE;
                } elseif (is_bool($value)) {
                    $value = $value ? 1 : 0;
                }
                $product->setData($field, $value);
            }

            if (isset($arguments['website_ids']) && is_array($arguments['website_ids'])) {
                $product->setWebsiteIds(array_map('intval', $arguments['website_ids']));
            } elseif ($isCreate) {
                $defaultStoreView = $this->storeManager->getDefaultStoreView();
                if ($defaultStoreView === null) {
                    throw new LocalizedException(
                        __('No default store view is available; pass "website_ids" explicitly.')
                    );
                }
                $product->setWebsiteIds([(int)$defaultStoreView->getWebsiteId()]);
            }

            if (isset($arguments['category_ids']) && is_array($arguments['category_ids'])) {
                $product->setCategoryIds(array_map('intval', $arguments['category_ids']));
            }

            return $this->runSecure(fn() => $this->productRepository->save($product));
        });

        if (isset($arguments['stock']) && is_array($arguments['stock'])) {
            $this->updateStock($saved->getSku(), $arguments['stock']);
        }

        $reloaded = $this->productRepository->getById((int)$saved->getId(), false, $targetStore, true);

        $result = array_merge(
            [
                'message'        => $isCreate ? 'Product created.' : 'Product updated.',
                'scope_store_id' => $targetStore,
                'scope'          => $targetStore === 0 ? 'All Store Views (global)' : 'store view ' . $targetStore,
            ],
            $this->productToArray($reloaded, $targetStore)
        );

        // EAV silently drops values for attributes outside the product's
        // attribute set — surface that instead of letting it pass unnoticed.
        $notPersisted = [];
        foreach ($data as $field => $value) {
            $field = (string)$field;
            if ($value !== null
                && in_array($field, $this->editableAttributes, true)
                && !in_array($field, self::PROTECTED_FIELDS, true)
                && $reloaded->getData($field) === null
            ) {
                $notPersisted[] = $field;
            }
        }
        if ($notPersisted !== []) {
            $result['attributes_not_persisted'] = $notPersisted;
            $result['attributes_not_persisted_note'] = 'These values were accepted but came back empty after save — '
                . 'most likely the attribute is not part of this product\'s attribute set (attribute_set_id '
                . (int)$reloaded->getAttributeSetId() . ').';
        }

        if ($ignored !== []) {
            $result['ignored_attributes'] = $ignored;
            $result['ignored_note'] = 'These attributes are not in the default-Magento whitelist. To allow '
                . 'project-specific attributes, extend the whitelist via di.xml (additionalAttributes argument of '
                . 'Scandiweb\McpContent\Tool\ProductTool).';
        }

        return $this->success($result);
    }

    private function deleteProduct(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Catalog::products')) {
            return $deny;
        }

        $product = $this->resolveProduct($arguments, 0);
        if ($product === null) {
            return $this->error('Provide "sku" or "product_id" to delete a product.');
        }

        if (($arguments['confirm'] ?? null) !== true) {
            return $this->error(
                'Deleting a product removes it permanently (including media links and URL rewrites). '
                . 'Re-send with confirm=true to proceed.',
                [
                    'product_id' => (int)$product->getId(),
                    'sku'        => $product->getSku(),
                    'name'       => $product->getName(),
                ]
            );
        }

        $sku = $product->getSku();
        $id  = (int)$product->getId();
        $this->runSecure(fn() => $this->productRepository->delete($product));

        return $this->success(['message' => 'Product deleted.', 'product_id' => $id, 'sku' => $sku]);
    }

    private function uploadImage(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Catalog::products')) {
            return $deny;
        }

        $product = $this->resolveProduct($arguments, 0);
        if ($product === null) {
            return $this->error('Provide "sku" or "product_id" to upload an image.');
        }

        if (empty($arguments['image_base64']) || !is_string($arguments['image_base64'])) {
            return $this->error('"image_base64" (base64 image data) is required.');
        }

        $bytes = $this->decodeImage($arguments['image_base64']);
        if ($bytes === null) {
            return $this->error('Could not decode "image_base64" as base64 data.');
        }
        if (strlen($bytes) > self::MAX_IMAGE_BYTES) {
            return $this->error(sprintf('Image exceeds the %d MB limit.', self::MAX_IMAGE_BYTES / 1024 / 1024));
        }

        $info = @getimagesizefromstring($bytes);
        if ($info === false || !isset(self::ALLOWED_IMAGE_TYPES[$info[2]])) {
            return $this->error('Data is not a supported image (allowed: JPG, PNG, GIF, WEBP).');
        }
        $extension = self::ALLOWED_IMAGE_TYPES[$info[2]];
        $mimeType  = image_type_to_mime_type($info[2]);

        $requestedTypes = isset($arguments['types']) && is_array($arguments['types'])
            ? array_map('strval', $arguments['types'])
            : [];
        $types        = array_values(array_intersect($requestedTypes, self::MEDIA_ROLE_TYPES));
        $ignoredTypes = array_values(array_diff($requestedTypes, $types));

        $filename = $this->buildFilename($arguments['filename'] ?? null, $extension, (string)$product->getSku());

        $content = $this->imageContentFactory->create();
        $content->setBase64EncodedData(base64_encode($bytes));
        $content->setType($mimeType);
        $content->setName($filename);

        $entry = $this->mediaGalleryEntryFactory->create();
        $entry->setMediaType('image');
        $entry->setLabel((string)($arguments['label'] ?? $product->getName()));
        $entry->setPosition((int)($arguments['position'] ?? 0));
        $entry->setDisabled(false);
        $entry->setTypes($types);
        $entry->setContent($content);

        // Run in the target scope (default 0 = global): the gallery service stores
        // the label/position value rows against the *current* store.
        $targetStore = isset($arguments['store_id']) ? (int)$arguments['store_id'] : 0;
        $sku         = (string)$product->getSku();
        $entryId     = $this->runInStore(
            $targetStore,
            fn() => $this->runSecure(fn() => $this->mediaGalleryManagement->create($sku, $entry))
        );

        // Read the entry back: Magento may adjust roles on save (the first gallery
        // image gets ALL roles when none are requested), so report what was
        // actually persisted, not what was asked for.
        $savedEntries = $this->mediaGalleryManagement->getList($sku);
        $file         = null;
        $savedTypes   = $types;
        foreach ($savedEntries as $savedEntry) {
            if ((int)$savedEntry->getId() === (int)$entryId) {
                $file       = $savedEntry->getFile();
                $savedTypes = (array)$savedEntry->getTypes();
                break;
            }
        }

        $result = [
            'message'   => 'Image uploaded to the product media gallery.',
            'sku'       => $sku,
            'entry_id'  => (int)$entryId,
            'file'      => $file,
            'image_url' => $this->resolveImageUrl($file),
            'types'     => $savedTypes,
        ];

        if ($ignoredTypes !== []) {
            $result['ignored_types'] = $ignoredTypes;
            $result['ignored_types_note'] = 'Unknown image roles were ignored. Valid roles: '
                . implode(', ', self::MEDIA_ROLE_TYPES) . '.';
        }

        return $this->success($result);
    }

    private function removeImage(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Catalog::products')) {
            return $deny;
        }

        $product = $this->resolveProduct($arguments, 0);
        if ($product === null) {
            return $this->error('Provide "sku" or "product_id" to remove an image.');
        }
        if (empty($arguments['entry_id'])) {
            return $this->error('"entry_id" is required (see "media_gallery" in the get response).');
        }

        $sku     = (string)$product->getSku();
        $entryId = (int)$arguments['entry_id'];
        $this->runSecure(fn() => $this->mediaGalleryManagement->remove($sku, $entryId));

        return $this->success(['message' => 'Image removed.', 'sku' => $sku, 'entry_id' => $entryId]);
    }

    private function getAttributeOptions(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Catalog::products', 'Magento_Catalog::attributes_attributes')) {
            return $deny;
        }

        if (empty($arguments['attribute_code'])) {
            return $this->error('"attribute_code" is required (e.g. color, manufacturer, tax_class_id).');
        }

        $code      = (string)$arguments['attribute_code'];
        $attribute = $this->productAttributeRepository->get($code);

        $options = [];
        foreach ((array)($attribute->getOptions() ?? []) as $option) {
            $value = $option->getValue();
            if ($value === '' || $value === null) {
                continue; // skip the empty "-- Please Select --" placeholder
            }
            $options[] = ['value' => $value, 'label' => (string)$option->getLabel()];
        }

        return $this->success([
            'attribute_code'   => $code,
            'label'            => $attribute->getDefaultFrontendLabel(),
            'frontend_input'   => $attribute->getFrontendInput(),
            'is_user_defined'  => (bool)$attribute->getIsUserDefined(),
            'editable_via_mcp' => in_array($code, $this->editableAttributes, true),
            'options'          => $options,
            'note'             => 'select/multiselect attributes are written with option value IDs '
                . '(multiselect: array or comma-separated string of IDs).',
        ]);
    }

    // --- helpers -----------------------------------------------------------

    private function resolveProduct(array $arguments, int $storeId): ?ProductInterface
    {
        // forceReload bypasses the repository instance cache so scoped reads
        // reflect the requested store, not a previously cached scope.
        if (!empty($arguments['product_id'])) {
            return $this->productRepository->getById((int)$arguments['product_id'], false, $storeId, true);
        }

        if (!empty($arguments['sku'])) {
            return $this->productRepository->get((string)$arguments['sku'], false, $storeId, true);
        }

        return null;
    }

    /**
     * Apply stock data via the stock registry (legacy stock / default MSI source).
     *
     * @param array<string,mixed> $stock
     */
    private function updateStock(string $sku, array $stock): void
    {
        $stockItem = $this->stockRegistry->getStockItemBySku($sku);

        if (array_key_exists('qty', $stock)) {
            $stockItem->setQty((float)$stock['qty']);
        }
        if (array_key_exists('is_in_stock', $stock)) {
            $stockItem->setIsInStock((bool)$stock['is_in_stock']);
        }
        if (array_key_exists('manage_stock', $stock)) {
            $stockItem->setUseConfigManageStock(false);
            $stockItem->setManageStock((bool)$stock['manage_stock']);
        }

        $this->runSecure(fn() => $this->stockRegistry->updateStockItemBySku($sku, $stockItem));
    }

    /**
     * Run a write under a specific store scope. ProductRepository::save() writes
     * EAV attribute values against the current store, so this is what makes
     * store_id actually take effect. store 0 => admin scope = All Store Views.
     *
     * @param callable $fn
     * @return mixed
     */
    private function runInStore(int $storeId, callable $fn)
    {
        $previous = (int)$this->storeManager->getStore()->getId();
        $target   = $storeId === 0 ? Store::ADMIN_CODE : $storeId;
        $this->storeManager->setCurrentStore($target);

        try {
            return $fn();
        } finally {
            $this->storeManager->setCurrentStore($previous);
        }
    }

    private function decodeImage(string $input): ?string
    {
        $input = trim($input);
        if (preg_match('#^data:[^;]+;base64,#i', $input)) {
            $input = preg_replace('#^data:[^;]+;base64,#i', '', $input);
        }
        $input = str_replace(["\n", "\r", ' '], '', $input);

        $decoded = base64_decode($input, true);

        return ($decoded === false || $decoded === '') ? null : $decoded;
    }

    private function buildFilename(?string $requested, string $extension, string $sku): string
    {
        $base = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $sku) . '_' . uniqid();

        if ($requested) {
            $requested = pathinfo($requested, PATHINFO_FILENAME);
            $requested = preg_replace('/[^a-zA-Z0-9_\-]/', '_', (string)$requested);
            $requested = trim((string)$requested, '_');
            if ($requested !== '') {
                $base = $requested;
            }
        }

        return $base . '.' . $extension;
    }

    private function resolveImageUrl(?string $file): ?string
    {
        if (!$file) {
            return null;
        }

        $mediaBase = $this->storeManager->getStore()->getBaseUrl(UrlInterface::URL_TYPE_MEDIA);

        return $mediaBase . self::PRODUCT_MEDIA_PATH . '/' . ltrim($file, '/');
    }

    /**
     * @return array<string,mixed>
     */
    private function productToArray(ProductInterface $product, int $storeId): array
    {
        $status     = (int)$product->getStatus();
        $visibility = (int)$product->getVisibility();

        $attributes = [];
        foreach ($this->editableAttributes as $code) {
            $attributes[$code] = $product->getData($code);
        }

        $stock = null;
        try {
            $stockItem = $this->stockRegistry->getStockItemBySku((string)$product->getSku());
            $stock = [
                'qty'          => (float)$stockItem->getQty(),
                'is_in_stock'  => (bool)$stockItem->getIsInStock(),
                'manage_stock' => (bool)$stockItem->getManageStock(),
            ];
        } catch (Throwable $e) {
            // Stock info is best-effort; a product can exist without a stock item.
        }

        $mediaGallery = [];
        foreach ((array)($product->getMediaGalleryEntries() ?? []) as $entry) {
            $mediaGallery[] = [
                'entry_id' => (int)$entry->getId(),
                'file'     => $entry->getFile(),
                'url'      => $this->resolveImageUrl($entry->getFile()),
                'label'    => $entry->getLabel(),
                'position' => (int)$entry->getPosition(),
                'disabled' => (bool)$entry->isDisabled(),
                'types'    => (array)$entry->getTypes(),
            ];
        }

        return [
            'product_id'       => (int)$product->getId(),
            'sku'              => $product->getSku(),
            'type_id'          => $product->getTypeId(),
            'attribute_set_id' => (int)$product->getAttributeSetId(),
            'status'           => $status,
            'status_label'     => $status === Status::STATUS_ENABLED ? 'Enabled' : 'Disabled',
            'visibility'       => $visibility,
            'visibility_label' => match ($visibility) {
                Visibility::VISIBILITY_NOT_VISIBLE => 'Not Visible Individually',
                Visibility::VISIBILITY_IN_CATALOG  => 'Catalog',
                Visibility::VISIBILITY_IN_SEARCH   => 'Search',
                Visibility::VISIBILITY_BOTH        => 'Catalog, Search',
                default                            => (string)$visibility,
            },
            'scope_store_id'   => $storeId,
            'attributes'       => $attributes,
            'stock'            => $stock,
            'website_ids'      => array_map('intval', (array)$product->getWebsiteIds()),
            'category_ids'     => array_map('intval', (array)($product->getCategoryIds() ?? [])),
            'media_gallery'    => $mediaGallery,
            'created_at'       => $product->getCreatedAt(),
            'updated_at'       => $product->getUpdatedAt(),
        ];
    }
}
