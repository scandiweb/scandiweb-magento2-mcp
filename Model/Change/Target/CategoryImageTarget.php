<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;
use Magento\Framework\Indexer\CacheContextFactory;
use Scandiweb\Mcp\Model\Catalog\Gallery;
use Scandiweb\Mcp\Model\Catalog\ImageFetcher;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;

/**
 * Sets or removes a category's image (attribute "image", All Store Views). The file is downloaded from an allowed
 * host at approval into media/catalog/category and the attribute gets its file name, as Magento stores it.
 * Revert puts the previous value back; the downloaded file stays in media.
 */
class CategoryImageTarget implements PreparingTargetInterface, RevertibleActionTargetInterface
{
    public const TYPE = 'category_image';
    private const DIR = 'catalog/category';

    public function __construct(
        private readonly CategoryInterfaceFactory $categoryFactory,
        private readonly CategoryResource $categoryResource,
        private readonly ImageFetcher $fetcher,
        private readonly Filesystem $filesystem,
        private readonly CacheContextFactory $cacheContextFactory,
        private readonly EventManager $eventManager
    ) {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return CategoryCreateTarget::ACL;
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
        return [CategoryCreateTarget::ACL];
    }

    public function isRevertible(array $payload): bool
    {
        return true;
    }

    public function getRevertAclResourcesFor(array $payload): array
    {
        return [CategoryCreateTarget::ACL];
    }

    public function prepare(array $in): array
    {
        $category = $this->category((int)($in['category_id'] ?? 0));
        $url = isset($in['url']) ? trim((string)$in['url']) : '';
        $old = $category->getData('image') ?: null;
        $params = ['category_id' => (int)$category->getId(), 'url' => $url ?: null, 'sha256' => null, 'before' => $old];
        if ($url !== '') {
            $image = $this->fetcher->fetch($url);
            $params['sha256'] = $image['sha256'];
            $lines = [sprintf('Downloads %s (%s, %dx%d, %d KB) and makes it the image of category "%s" (#%d) in All Store Views.',
                $url, $image['mime'], $image['width'], $image['height'], (int)ceil($image['size'] / 1024), $category->getName(), $category->getId())];
            $lines[] = 'At approval the URL is downloaded again; if the file is different from now, nothing changes.';
        } else {
            if ($old === null) {
                throw new LocalizedException(__('Category #%1 has no image to remove.', $category->getId()));
            }
            $lines = [sprintf('Removes the image of category "%s" (#%d) in All Store Views. The file stays in media.', $category->getName(), $category->getId())];
        }
        $lines[] = $old !== null ? sprintf('Current image: %s.', $old) : 'The category has no image now.';
        return [
            'ref' => (string)$category->getId(),
            'label' => sprintf('%s image of category #%d', $url !== '' ? 'Set' : 'Remove', $category->getId()),
            'payload' => [
                'action' => $url !== '' ? 'set' : 'remove',
                'params' => $params,
                'what_happens' => $lines,
                'warnings' => [],
                'undo' => 'puts the previous image back',
            ],
            'warnings' => [],
        ];
    }

    public function execute(array $payload): mixed
    {
        $p = (array)$payload['params'];
        $category = $this->category((int)$p['category_id']);
        if (($category->getData('image') ?: null) !== $p['before']) {
            throw new LocalizedException(__('The image of category #%1 was changed after this was proposed; nothing was changed. Propose it again.', $p['category_id']));
        }
        $value = null;
        if ($p['url'] !== null) {
            $image = $this->fetcher->fetch((string)$p['url']);
            if ($image['sha256'] !== $p['sha256']) {
                throw new LocalizedException(__('The image at %1 is not the same file as when it was proposed; nothing was changed. Propose it again.', $p['url']));
            }
            $value = Gallery::fileName('category-' . $category->getId(), $image['extension']);
            $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->writeFile(self::DIR . '/' . $value, $image['bytes']);
        }
        $this->write($category, $value);
        return ['image' => $value, 'before' => $p['before']];
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        $p = (array)$payload['params'];
        $category = $this->category((int)$p['category_id']);
        if (($category->getData('image') ?: null) !== ($result['image'] ?? null)) {
            throw new LocalizedException(__('The image of category #%1 was changed again since; it is left as it is.', $p['category_id']));
        }
        $this->write($category, $p['before']);
        return ['note' => sprintf('Category #%d image set back to %s.', $p['category_id'], $p['before'] ?? '(none)')];
    }

    private function write(Category $category, ?string $value): void
    {
        $category->setData('image', $value);
        $this->categoryResource->saveAttribute($category, 'image');
        $context = $this->cacheContextFactory->create();
        $context->registerEntities(Category::CACHE_TAG, [(int)$category->getId()]);
        $this->eventManager->dispatch('clean_cache_by_tags', ['object' => $context]);
    }

    private function category(int $id): Category
    {
        /** @var Category $category */
        $category = $this->categoryFactory->create();
        $category->setStoreId(0);
        $this->categoryResource->load($category, $id);
        if (!$category->getId()) {
            throw new LocalizedException(__('No category with id %1.', $id));
        }
        return $category;
    }
}
