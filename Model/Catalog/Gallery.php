<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Catalog;

use Magento\Catalog\Api\Data\ProductAttributeMediaGalleryEntryInterface;
use Magento\Catalog\Api\Data\ProductAttributeMediaGalleryEntryInterfaceFactory;
use Magento\Catalog\Api\ProductAttributeMediaGalleryManagementInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Action as ProductAction;
use Magento\Catalog\Model\Product\Gallery\Processor;
use Magento\Catalog\Model\Product\Media\Config as MediaConfig;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\Api\Data\ImageContentInterfaceFactory;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;

/**
 * Product gallery: add and remove through ProductAttributeMediaGalleryManagementInterface (REST /V1/products/:sku/media), always in
 * "All Store Views"; image roles (base, small, thumbnail, swatch) through Product\Action like the admin mass update.
 */
class Gallery
{
    /** Tool name => product attribute */
    public const ROLES = ['base' => 'image', 'small' => 'small_image', 'thumbnail' => 'thumbnail', 'swatch' => 'swatch_image'];
    public const BACKUP_DIR = 'scandiweb_mcp/removed_images';

    public function __construct(
        private readonly ProductAttributeMediaGalleryManagementInterface $management,
        private readonly ProductAttributeMediaGalleryEntryInterfaceFactory $entryFactory,
        private readonly ImageContentInterfaceFactory $contentFactory,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ProductResource $productResource,
        private readonly ProductAction $productAction,
        private readonly MediaConfig $mediaConfig,
        private readonly Filesystem $filesystem,
        private readonly CatalogScope $scope,
        private readonly Processor $processor,
        private readonly ProductPageCache $pageCache,
        private readonly \Magento\Framework\Api\Data\VideoContentInterfaceFactory $videoFactory
    ) {
    }

    /**
     * @return array{id: int, sku: string, name: string}
     */
    public function product(string $sku): array
    {
        $id = $sku !== '' ? $this->productResource->getIdBySku($sku) : false;
        if (!$id) {
            throw new LocalizedException(__('No product with SKU "%1".', $sku));
        }
        $product = $this->productRepository->getById((int)$id, false, 0, true);
        return ['id' => (int)$id, 'sku' => (string)$product->getSku(), 'name' => (string)$product->getName()];
    }

    /**
     * @return array<int, ProductAttributeMediaGalleryEntryInterface> entry id => entry
     */
    public function entries(string $sku): array
    {
        $list = [];
        foreach ($this->management->getList($sku) as $entry) {
            $list[(int)$entry->getId()] = $entry;
        }
        return $list;
    }

    public function entry(string $sku, int $entryId): ProductAttributeMediaGalleryEntryInterface
    {
        return $this->entries($sku)[$entryId]
            ?? throw new LocalizedException(__('SKU %1 has no image with id %2 (see images[].id in catalog_product_get).', $sku, $entryId));
    }

    /**
     * @return array<string, ?string> product attribute => file ("All Store Views"); null = no image
     */
    public function roles(int $productId): array
    {
        $codes = $this->roleAttributes();
        $raw = $this->productResource->getAttributeRawValue($productId, $codes, 0);
        $raw = is_array($raw) ? $raw : [$codes[0] => $raw];
        $roles = [];
        foreach ($codes as $code) {
            $value = $raw[$code] ?? null;
            $roles[$code] = ($value === null || $value === '' || $value === false || $value === 'no_selection') ? null : (string)$value;
        }
        return $roles;
    }

    /**
     * @param array<string, ?string> $roles product attribute => file or null
     */
    public function setRoles(int $productId, array $roles): void
    {
        if (!$roles) {
            return;
        }
        $data = array_map(fn($file) => $file ?? 'no_selection', $roles);
        $this->scope->run(fn() => $this->productAction->updateAttributes([$productId], $data, 0));
        $this->pageCache->clean([$productId]);
    }

    /**
     * @return string[] role attributes that exist in this store (swatch_image only with Magento_Swatches)
     */
    public function roleAttributes(): array
    {
        return array_values(array_filter(self::ROLES, fn($code) => (bool)$this->productResource->getAttribute($code)));
    }

    /**
     * @param string[] $types role attributes for the new image
     * @return int the new entry id
     */
    public function add(string $sku, string $bytes, string $mime, string $fileName, ?string $label, int $position, bool $disabled, array $types): int
    {
        $content = $this->contentFactory->create();
        $content->setBase64EncodedData(base64_encode($bytes))->setType($mime)->setName($fileName);
        $entry = $this->entryFactory->create();
        $entry->setMediaType('image')
            ->setLabel($label)
            ->setPosition($position)
            ->setDisabled($disabled)
            ->setTypes($types)
            ->setContent($content);
        return (int)$this->scope->run(fn() => $this->management->create($sku, $entry));
    }

    /**
     * A YouTube or Vimeo video, like "Add Video" in the product form: an external-video gallery entry with a preview image.
     *
     * @param array{provider: string, url: string, title: string, description: ?string} $video
     */
    public function addVideo(string $sku, string $bytes, string $mime, string $fileName, ?string $label, int $position, bool $disabled, array $types, array $video): int
    {
        $content = $this->contentFactory->create();
        $content->setBase64EncodedData(base64_encode($bytes))->setType($mime)->setName($fileName);
        $videoContent = $this->videoFactory->create();
        $videoContent->setMediaType('external-video')->setVideoProvider($video['provider'])->setVideoUrl($video['url'])
            ->setVideoTitle($video['title'])->setVideoDescription((string)($video['description'] ?? ''))->setVideoMetadata('');
        $entry = $this->entryFactory->create();
        $entry->setMediaType('external-video')->setLabel($label)->setPosition($position)->setDisabled($disabled)->setTypes($types)->setContent($content);
        $extension = $entry->getExtensionAttributes();
        if ($extension === null || !method_exists($extension, 'setVideoContent')) {
            throw new \Magento\Framework\Exception\LocalizedException(__('Product videos need the Magento_ProductVideo module, which is not enabled on this store.'));
        }
        $extension->setVideoContent($videoContent);
        $entry->setExtensionAttributes($extension);
        return (int)$this->scope->run(fn() => $this->management->create($sku, $entry));
    }

    /**
     * Label, position, hidden of one image, the way the admin product form saves them (Gallery\Processor::updateImage and a
     * product save in All Store Views). Not the gallery management update(): through ProductRepository it stores a copy
     * of the file under a new name on every call.
     *
     * @param array{label?: string, position?: int, disabled?: bool} $data
     */
    public function update(string $sku, string $file, array $data): void
    {
        $this->scope->run(function () use ($sku, $file, $data) {
            /** @var \Magento\Catalog\Model\Product $product */
            $product = $this->productRepository->get($sku, true, 0, true);
            $this->processor->updateImage($product, $file, $data);
            $this->productResource->save($product);
        });
    }

    public function remove(string $sku, int $entryId): void
    {
        $this->scope->run(fn() => $this->management->remove($sku, $entryId));
    }

    /**
     * Copies the image file into var/ before Magento deletes it, so Revert can add it back.
     *
     * @return string the backup path relative to var/
     */
    public function backup(string $file): string
    {
        $media = $this->filesystem->getDirectoryRead(DirectoryList::MEDIA);
        $source = $this->mediaConfig->getBaseMediaPath() . '/' . ltrim($file, '/');
        if (!$media->isFile($source)) {
            throw new LocalizedException(__('The image file %1 is missing on disk, so it could not be kept for Revert; nothing was removed.', $file));
        }
        $bytes = $media->readFile($source);
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION)) ?: 'img';
        $path = self::BACKUP_DIR . '/' . hash('sha256', $bytes) . '.' . preg_replace('/[^a-z0-9]/', '', $extension);
        $var = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
        if (!$var->isFile($path)) {
            $var->writeFile($path, $bytes);
        }
        return $path;
    }

    public function readBackup(string $path): string
    {
        if (!str_starts_with($path, self::BACKUP_DIR . '/') || str_contains($path, '..')) {
            throw new LocalizedException(__('Invalid image backup path.'));
        }
        $var = $this->filesystem->getDirectoryRead(DirectoryList::VAR_DIR);
        if (!$var->isFile($path)) {
            throw new LocalizedException(__('The kept copy of the image (var/%1) is gone, so it cannot be added back.', $path));
        }
        return $var->readFile($path);
    }

    public static function fileName(string $sku, string $extension): string
    {
        $base = trim((string)preg_replace('/[^a-z0-9_-]+/', '-', strtolower($sku)), '-') ?: 'image';
        return substr($base, 0, 60) . '-' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $extension;
    }
}
