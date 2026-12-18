<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Catalog\Gallery;
use Scandiweb\Mcp\Model\Catalog\ImageFetcher;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;

/**
 * Adds an image from an allow-listed https URL to a product gallery. The image is downloaded at proposal time (checked
 * and fingerprinted) and again at approval; a different file at approval is refused. Revert removes the image and puts
 * the roles (base, small, thumbnail, swatch) back on the images that had them.
 */
class ProductImageAddTarget implements PreparingTargetInterface, RevertibleActionTargetInterface
{
    public const TYPE = 'product_image_add';

    public function __construct(
        private readonly Gallery $gallery,
        private readonly ImageFetcher $fetcher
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
        $product = $this->gallery->product(trim((string)($in['sku'] ?? '')));
        $video = isset($in['video_url']) && trim((string)$in['video_url']) !== '' ? self::video((string)$in['video_url']) : null;
        $url = trim((string)($in['url'] ?? ''));
        if ($url === '' && !$video) {
            throw new LocalizedException(__('url is required: the https address of the image.'));
        }
        if ($url === '' && $video) {
            $url = $video['thumbnail'] ?? throw new LocalizedException(__('A Vimeo video needs url: the https address of its preview image.'));
        }
        $image = $this->fetcher->fetch($url, $video['thumb_hosts'] ?? []);
        $types = $this->types((array)($in['roles'] ?? []));
        $hasImages = (bool)$this->gallery->entries($product['sku']);
        $params = [
            'sku' => $product['sku'],
            'product_id' => $product['id'],
            'url' => $url,
            'sha256' => $image['sha256'],
            'label' => isset($in['label']) && $in['label'] !== '' ? (string)$in['label'] : null,
            'position' => (int)($in['position'] ?? 0),
            'hidden' => (bool)($in['hidden'] ?? false),
            'types' => $types,
            'video' => $video ? ['provider' => $video['provider'], 'url' => $video['url'], 'title' => trim((string)($in['video_title'] ?? '')) ?: (isset($in['label']) && $in['label'] !== '' ? (string)$in['label'] : $product['name']),
                'description' => isset($in['video_description']) ? (string)$in['video_description'] : null, 'thumb_hosts' => $video['thumb_hosts']] : null,
        ];
        $roles = array_keys(array_intersect(Gallery::ROLES, $types));
        $lines = $video ? [sprintf('Adds the %s video %s to the gallery of SKU %s, with the preview image below.', ucfirst($video['provider']), $video['url'], $product['sku'])] : [];
        $lines = [...$lines,
            sprintf('Downloads %s (%s, %dx%d, %d KB) and adds it to the gallery of SKU %s "%s".', $url, $image['mime'], $image['width'], $image['height'], (int)ceil($image['size'] / 1024), $product['sku'], $product['name']),
            sprintf('Label: %s; position %d; %s.', $params['label'] ?? '(none)', $params['position'], $params['hidden'] ? 'hidden from the product page' : 'shown on the product page'),
            $roles ? 'Becomes the ' . implode(', ', $roles) . ' image (in All Store Views).'
                : ($hasImages ? 'Gets no role (base, small, thumbnail stay as they are).' : 'It is the product\'s first image, so Magento makes it the base, small and thumbnail image.'),
            'At approval the URL is downloaded again; if the file is different from now, nothing is added.',
            'Revert removes the image again and gives the roles back to the images that had them.',
        ];
        return [
            'ref' => $product['sku'],
            'label' => sprintf('Add image to SKU %s', $product['sku']),
            'payload' => [
                'action' => 'add',
                'params' => $params,
                'what_happens' => $lines,
                'warnings' => [],
                'undo' => 'removes the image and gives the roles back',
            ],
            'warnings' => [],
        ];
    }

    public function execute(array $payload): mixed
    {
        $p = (array)$payload['params'];
        $product = $this->gallery->product((string)$p['sku']);
        $image = $this->fetcher->fetch((string)$p['url'], (array)($p['video']['thumb_hosts'] ?? []));
        if ($image['sha256'] !== $p['sha256']) {
            throw new LocalizedException(__('The image at %1 is not the same file as when it was proposed; nothing was added. Propose it again.', $p['url']));
        }
        $before = $this->gallery->roles($product['id']);
        $entryId = empty($p['video'])
            ? $this->gallery->add($product['sku'], $image['bytes'], $image['mime'], Gallery::fileName($product['sku'], $image['extension']),
                $p['label'], (int)$p['position'], (bool)$p['hidden'], (array)$p['types'])
            : $this->gallery->addVideo($product['sku'], $image['bytes'], $image['mime'], Gallery::fileName($product['sku'], $image['extension']),
                $p['label'], (int)$p['position'], (bool)$p['hidden'], (array)$p['types'], (array)$p['video']);
        $entry = $this->gallery->entry($product['sku'], $entryId);
        return ['entry_id' => $entryId, 'file' => $entry->getFile(), 'roles_before' => $before, 'roles_after' => $this->gallery->roles($product['id'])];
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        $p = (array)$payload['params'];
        $entryId = (int)($result['entry_id'] ?? 0);
        $product = $this->gallery->product((string)$p['sku']);
        $entries = $this->gallery->entries($product['sku']);
        if (!isset($entries[$entryId]) || $entries[$entryId]->getFile() !== ($result['file'] ?? null)) {
            return ['note' => sprintf('The added image (#%d) is no longer in the gallery of SKU %s; nothing to remove.', $entryId, $product['sku'])];
        }
        $now = $this->gallery->roles($product['id']);
        $this->gallery->remove($product['sku'], $entryId);
        $restore = [];
        $kept = [];
        foreach ((array)($result['roles_before'] ?? []) as $role => $file) {
            if (($now[$role] ?? null) === ($result['file'] ?? null)) {
                $restore[$role] = $file;
            } elseif (($now[$role] ?? null) !== ($result['roles_after'][$role] ?? null)) {
                $kept[] = $role;
            }
        }
        $this->gallery->setRoles($product['id'], $restore);
        return ['note' => sprintf('Image #%d removed from SKU %s.', $entryId, $product['sku'])
            . ($restore ? ' Roles given back: ' . implode(', ', array_keys($restore)) . '.' : '')
            . ($kept ? ' Changed since, left as they are: ' . implode(', ', $kept) . '.' : '')];
    }

    /**
     * @return string[] role attributes
     */
    private function types(array $roles): array
    {
        $available = $this->gallery->roleAttributes();
        $types = [];
        foreach ($roles as $role) {
            $code = Gallery::ROLES[(string)$role] ?? null;
            if ($code === null || !in_array($code, $available, true)) {
                throw new LocalizedException(__('Unknown image role "%1". Roles: %2.', (string)$role, implode(', ', array_keys(array_intersect(Gallery::ROLES, $available)))));
            }
            $types[$code] = $code;
        }
        return array_values($types);
    }

    /**
     * YouTube or Vimeo link → provider, canonical URL, and for YouTube its thumbnail on YouTube's own image host.
     *
     * @return array{provider: string, url: string, thumbnail: ?string, thumb_hosts: string[]}
     */
    public static function video(string $url): array
    {
        $url = trim($url);
        if (preg_match('#^https://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{11})#', $url, $m)) {
            return ['provider' => 'youtube', 'url' => 'https://www.youtube.com/watch?v=' . $m[1],
                'thumbnail' => 'https://img.youtube.com/vi/' . $m[1] . '/hqdefault.jpg', 'thumb_hosts' => ['img.youtube.com', 'i.ytimg.com']];
        }
        if (preg_match('#^https://(?:www\.|player\.)?vimeo\.com/(?:video/)?(\d+)#', $url, $m)) {
            return ['provider' => 'vimeo', 'url' => 'https://vimeo.com/' . $m[1], 'thumbnail' => null, 'thumb_hosts' => ['i.vimeocdn.com']];
        }
        throw new LocalizedException(__('video_url must be a YouTube or Vimeo link (https://www.youtube.com/watch?v=…, https://youtu.be/…, https://vimeo.com/…).'));
    }
}
