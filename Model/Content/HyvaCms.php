<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Content;

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\ObjectManagerInterface;
use Scandiweb\Mcp\Model\Compat\Environment;

/**
 * Hyvä CMS (Hyva_CmsMagento) liveview companions of CMS pages and blocks. Optional module: its classes are resolved
 * at runtime only after the module check, never as constructor types, so setup:di:compile passes without it.
 * Built from the Hyvä CMS source (hyva-themes/commerce-module-cms, Api/PageRepositoryInterface and BlockRepositoryInterface);
 * not tested on a live store.
 */
class HyvaCms
{
    public const MODULE = 'Hyva_CmsMagento';
    private const REPOSITORIES = [
        'page' => 'Hyva\CmsMagento\Api\PageRepositoryInterface',
        'block' => 'Hyva\CmsMagento\Api\BlockRepositoryInterface',
    ];

    public function __construct(
        private readonly Environment $environment,
        private readonly ObjectManagerInterface $objectManager,
        private readonly PageRepositoryInterface $pageRepository,
        private readonly BlockRepositoryInterface $blockRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->environment->has(Environment::HYVA_CMS);
    }

    public function unavailableReason(): string
    {
        return $this->environment->missingFeatureReason(Environment::HYVA_CMS);
    }

    public static function acl(string $type): string
    {
        return $type === 'page' ? 'Magento_Cms::save' : 'Magento_Cms::block';
    }

    /**
     * @return array{id: int, identifier: string, title: string}
     */
    public function native(string $type, ?int $id, ?string $identifier): array
    {
        $repository = $type === 'page' ? $this->pageRepository : $this->blockRepository;
        try {
            if ($id) {
                $item = $repository->getById($id);
            } else {
                $items = $repository->getList($this->searchCriteriaBuilder->addFilter('identifier', (string)$identifier)->create())->getItems();
                $item = reset($items) ?: throw new NoSuchEntityException();
            }
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No CMS %1 %2.', $type, $id ? '#' . $id : '"' . $identifier . '"'));
        }
        return ['id' => (int)$item->getId(), 'identifier' => (string)$item->getIdentifier(), 'title' => (string)$item->getTitle()];
    }

    /**
     * @return object|null Hyva\CmsMagento\Api\Data\PageInterface or BlockInterface
     */
    public function companion(string $type, int $cmsId): ?object
    {
        $repository = $this->repository($type);
        return $type === 'page' ? $repository->getByCmsPageId($cmsId) : $repository->getByCmsBlockId($cmsId);
    }

    public function save(string $type, object $companion): void
    {
        $this->repository($type)->save($companion);
    }

    public static function decode(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }
        $tree = json_decode($json, true);
        return is_array($tree) ? $tree : null;
    }

    /**
     * The same encoding as Magento's Json serializer, which Hyvä uses.
     */
    public static function encode(array $tree): string
    {
        return (string)json_encode($tree);
    }

    private function repository(string $type): object
    {
        if (!$this->isAvailable()) {
            throw new LocalizedException(__($this->unavailableReason()));
        }
        return $this->objectManager->get(self::REPOSITORIES[$type]);
    }
}
