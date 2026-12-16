<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Scandiweb\Mcp\Model\Change\AdvisingTargetInterface;
use Scandiweb\Mcp\Model\Change\CheckingTargetInterface;
use Scandiweb\Mcp\Model\Change\ValidatingTargetInterface;
use Scandiweb\Mcp\Model\Content\PageLayouts;
use Scandiweb\Mcp\Model\Content\ThemeCss;

/**
 * CMS pages have no per-store values (a page is assigned to store views), so store_id is ignored.
 * Layout XML and design fields are deliberately not changeable.
 */
class CmsPageTarget implements ValidatingTargetInterface, CheckingTargetInterface, AdvisingTargetInterface
{
    public const IDENTIFIER_PATTERN = '/^[a-z0-9][a-z0-9_\/-]+(\.[a-z0-9_-]+)?$/';
    private const FIELDS = ['title' => 'string', 'identifier' => 'string', 'page_layout' => 'text', 'content_heading' => 'text', 'content' => 'html', 'is_active' => 'bool', 'meta_title' => 'text', 'meta_keywords' => 'text', 'meta_description' => 'text'];

    /** The page of the last load(): check() runs right after it in ChangeService::propose(). */
    private int $loadedId = 0;

    public function __construct(
        private readonly PageRepositoryInterface $repository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly PageLayouts $layouts,
        private readonly ThemeCss $themeCss
    ) {
    }

    public function validateValue(string $field, mixed $value): mixed
    {
        if ($field === 'page_layout') {
            return $value === null || $value === '' ? null : $this->layouts->assert((string)$value);
        }
        if ($field !== 'identifier') {
            return $value;
        }
        $value = strtolower(trim((string)$value));
        if (preg_match('/^[0-9]+$/', $value) || !preg_match(self::IDENTIFIER_PATTERN, $value)) {
            throw new LocalizedException(__('A page identifier is its URL key: lowercase a-z, 0-9, "-", "_", "/" (at least 2 characters, not only digits), e.g. "summer-sale".'));
        }
        return $value;
    }

    public function check(array $resulting, array $changed): array
    {
        if (!isset($changed['identifier'])) {
            return [];
        }
        $stores = array_map('intval', (array)$this->get((string)$this->loadedId)->getStores());
        $criteria = $this->searchCriteriaBuilder->addFilter('identifier', $changed['identifier'])->create();
        foreach ($this->repository->getList($criteria)->getItems() as $item) {
            $theirs = array_map('intval', (array)($item->getData('store_id') ?: $item->getStores()));
            if ((int)$item->getId() !== $this->loadedId && (in_array(0, $theirs, true) || in_array(0, $stores, true) || array_intersect($theirs, $stores))) {
                throw new LocalizedException(__('CMS page #%1 already uses identifier "%2" in the same store views.', $item->getId(), $changed['identifier']));
            }
        }
        return [];
    }

    public function advise(string $ref, ?int $storeId, array $before, array $after): array
    {
        $lines = [];
        if (isset($after['content']) && ($css = $this->themeCss->warning('content', (string)$after['content']))) {
            $lines[] = $css;
        }
        if (!isset($after['identifier'])) {
            return $lines;
        }
        return [...$lines, sprintf('The page moves from /%s to /%s. Magento keeps no redirect for CMS pages, so links to /%s (menus, other pages, search engines) stop working.',
            $before['identifier'], $after['identifier'], $before['identifier'])];
    }

    public function getType(): string
    {
        return 'cms_page';
    }

    public function requiredPermission(): string
    {
        return 'Magento_Cms::save';
    }

    public function getFields(): array
    {
        return self::FIELDS;
    }

    public function load(string $ref, ?int $storeId): array
    {
        $item = $this->get($ref);
        $this->loadedId = (int)$item->getId();
        $values = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $values[$field] = $field === 'is_active' ? (bool)$item->isActive() : $item->getData($field);
        }
        return ['label' => sprintf('%s (id %d, %s)', $item->getTitle(), $item->getId(), $item->getIdentifier()), 'values' => $values];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $item = $this->get($ref);
        foreach ($values as $field => $value) {
            $item->setData($field, $field === 'is_active' ? (int)$value : $value);
        }
        $this->repository->save($item);
    }

    private function get(string $ref)
    {
        try {
            return $this->repository->getById((int)$ref);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No CMS page with id %1.', $ref));
        }
    }
}
