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
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\PageCache\Model\Cache\Type as FullPageCache;
use Scandiweb\Mcp\Model\Change\AdvisingTargetInterface;
use Scandiweb\Mcp\Model\Change\NotingTargetInterface;

/**
 * CMS blocks have no per-store values (a block is assigned to store views), so store_id is ignored.
 * Layout XML and design fields are deliberately not changeable.
 * Switching a block on cleans the full page cache: pages cached while it was off carry no tag of it, so the block's
 * own cache tags would not refresh them.
 */
class CmsBlockTarget implements AdvisingTargetInterface, NotingTargetInterface
{
    private const FIELDS = ['title' => 'string', 'content' => 'html', 'is_active' => 'bool'];
    private const FPC_ON = 'Enabling the block cleans the whole full page cache when this is approved, so cached pages show it at once (they are rebuilt on their next visit).';
    private const FPC_ON_REVERT = 'Revert (enabling it again) cleans the whole full page cache, so cached pages show it again at once.';

    private ?string $note = null;

    public function __construct(
        private readonly BlockRepositoryInterface $repository,
        private readonly TypeListInterface $cacheTypes
    ) {
    }

    public function getType(): string
    {
        return 'cms_block';
    }

    public function requiredPermission(): string
    {
        return 'Magento_Cms::block';
    }

    public function getFields(): array
    {
        return self::FIELDS;
    }

    public function load(string $ref, ?int $storeId): array
    {
        $item = $this->get($ref);
        $values = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $values[$field] = $field === 'is_active' ? (bool)$item->isActive() : $item->getData($field);
        }
        return ['label' => sprintf('%s (id %d, %s)', $item->getTitle(), $item->getId(), $item->getIdentifier()), 'values' => $values];
    }

    public function advise(string $ref, ?int $storeId, array $before, array $after): array
    {
        if (!array_key_exists('is_active', $after)) {
            return [];
        }
        return [$after['is_active'] ? self::FPC_ON : self::FPC_ON_REVERT];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $this->note = null;
        $item = $this->get($ref);
        $wasActive = (bool)$item->isActive();
        foreach ($values as $field => $value) {
            $item->setData($field, $field === 'is_active' ? (int)$value : $value);
        }
        $this->repository->save($item);
        if (!$wasActive && !empty($values['is_active'])) {
            $this->cacheTypes->cleanType(FullPageCache::TYPE_IDENTIFIER);
            $this->note = 'Block enabled: full page cache cleaned.';
        }
    }

    public function lastNote(): ?string
    {
        return $this->note;
    }

    private function get(string $ref)
    {
        try {
            return $this->repository->getById((int)$ref);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No CMS block with id %1.', $ref));
        }
    }
}
