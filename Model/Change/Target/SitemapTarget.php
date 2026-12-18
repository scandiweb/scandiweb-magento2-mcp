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
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;

/**
 * Generates the XML sitemap files of the sitemaps set up in Marketing → Site Map, like its "Generate" link
 * (Sitemap::generateXml). Rewrites the files in place; there is nothing to undo.
 */
class SitemapTarget implements PreparingTargetInterface
{
    public const TYPE = 'sitemap_generate';
    public const ACL = 'Magento_Sitemap::sitemap';
    private const COLLECTION = 'Magento\Sitemap\Model\ResourceModel\Sitemap\CollectionFactory';

    public function __construct(
        private readonly ObjectManagerInterface $objectManager,
        private readonly ModuleManager $modules,
        private readonly CatalogScope $scope
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->modules->isEnabled('Magento_Sitemap');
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
        return ['action' => 'text', 'params' => 'text', 'what_happens' => 'text'];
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
        return [self::ACL];
    }

    /** @return array<int, array{id: int, file: string, store_id: int, generated_at: ?string}> */
    public function sitemaps(): array
    {
        $list = [];
        foreach ($this->objectManager->get(self::COLLECTION)->create() as $sitemap) {
            $list[(int)$sitemap->getId()] = [
                'id' => (int)$sitemap->getId(),
                'file' => rtrim((string)$sitemap->getSitemapPath(), '/') . '/' . $sitemap->getSitemapFilename(),
                'store_id' => (int)$sitemap->getStoreId(),
                'generated_at' => $sitemap->getSitemapTime() ?: null,
            ];
        }
        return $list;
    }

    public function prepare(array $in): array
    {
        $all = $this->sitemaps();
        if (!$all) {
            throw new LocalizedException(__('No XML sitemap is set up on this store. Add one in Marketing → SEO & Search → Site Map first.'));
        }
        $ids = isset($in['sitemap_ids']) && $in['sitemap_ids'] ? array_map('intval', (array)$in['sitemap_ids']) : array_keys($all);
        $lines = [];
        foreach ($ids as $id) {
            if (!isset($all[$id])) {
                throw new LocalizedException(__('No sitemap #%1. Sitemaps: %2.', $id, implode(', ', array_map(fn($s) => '#' . $s['id'] . ' ' . $s['file'], $all))));
            }
            $lines[] = sprintf('Generates sitemap #%d: %s (store view %d, last generated %s).', $id, $all[$id]['file'], $all[$id]['store_id'], $all[$id]['generated_at'] ?? 'never');
        }
        $lines[] = 'The files are rewritten in place with the current products, categories and CMS pages; there is nothing to undo.';
        return [
            'ref' => implode(',', $ids),
            'label' => sprintf('Generate XML sitemap%s #%s', count($ids) > 1 ? 's' : '', implode(', #', $ids)),
            'payload' => ['action' => 'generate', 'params' => ['sitemap_ids' => $ids], 'what_happens' => $lines, 'warnings' => []],
            'warnings' => [],
        ];
    }

    public function execute(array $payload): mixed
    {
        $done = [];
        $collection = $this->objectManager->get(self::COLLECTION)->create()->addFieldToFilter('sitemap_id', ['in' => (array)$payload['params']['sitemap_ids']]);
        foreach ($collection as $sitemap) {
            $this->scope->run(fn() => $sitemap->generateXml(), (int)$sitemap->getStoreId());
            $done[] = (int)$sitemap->getId();
        }
        if (!$done) {
            throw new LocalizedException(__('The sitemaps of this proposal no longer exist.'));
        }
        return ['generated' => $done];
    }
}
