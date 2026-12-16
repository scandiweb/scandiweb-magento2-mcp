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
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Change\AdvisingTargetInterface;
use Scandiweb\Mcp\Model\Change\NotingTargetInterface;
use Scandiweb\Mcp\Model\Content\CmsBlockUsage;
use Scandiweb\Mcp\Model\Content\ThemeCss;

/**
 * CMS blocks have no per-store values (a block is assigned to store views), so store_id is ignored.
 * Layout XML and design fields are deliberately not changeable. Switching a block on refreshes the cached pages that
 * show it (CmsBlockUsage): core's own purge misses pages cached while it was off.
 */
class CmsBlockTarget implements AdvisingTargetInterface, NotingTargetInterface
{
    private const FIELDS = ['title' => 'string', 'content' => 'html', 'is_active' => 'bool'];
    private const FPC_ON = 'Where this block shows cannot be traced (a widget instance, layout XML or a template may place it), so enabling it cleans the whole full page cache; the storefront is slower for a while.';
    private const FPC_ON_REVERT = 'Revert (enabling it again) cleans the whole full page cache, because where this block shows cannot be traced.';

    private ?string $note = null;

    public function __construct(
        private readonly BlockRepositoryInterface $repository,
        private readonly CmsBlockUsage $usage,
        private readonly LoggerInterface $logger,
        private readonly ThemeCss $themeCss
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
        $this->note = null;
        $item = $this->get($ref);
        $wasActive = (bool)$item->isActive();
        foreach ($values as $field => $value) {
            $item->setData($field, $field === 'is_active' ? (int)$value : $value);
        }
        $this->repository->save($item);
        try {
            if (!$wasActive && $item->isActive()) {
                $this->note = $this->usage->refreshAfterEnable((int)$item->getId(), (string)$item->getIdentifier())
                    ? 'Block enabled: full page cache cleaned.'
                    : 'Block enabled: cached pages that show it were refreshed.';
            } elseif (array_key_exists('content', $values) || array_key_exists('is_active', $values)) {
                $this->usage->refreshMenus((int)$item->getId(), (string)$item->getIdentifier());
            }
        } catch (\Throwable $e) {
            // The block is saved: a failed cache refresh must not report the change as not applied.
            $this->note = 'The block is saved, but refreshing the cache failed; clean the full page cache by hand.';
            $this->logger->error('MCP: cache refresh after CMS block save failed: ' . $e->getMessage(), ['exception' => $e]);
        }
    }

    public function lastNote(): ?string
    {
        return $this->note;
    }

    public function advise(string $ref, ?int $storeId, array $before, array $after): array
    {
        $lines = [];
        if (isset($after['content']) && ($css = $this->themeCss->warning('content', (string)$after['content']))) {
            $lines[] = $css;
        }
        if (!array_key_exists('is_active', $after)) {
            return $lines;
        }
        $item = $this->get($ref);
        if (!$this->usage->find((int)$item->getId(), (string)$item->getIdentifier())['untraced']) {
            return $lines;
        }
        $lines[] = $after['is_active'] ? self::FPC_ON : self::FPC_ON_REVERT;
        return $lines;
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
