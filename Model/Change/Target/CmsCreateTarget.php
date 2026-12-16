<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\Data\BlockInterfaceFactory;
use Magento\Cms\Api\Data\PageInterfaceFactory;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\HtmlRisk;
use Scandiweb\Mcp\Model\Content\PageLayouts;
use Scandiweb\Mcp\Model\Content\ThemeCss;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;

/**
 * Creates a CMS page or block (one instance per kind, set in di.xml) through the Cms repositories.
 * Revert deletes it while it is exactly as created.
 */
class CmsCreateTarget implements PreparingTargetInterface, RevertibleActionTargetInterface
{
    private const PAGE_ONLY = ['content_heading', 'meta_title', 'meta_keywords', 'meta_description'];

    public function __construct(
        private readonly PageRepositoryInterface $pageRepository,
        private readonly PageInterfaceFactory $pageFactory,
        private readonly BlockRepositoryInterface $blockRepository,
        private readonly BlockInterfaceFactory $blockFactory,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly CatalogScope $scope,
        private readonly PageLayouts $layouts,
        private readonly ThemeCss $themeCss,
        private readonly string $entity = 'page'
    ) {
    }

    public function getType(): string
    {
        return $this->isPage() ? 'cms_page_create' : 'cms_block_create';
    }

    public function requiredPermission(): string
    {
        return $this->isPage() ? 'Magento_Cms::save' : 'Magento_Cms::block';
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
        return [$this->requiredPermission()];
    }

    public function isRevertible(array $payload): bool
    {
        return true;
    }

    public function getRevertAclResourcesFor(array $payload): array
    {
        return [$this->isPage() ? 'Magento_Cms::page_delete' : 'Magento_Cms::block'];
    }

    public function prepare(array $in): array
    {
        $noun = $this->isPage() ? 'page' : 'block';
        $identifier = trim((string)($in['identifier'] ?? ''));
        $title = trim((string)($in['title'] ?? ''));
        if ($identifier === '' || $title === '') {
            throw new LocalizedException(__('identifier and title are required.'));
        }
        if ($this->isPage() && (preg_match('/^[0-9]+$/', $identifier) || !preg_match('/^[a-z0-9][a-z0-9_\/-]+(\.[a-z0-9_-]+)?$/', $identifier))) {
            throw new LocalizedException(__('A page identifier is its URL key: lowercase a-z, 0-9, "-", "_", "/" (at least 2 characters, not only digits), e.g. "summer-sale".'));
        }
        $stores = $this->scope->resolveStoreViews((array)($in['stores'] ?? ['all']));
        $this->assertFree($identifier, $stores);
        $params = ['identifier' => $identifier, 'title' => $title, 'content' => (string)($in['content'] ?? ''),
            'is_active' => (bool)($in['is_active'] ?? true), 'stores' => $stores];
        if ($this->isPage()) {
            foreach (self::PAGE_ONLY as $field) {
                $params[$field] = isset($in[$field]) && $in[$field] !== '' ? (string)$in[$field] : null;
            }
            $params['page_layout'] = isset($in['page_layout']) && $in['page_layout'] !== '' ? $this->layouts->assert((string)$in['page_layout']) : null;
        }
        $warnings = [];
        if ($css = $this->themeCss->warning('content', $params['content'])) {
            $warnings[] = $css;
        }
        if ($risks = HtmlRisk::scan($params['content'])) {
            $warnings[] = sprintf('content adds %s. This runs in the browser of everyone who views it; the approver must check it is intended.', implode(', ', $risks));
        }
        $lines = [
            sprintf('Creates CMS %s "%s" with identifier "%s", %s.', $noun, $title, $identifier, $params['is_active'] ? 'enabled' : 'disabled'),
            'Store views: ' . $this->scope->names($stores, true) . '.',
            sprintf('Content: %d characters of HTML.', mb_strlen($params['content'])),
        ];
        if ($this->isPage()) {
            $lines[] = sprintf('URL: /%s (in the store views above)%s.', $identifier, $params['is_active'] ? '' : ', once enabled');
            $lines[] = $params['page_layout'] !== null
                ? sprintf('Layout: %s.', $params['page_layout'])
                : 'Layout: the store default for CMS pages (give page_layout, e.g. 1column, for a page without sidebar).';
            $set = array_keys(array_filter(array_intersect_key($params, array_flip(self::PAGE_ONLY)), fn($v) => $v !== null));
            if ($set) {
                $lines[] = 'Also sets: ' . implode(', ', $set) . '.';
            }
        } else {
            $lines[] = 'A block shows only where a page, widget or layout places it.';
        }
        $lines[] = sprintf('Revert deletes the %s again while nobody changed it.', $noun);
        return [
            'ref' => mb_substr($identifier, 0, 200),
            'label' => sprintf('Create CMS %s "%s"', $noun, mb_substr($identifier, 0, 200)),
            'payload' => [
                'action' => 'create',
                'params' => $params,
                'what_happens' => $lines,
                'warnings' => $warnings,
                'undo' => sprintf('deletes the %s again if nobody changed it', $noun),
            ],
            'warnings' => $warnings,
        ];
    }

    public function execute(array $payload): mixed
    {
        $p = (array)$payload['params'];
        $this->assertFree((string)$p['identifier'], array_map('intval', (array)$p['stores']));
        $id = $this->scope->run(function () use ($p) {
            $item = $this->isPage() ? $this->pageFactory->create() : $this->blockFactory->create();
            foreach ($p as $field => $value) {
                if ($field === 'stores') {
                    $item->setData('store_id', array_map('intval', $value));
                } elseif ($value !== null) {
                    $item->setData($field, $field === 'is_active' ? (int)$value : $value);
                }
            }
            return (int)($this->isPage() ? $this->pageRepository->save($item) : $this->blockRepository->save($item))->getId();
        });
        return [($this->isPage() ? 'page_id' : 'block_id') => $id, 'snapshot' => $this->snapshot($id)];
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        $noun = $this->isPage() ? 'page' : 'block';
        $id = (int)($result[$noun . '_id'] ?? 0);
        if ($id < 1) {
            throw new LocalizedException(__('The id of the created %1 is not recorded; delete it in admin if needed.', $noun));
        }
        try {
            $now = $this->snapshot($id);
        } catch (LocalizedException) {
            return ['note' => sprintf('CMS %s #%d was already deleted.', $noun, $id)];
        }
        $then = (array)($result['snapshot'] ?? []);
        $changed = [];
        foreach (array_unique(array_merge(array_keys($then), array_keys($now))) as $key) {
            if (($then[$key] ?? null) !== ($now[$key] ?? null)) {
                $changed[] = $key;
            }
        }
        if ($changed) {
            throw new LocalizedException(__('CMS %1 #%2 was changed after it was created (%3). It is kept; delete it in admin if needed.', $noun, $id, implode(', ', $changed)));
        }
        $this->scope->run(fn() => $this->isPage() ? $this->pageRepository->deleteById($id) : $this->blockRepository->deleteById($id));
        return ['note' => sprintf('CMS %s #%d deleted.', $noun, $id)];
    }

    /**
     * Every scalar field of the page or block as stored, without its timestamps (an edit that was reverted again counts as unchanged).
     *
     * @return array<string, ?string>
     */
    public function snapshot(int $id): array
    {
        try {
            $item = $this->isPage() ? $this->pageRepository->getById($id) : $this->blockRepository->getById($id);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No CMS %1 with id %2.', $this->entity, $id));
        }
        $snap = [];
        foreach ($item->getData() as $field => $value) {
            if (is_scalar($value) || $value === null) {
                $snap[$field] = $value === null ? null : (string)$value;
            }
        }
        unset($snap['update_time'], $snap['creation_time'], $snap['_first_store_id'], $snap['store_code']);
        $stores = array_map('intval', (array)$item->getData('store_id'));
        sort($stores);
        $snap['stores'] = implode(',', $stores);
        ksort($snap);
        return $snap;
    }

    /**
     * Magento refuses the same identifier twice in one store view; say so before the approver sees it.
     *
     * @param int[] $stores
     */
    private function assertFree(string $identifier, array $stores): void
    {
        $criteria = $this->searchCriteriaBuilder->addFilter('identifier', $identifier)->create();
        $items = ($this->isPage() ? $this->pageRepository : $this->blockRepository)->getList($criteria)->getItems();
        foreach ($items as $item) {
            $theirs = array_map('intval', (array)$item->getData('store_id'));
            if (!$theirs && method_exists($item, 'getStores')) {
                $theirs = array_map('intval', (array)$item->getStores());
            }
            if (in_array(0, $theirs, true) || in_array(0, $stores, true) || array_intersect($theirs, $stores)) {
                throw new LocalizedException(__('CMS %1 #%2 already uses identifier "%3" in %4.', $this->entity, $item->getId(), $identifier, $this->scope->names($theirs ?: [0], true)));
            }
        }
    }

    private function isPage(): bool
    {
        return $this->entity === 'page';
    }
}
