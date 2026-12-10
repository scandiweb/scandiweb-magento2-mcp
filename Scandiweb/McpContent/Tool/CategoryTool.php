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
use Magento\Catalog\Api\CategoryLinkRepositoryInterface;
use Magento\Catalog\Api\CategoryManagementInterface;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Catalog\Api\Data\CategoryProductLinkInterfaceFactory;
use Magento\Catalog\Api\Data\CategoryTreeInterface;
use Magento\Catalog\Model\Category;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Filesystem;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * MCP tool for catalog categories — the storefront menu tree.
 *
 * Wraps the native category service contracts and adds the capability the
 * connector lacked: a general category media upload (upload_image) that decodes
 * an in-band base64 image (e.g. one an AI just generated), writes it into the
 * catalog category media directory, and assigns it to the category's image
 * attribute — no admin controller round-trip required.
 */
class CategoryTool extends AbstractContentTool
{
    private const CATEGORY_MEDIA_PATH = 'catalog/category';

    private const ALLOWED_IMAGE_TYPES = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_GIF  => 'gif',
        IMAGETYPE_WEBP => 'webp',
    ];

    private const MAX_IMAGE_BYTES = 12 * 1024 * 1024;

    /** Commonly used writable fields (documentation hint; any attribute is accepted). */
    private const FIELDS = [
        'name', 'is_active', 'include_in_menu', 'position', 'url_key',
        'description', 'meta_title', 'meta_keywords', 'meta_description',
        'display_mode', 'landing_page', 'is_anchor', 'available_sort_by',
        'default_sort_by', 'custom_use_parent_settings', 'image',
    ];

    /** Structural fields that must never be set from user input. */
    private const PROTECTED_FIELDS = [
        'entity_id', 'id', 'row_id', 'path', 'level', 'children',
        'children_count', 'created_at', 'updated_at', 'parent_id',
    ];

    public function __construct(
        AclBuilder $aclBuilder,
        Registry $registry,
        ModuleManager $moduleManager,
        ObjectManagerInterface $objectManager,
        private CategoryRepositoryInterface $categoryRepository,
        private CategoryInterfaceFactory $categoryFactory,
        private CategoryManagementInterface $categoryManagement,
        private CategoryLinkRepositoryInterface $categoryLinkRepository,
        private CategoryProductLinkInterfaceFactory $productLinkFactory,
        private Filesystem $filesystem,
        private StoreManagerInterface $storeManager,
        private EavConfig $eavConfig
    ) {
        parent::__construct(
            $aclBuilder,
            $registry,
            $moduleManager,
            $objectManager
        );
    }

    public function getTitle(): string
    {
        return (string)__('Category');
    }

    public function getDescription(): string
    {
        return 'Manage catalog categories (the storefront menu tree). '
            . 'Actions: tree | get | create | update | delete | move | upload_image | assign_products. '
            . 'Menu fields live in "data": name, is_active, include_in_menu, position, url_key, description, '
            . 'display_mode, landing_page (CMS block id), is_anchor, meta_title/keywords/description. '
            . 'create requires data.name and parent_id. move re-parents a category (parent_id + optional after_id). '
            . 'delete cascades to children and product links, so it requires confirm=true. '
            . 'upload_image accepts a base64 image (image_base64, optionally a data: URI) — ideal for inserting an '
            . 'AI-generated image directly — writes it to media and sets the category image attribute. '
            . 'assign_products links product SKUs to the category.';
    }

    public function getInputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'action' => [
                    'type'        => 'string',
                    'enum'        => ['tree', 'get', 'create', 'update', 'delete', 'move', 'upload_image', 'assign_products'],
                    'description' => 'Operation to perform.',
                    'default'     => 'tree',
                ],
                'category_id' => [
                    'type'        => 'integer',
                    'description' => 'Target category ID (get/update/delete/move/upload_image/assign_products).',
                ],
                'parent_id' => [
                    'type'        => 'integer',
                    'description' => 'Parent category ID (required for create; new parent for move).',
                ],
                'after_id' => [
                    'type'        => 'integer',
                    'description' => 'For move: place the category after this sibling ID (optional).',
                ],
                'root_id' => [
                    'type'        => 'integer',
                    'description' => 'For tree: root category ID to start from (optional, defaults to store root).',
                ],
                'depth' => [
                    'type'        => 'integer',
                    'description' => 'For tree: maximum depth to return (optional).',
                ],
                'store_id' => [
                    'type'        => 'integer',
                    'description' => 'Scope the read/write to a store. For create/update/upload_image this drives which '
                        . 'scope EAV values are written to. Default 0 = All Store Views (global). Pass a store-view id '
                        . '(e.g. 1) to set a per-store-view override for that view only.',
                ],
                'data' => [
                    'type'        => 'object',
                    'description' => 'Field map for create/update. Any category attribute is accepted (interface fields + '
                        . 'EAV/custom attributes). Common keys: ' . implode(', ', self::FIELDS) . '. '
                        . 'On create, satisfy the store\'s required attributes that have no default (e.g. this store '
                        . 'requires enable_subcategory_slider and include_in_parent_subcategory_slider). '
                        . 'Booleans are accepted for flag attributes.',
                ],
                'image_base64' => [
                    'type'        => 'string',
                    'description' => 'For upload_image: base64-encoded image bytes, optionally as a data: URI (data:image/png;base64,...).',
                ],
                'filename' => [
                    'type'        => 'string',
                    'description' => 'For upload_image: desired file name (optional; sanitized, a unique suffix is always '
                        . 'appended so existing files are never overwritten, extension enforced from the image type).',
                ],
                'attribute_code' => [
                    'type'        => 'string',
                    'description' => 'For upload_image: the category image attribute to set (default "image"). '
                        . 'Must be an attribute whose input type is image.',
                ],
                'skus' => [
                    'type'        => 'array',
                    'items'       => ['type' => 'string'],
                    'description' => 'For assign_products: product SKUs to link to the category.',
                ],
                'confirm' => [
                    'type'        => 'boolean',
                    'description' => 'Required (true) to perform a cascading delete.',
                ],
            ],
            'required' => [],
        ];
    }

    public function execute(array $arguments): array
    {
        $action = $arguments['action'] ?? 'tree';

        try {
            return match ($action) {
                'tree'            => $this->getTree($arguments),
                'get'             => $this->getCategoryEntity($arguments),
                'create'          => $this->saveCategory($arguments, true),
                'update'          => $this->saveCategory($arguments, false),
                'delete'          => $this->deleteCategory($arguments),
                'move'            => $this->moveCategory($arguments),
                'upload_image'    => $this->uploadImage($arguments),
                'assign_products' => $this->assignProducts($arguments),
                default           => $this->error(sprintf('Unknown action "%s".', $action)),
            };
        } catch (Throwable $e) {
            return $this->exceptionError('Category operation failed', $e);
        }
    }

    private function getTree(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Catalog::categories')) {
            return $deny;
        }

        $rootId = isset($arguments['root_id']) ? (int)$arguments['root_id'] : null;
        $depth  = isset($arguments['depth']) ? (int)$arguments['depth'] : null;

        $tree = $this->categoryManagement->getTree($rootId, $depth);

        return $this->success(['tree' => $this->treeToArray($tree)]);
    }

    private function getCategoryEntity(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Catalog::categories')) {
            return $deny;
        }

        if (empty($arguments['category_id'])) {
            return $this->error('"category_id" is required.');
        }

        $storeId  = isset($arguments['store_id']) ? (int)$arguments['store_id'] : null;
        $category = $this->categoryRepository->get((int)$arguments['category_id'], $storeId);

        return $this->success($this->categoryToArray($category));
    }

    private function saveCategory(array $arguments, bool $isCreate): array
    {
        if ($deny = $this->requireAnyResource('Magento_Catalog::categories')) {
            return $deny;
        }

        $data = $arguments['data'] ?? [];
        if (!is_array($data)) {
            return $this->error('"data" must be an object of category fields.');
        }

        // Which scope to write to. Default 0 = All Store Views (global), matching
        // the admin default and the REST API. Pass a store-view id to scope a
        // per-store override. This MUST drive the store context of the save, since
        // CategoryRepository::save() writes EAV values against the *current* store.
        $targetStore = isset($arguments['store_id']) ? (int)$arguments['store_id'] : 0;

        if ($isCreate) {
            if (empty($data['name'])) {
                return $this->error('data.name is required to create a category.');
            }

            $parentId = (int)($arguments['parent_id'] ?? $data['parent_id'] ?? 0);

            if ($parentId <= 0) {
                return $this->error('"parent_id" is required to create a category.');
            }
        } elseif (empty($arguments['category_id'])) {
            return $this->error('"category_id" is required to update a category.');
        }

        $saved = $this->runInStore($targetStore, function () use ($isCreate, $arguments, $data, $targetStore) {
            if ($isCreate) {
                /** @var CategoryInterface $category */
                $category = $this->categoryFactory->create();
                $category->setParentId((int)($arguments['parent_id'] ?? $data['parent_id'] ?? 0));
                // Sensible defaults so a new menu entry is usable immediately.
                $category->setIsActive((int)($data['is_active'] ?? 1));
                $category->setIncludeInMenu((int)($data['include_in_menu'] ?? 1));
            } else {
                $category = $this->categoryRepository->get((int)$arguments['category_id'], $targetStore);
            }

            // Pass-through of any category attribute (interface fields + EAV/custom
            // attributes), so store-specific required attributes can be satisfied.
            // JSON booleans are normalised to Magento's 1/0 int flags.
            foreach ($data as $field => $value) {
                if (in_array((string)$field, self::PROTECTED_FIELDS, true)) {
                    continue;
                }
                if (is_bool($value)) {
                    $value = $value ? 1 : 0;
                }
                $category->setData((string)$field, $value);
            }

            return $this->runSecure(fn() => $this->categoryRepository->save($category));
        });

        return $this->success(array_merge(
            [
                'message'      => $isCreate ? 'Category created.' : 'Category updated.',
                'scope_store_id' => $targetStore,
                'scope'        => $targetStore === 0 ? 'All Store Views (global)' : 'store view ' . $targetStore,
            ],
            $this->categoryToArray($saved)
        ));
    }

    private function deleteCategory(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Catalog::categories')) {
            return $deny;
        }

        if (empty($arguments['category_id'])) {
            return $this->error('"category_id" is required.');
        }

        $category = $this->categoryRepository->get((int)$arguments['category_id']);

        if (($arguments['confirm'] ?? null) !== true) {
            $childCount = (int)$this->categoryManagement->getCount();

            return $this->error(
                'Deleting a category also removes its subcategories, product links and URL rewrites. '
                . 'Re-send with confirm=true to proceed.',
                [
                    'category_id'          => (int)$category->getId(),
                    'name'                 => $category->getName(),
                    'total_categories_now' => $childCount,
                ]
            );
        }

        $id = (int)$category->getId();
        $this->runSecure(fn() => $this->categoryRepository->delete($category));

        return $this->success(['message' => 'Category deleted.', 'category_id' => $id]);
    }

    private function moveCategory(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Catalog::categories')) {
            return $deny;
        }

        if (empty($arguments['category_id']) || empty($arguments['parent_id'])) {
            return $this->error('"category_id" and "parent_id" are required to move a category.');
        }

        $categoryId = (int)$arguments['category_id'];
        $parentId   = (int)$arguments['parent_id'];
        $afterId    = isset($arguments['after_id']) ? (int)$arguments['after_id'] : null;

        $moved = $this->runSecure(fn() => $this->categoryManagement->move($categoryId, $parentId, $afterId));

        return $this->success([
            'message'     => $moved ? 'Category moved.' : 'Move returned false.',
            'category_id' => $categoryId,
            'parent_id'   => $parentId,
        ]);
    }

    private function uploadImage(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Catalog::categories')) {
            return $deny;
        }

        if (empty($arguments['category_id'])) {
            return $this->error('"category_id" is required.');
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

        $categoryId  = (int)$arguments['category_id'];
        $attribute   = !empty($arguments['attribute_code']) ? (string)$arguments['attribute_code'] : 'image';
        if (!$this->isImageAttribute($attribute)) {
            return $this->error(sprintf(
                '"%s" is not a category image attribute. upload_image can only set attributes whose input type is image.',
                $attribute
            ));
        }
        $targetStore = isset($arguments['store_id']) ? (int)$arguments['store_id'] : 0;
        $filename    = $this->buildFilename($arguments['filename'] ?? null, $extension, $categoryId);

        $relativePath = self::CATEGORY_MEDIA_PATH . '/' . $filename;
        $mediaDir     = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        $mediaDir->create(self::CATEGORY_MEDIA_PATH);
        $mediaDir->writeFile($relativePath, $bytes);

        // Match this store's stored convention: a root-relative /media/... path,
        // which Category::getImageUrl() returns verbatim.
        $attributeValue = '/media/' . $relativePath;

        // Write the image attribute at the target scope (default 0 = All Store
        // Views), since the image attribute is EAV-scoped by the current store.
        $saved = $this->runInStore($targetStore, function () use ($categoryId, $attribute, $attributeValue, $targetStore) {
            $category = $this->categoryRepository->get($categoryId, $targetStore);
            $category->setData($attribute, $attributeValue);

            return $this->runSecure(fn() => $this->categoryRepository->save($category));
        });

        return $this->success([
            'message'        => 'Image uploaded and assigned.',
            'scope_store_id' => $targetStore,
            'category_id'    => (int)$saved->getId(),
            'attribute_code' => $attribute,
            'stored_value'   => $attributeValue,
            'media_path'     => $relativePath,
            'image_url'      => $this->resolveImageUrl($saved->getData($attribute)),
        ]);
    }

    private function assignProducts(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Catalog::categories')) {
            return $deny;
        }

        if (empty($arguments['category_id'])) {
            return $this->error('"category_id" is required.');
        }
        $skus = $arguments['skus'] ?? [];
        if (!is_array($skus) || $skus === []) {
            return $this->error('"skus" (non-empty array of product SKUs) is required.');
        }

        $categoryId = (int)$arguments['category_id'];
        // Ensure the category exists (throws NoSuchEntity otherwise).
        $this->categoryRepository->get($categoryId);

        $assigned = [];
        $failed   = [];
        $position = 0;

        foreach ($skus as $sku) {
            try {
                $link = $this->productLinkFactory->create();
                $link->setSku((string)$sku);
                $link->setCategoryId($categoryId);
                $link->setPosition($position++);
                $this->runSecure(fn() => $this->categoryLinkRepository->save($link));
                $assigned[] = (string)$sku;
            } catch (Throwable $e) {
                $failed[(string)$sku] = $this->safeExceptionMessage($e) ?? 'Could not be assigned.';
            }
        }

        return $this->success([
            'message'     => sprintf('%d product(s) assigned, %d failed.', count($assigned), count($failed)),
            'category_id' => $categoryId,
            'assigned'    => $assigned,
            'failed'      => $failed,
        ]);
    }

    // --- helpers -----------------------------------------------------------

    /**
     * Run a write under a specific store scope. CategoryRepository::save() writes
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

    /**
     * Whether $code is a category attribute rendered as an image upload. Limits
     * upload_image to attributes meant to hold a media path, so it cannot be used
     * to overwrite an arbitrary attribute (name, url_key, is_active, …).
     */
    private function isImageAttribute(string $code): bool
    {
        if (!preg_match('/\A[a-z][a-z0-9_]*\z/', $code)) {
            return false;
        }
        try {
            $attribute = $this->eavConfig->getAttribute(Category::ENTITY, $code);
        } catch (Throwable $e) {
            return false;
        }

        return $attribute !== null && $attribute->getId() && $attribute->getFrontendInput() === 'image';
    }

    /**
     * File name for an upload. A random suffix is always appended — also to a
     * caller-supplied name — so an upload can never replace a file that is already
     * in catalog/category.
     */
    private function buildFilename(?string $requested, string $extension, int $categoryId): string
    {
        $base = 'category_' . $categoryId;

        if ($requested) {
            $requested = pathinfo($requested, PATHINFO_FILENAME);
            $requested = preg_replace('/[^a-zA-Z0-9_\-]/', '_', (string)$requested);
            $requested = substr(trim((string)$requested, '_'), 0, 80);
            if ($requested !== '') {
                $base = $requested;
            }
        }

        return $base . '_' . bin2hex(random_bytes(6)) . '.' . $extension;
    }

    private function resolveImageUrl(?string $value): ?string
    {
        if (!$value) {
            return null;
        }

        if (str_starts_with($value, '/')) {
            $base = rtrim($this->storeManager->getStore()->getBaseUrl(UrlInterface::URL_TYPE_WEB), '/');

            return $base . $value;
        }

        $mediaBase = $this->storeManager->getStore()->getBaseUrl(UrlInterface::URL_TYPE_MEDIA);

        return $mediaBase . self::CATEGORY_MEDIA_PATH . '/' . ltrim($value, '/');
    }

    /**
     * @return array<string,mixed>
     */
    private function treeToArray(CategoryTreeInterface $tree): array
    {
        $children = [];
        foreach ((array)$tree->getChildrenData() as $child) {
            $children[] = $this->treeToArray($child);
        }

        return [
            'id'              => (int)$tree->getId(),
            'parent_id'       => (int)$tree->getParentId(),
            'name'            => $tree->getName(),
            'is_active'       => (bool)$tree->getIsActive(),
            'position'        => (int)$tree->getPosition(),
            'level'           => (int)$tree->getLevel(),
            'product_count'   => (int)$tree->getProductCount(),
            'include_in_menu' => $tree->getData('include_in_menu') !== null ? (bool)$tree->getData('include_in_menu') : null,
            'children'        => $children,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function categoryToArray(CategoryInterface $category): array
    {
        $image = $category->getData('image');

        return [
            'id'              => (int)$category->getId(),
            'parent_id'       => (int)$category->getParentId(),
            'name'            => $category->getName(),
            'is_active'       => (bool)$category->getIsActive(),
            'include_in_menu' => (bool)$category->getIncludeInMenu(),
            'position'        => (int)$category->getPosition(),
            'level'           => (int)$category->getLevel(),
            'path'            => $category->getPath(),
            'url_key'         => $category->getData('url_key'),
            'description'     => $category->getData('description'),
            'display_mode'    => $category->getData('display_mode'),
            'landing_page'    => $category->getData('landing_page'),
            'is_anchor'       => $category->getData('is_anchor') !== null ? (bool)$category->getData('is_anchor') : null,
            'meta_title'      => $category->getData('meta_title'),
            'image'           => $image,
            'image_url'       => $this->resolveImageUrl(is_string($image) ? $image : null),
        ];
    }
}
