<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Change\AdvisingTargetInterface;
use Scandiweb\Mcp\Model\Content\CmsBlockUsage;

/**
 * CMS blocks have no per-store values (a block is assigned to store views), so store_id is ignored.
 * Layout XML and design fields are deliberately not changeable. Switching a block on refreshes the cached pages that
 * show it (CmsBlockUsage): core's own purge misses pages cached while it was off.
 */
class CmsBlockTarget implements AdvisingTargetInterface
{
    private const FIELDS = ['title' => 'string', 'content' => 'html', 'is_active' => 'bool'];

    public function __construct(
        private readonly BlockRepositoryInterface $repository,
        private readonly CmsBlockUsage $usage,
        private readonly LoggerInterface $logger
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

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $item = $this->get($ref);
        $wasActive = (bool)$item->isActive();
        foreach ($values as $field => $value) {
            $item->setData($field, $field === 'is_active' ? (int)$value : $value);
        }
        $this->repository->save($item);
        try {
            if (!$wasActive && $item->isActive()) {
                $this->usage->refreshAfterEnable((int)$item->getId(), (string)$item->getIdentifier());
            } elseif (array_key_exists('content', $values) || array_key_exists('is_active', $values)) {
                $this->usage->refreshMenus((int)$item->getId(), (string)$item->getIdentifier());
            }
        } catch (\Throwable $e) {
            // The block is saved: a failed cache refresh must not report the change as not applied.
            $this->logger->error('MCP: cache refresh after CMS block save failed: ' . $e->getMessage(), ['exception' => $e]);
        }
    }

    public function advise(string $ref, ?int $storeId, array $before, array $after): array
    {
        if (empty($after['is_active'])) {
            return [];
        }
        $item = $this->get($ref);
        if (!$this->usage->find((int)$item->getId(), (string)$item->getIdentifier())['untraced']) {
            return [];
        }
        return ['A widget instance places this block, or no page, block or category content shows it (layout XML or a template may), '
            . 'so switching it on also cleans the whole full page cache; the storefront is slower for a while.'];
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
