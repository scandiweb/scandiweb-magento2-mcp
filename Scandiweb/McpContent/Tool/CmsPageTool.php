<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_McpContent
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\McpContent\Tool;

use Magento\Cms\Api\Data\PageInterface;
use Magento\Cms\Api\Data\PageInterfaceFactory;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;

/**
 * MCP tool for native Magento CMS pages (cms_page).
 *
 * Wraps PageRepositoryInterface and adds the one thing the generic REST path
 * cannot do reliably: explicit per-store-view scoping (PageInterface omits
 * store_id from its DTO, so REST saves default to "All Store Views"). Here the
 * concrete model's `store_id` data is set directly, mirroring the admin form.
 */
class CmsPageTool extends AbstractContentTool
{
    private const FIELDS = [
        'identifier', 'title', 'page_layout', 'meta_title', 'meta_keywords',
        'meta_description', 'content_heading', 'content', 'sort_order',
        'layout_update_xml', 'custom_theme', 'custom_root_template',
        'custom_layout_update_xml', 'custom_theme_from', 'custom_theme_to',
    ];

    public function __construct(
        AclBuilder $aclBuilder,
        Registry $registry,
        ModuleManager $moduleManager,
        ObjectManagerInterface $objectManager,
        private PageRepositoryInterface $pageRepository,
        private PageInterfaceFactory $pageFactory,
        private SearchCriteriaBuilder $searchCriteriaBuilder
    ) {
        parent::__construct(
            $aclBuilder,
            $registry,
            $moduleManager,
            $objectManager
        );
    }

    public function getTitle(): string
    {
        return (string)__('CMS Page');
    }

    public function getDescription(): string
    {
        return 'Create, read, update and delete native Magento CMS pages (cms_page). '
            . 'Actions: list | get | create | update | delete. '
            . 'Identify a page by "page_id" or by "identifier" (URL key). '
            . 'Pass editable fields inside "data" (title, identifier, content, content_heading, '
            . 'page_layout, meta_title, meta_keywords, meta_description, sort_order, layout_update_xml, is_active). '
            . 'Use "store_id" (array of store-view IDs; [0] = All Store Views) to scope the page — '
            . 'this is the reliable store-scoping the generic REST API lacks. '
            . 'NOTE: if a page has Hyvä liveview enabled, the storefront renders Hyvä content, not the '
            . 'native "content" field — the get response flags this; use scandiweb_mcpcontent_hyvacms to edit what visitors see.';
    }

    public function getInputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'action' => [
                    'type'        => 'string',
                    'enum'        => ['list', 'get', 'create', 'update', 'delete'],
                    'description' => 'Operation to perform.',
                    'default'     => 'list',
                ],
                'page_id' => [
                    'type'        => 'integer',
                    'description' => 'Page ID for get/update/delete.',
                ],
                'identifier' => [
                    'type'        => 'string',
                    'description' => 'Page identifier (URL key). Used to look up a page for get/update/delete, or as a list filter.',
                ],
                'is_active' => [
                    'type'        => 'boolean',
                    'description' => 'For list: filter by status. For create/update: may also be set inside "data".',
                ],
                'store_id' => [
                    'type'        => 'array',
                    'items'       => ['type' => 'integer'],
                    'description' => 'Store-view IDs the page belongs to. [0] = All Store Views. Applied on create/update.',
                ],
                'data' => [
                    'type'        => 'object',
                    'description' => 'Editable field map for create/update. Allowed keys: '
                        . implode(', ', self::FIELDS) . ', is_active.',
                ],
                'page_size' => [
                    'type'        => 'integer',
                    'description' => 'List page size (default 20).',
                ],
                'current_page' => [
                    'type'        => 'integer',
                    'description' => 'List page number (default 1).',
                ],
            ],
            'required' => [],
        ];
    }

    public function execute(array $arguments): array
    {
        $action = $arguments['action'] ?? 'list';

        try {
            return match ($action) {
                'list'   => $this->listPages($arguments),
                'get'    => $this->getPage($arguments),
                'create' => $this->savePage($arguments, true),
                'update' => $this->savePage($arguments, false),
                'delete' => $this->deletePage($arguments),
                default  => $this->error(sprintf('Unknown action "%s".', $action)),
            };
        } catch (NoSuchEntityException $e) {
            return $this->error($e->getMessage());
        } catch (\Throwable $e) {
            return $this->error('CMS page operation failed: ' . $e->getMessage());
        }
    }

    private function listPages(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Cms::page')) {
            return $deny;
        }

        $pageSize    = max(1, (int)($arguments['page_size'] ?? 20));
        $currentPage = max(1, (int)($arguments['current_page'] ?? 1));

        $this->searchCriteriaBuilder->setPageSize($pageSize);
        $this->searchCriteriaBuilder->setCurrentPage($currentPage);

        if (!empty($arguments['identifier'])) {
            $this->searchCriteriaBuilder->addFilter('identifier', '%' . $arguments['identifier'] . '%', 'like');
        }
        if (array_key_exists('is_active', $arguments) && $arguments['is_active'] !== null) {
            $this->searchCriteriaBuilder->addFilter('is_active', $arguments['is_active'] ? 1 : 0);
        }

        $result = $this->pageRepository->getList($this->searchCriteriaBuilder->create());

        $items = [];
        foreach ($result->getItems() as $page) {
            $items[] = [
                'page_id'    => (int)$page->getId(),
                'identifier' => $page->getIdentifier(),
                'title'      => $page->getTitle(),
                'is_active'  => (bool)$page->isActive(),
                'stores'     => $this->getStoreIds($page),
            ];
        }

        return $this->success([
            'total_count'  => $result->getTotalCount(),
            'page_size'    => $pageSize,
            'current_page' => $currentPage,
            'items'        => $items,
        ]);
    }

    private function getPage(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Cms::page')) {
            return $deny;
        }

        $page = $this->resolvePage($arguments);
        if ($page === null) {
            return $this->error('Provide "page_id" or "identifier" to load a page.');
        }

        $data = $this->pageToArray($page);
        $hyva = $this->getHyvaLiveviewStatus('page', (int)$page->getId());
        if ($hyva !== null) {
            $data['hyva_liveview'] = $hyva;
        }

        return $this->success($data);
    }

    private function savePage(array $arguments, bool $isCreate): array
    {
        if ($deny = $this->requireAnyResource('Magento_Cms::save')) {
            return $deny;
        }

        $data = $arguments['data'] ?? [];
        if (!is_array($data)) {
            return $this->error('"data" must be an object of page fields.');
        }

        if ($isCreate) {
            $page = $this->pageFactory->create();
            if (empty($data['identifier']) && empty($arguments['identifier'])) {
                return $this->error('"identifier" is required to create a page.');
            }
            if (empty($data['title'])) {
                return $this->error('"title" is required to create a page.');
            }
        } else {
            $page = $this->resolvePage($arguments);
            if ($page === null) {
                return $this->error('Provide "page_id" or "identifier" to update a page.');
            }
        }

        if (!empty($arguments['identifier']) && !isset($data['identifier'])) {
            $data['identifier'] = $arguments['identifier'];
        }

        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $page->setData($field, $data[$field]);
            }
        }

        if (array_key_exists('is_active', $data)) {
            $page->setData('is_active', $data['is_active'] ? 1 : 0);
        } elseif (array_key_exists('is_active', $arguments)) {
            $page->setData('is_active', $arguments['is_active'] ? 1 : 0);
        }

        // Store-scope fix: set the concrete model's store_id data directly.
        if (isset($arguments['store_id']) && is_array($arguments['store_id'])) {
            $stores = array_map('intval', $arguments['store_id']);
            $page->setData('store_id', $stores);
            $page->setData('stores', $stores);
        } elseif ($isCreate) {
            $page->setData('store_id', [0]);
            $page->setData('stores', [0]);
        }

        $saved = $this->runSecure(fn() => $this->pageRepository->save($page));

        return $this->success(array_merge(
            ['message' => $isCreate ? 'Page created.' : 'Page updated.'],
            $this->pageToArray($saved)
        ));
    }

    private function deletePage(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Cms::page_delete')) {
            return $deny;
        }

        $page = $this->resolvePage($arguments);
        if ($page === null) {
            return $this->error('Provide "page_id" or "identifier" to delete a page.');
        }

        $id = (int)$page->getId();
        $this->runSecure(fn() => $this->pageRepository->delete($page));

        return $this->success(['message' => 'Page deleted.', 'page_id' => $id]);
    }

    private function resolvePage(array $arguments): ?PageInterface
    {
        if (!empty($arguments['page_id'])) {
            return $this->pageRepository->getById((int)$arguments['page_id']);
        }

        if (!empty($arguments['identifier'])) {
            $this->searchCriteriaBuilder->addFilter('identifier', $arguments['identifier']);
            $result = $this->pageRepository->getList($this->searchCriteriaBuilder->create());
            $items  = $result->getItems();
            $page   = reset($items);

            return $page ?: null;
        }

        return null;
    }

    /**
     * @return array<string,mixed>
     */
    private function pageToArray(PageInterface $page): array
    {
        return [
            'page_id'          => (int)$page->getId(),
            'identifier'       => $page->getIdentifier(),
            'title'            => $page->getTitle(),
            'page_layout'      => $page->getPageLayout(),
            'meta_title'       => $page->getMetaTitle(),
            'meta_keywords'    => $page->getMetaKeywords(),
            'meta_description' => $page->getMetaDescription(),
            'content_heading'  => $page->getContentHeading(),
            'content'          => $page->getContent(),
            'sort_order'       => $page->getSortOrder(),
            'is_active'        => (bool)$page->isActive(),
            'stores'           => $this->getStoreIds($page),
            'creation_time'    => $page->getCreationTime(),
            'update_time'      => $page->getUpdateTime(),
        ];
    }

    /**
     * @return int[]
     */
    private function getStoreIds(PageInterface $page): array
    {
        $stores = method_exists($page, 'getStores') ? $page->getStores() : $page->getData('store_id');

        return array_map('intval', (array)($stores ?? []));
    }
}
