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

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\Data\BlockInterface;
use Magento\Cms\Api\Data\BlockInterfaceFactory;
use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;

/**
 * MCP tool for native Magento CMS blocks (cms_block).
 *
 * Wraps BlockRepositoryInterface with explicit store-scope support. Because this
 * store runs Hyvä CMS, blocks may have a liveview companion whose published
 * content is what actually renders on the storefront — get() flags this so the
 * model uses the hyva_cms tool for visible edits.
 */
class CmsBlockTool extends AbstractContentTool
{
    public function __construct(
        AclBuilder $aclBuilder,
        Registry $registry,
        ModuleManager $moduleManager,
        ObjectManagerInterface $objectManager,
        private BlockRepositoryInterface $blockRepository,
        private BlockInterfaceFactory $blockFactory,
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
        return (string)__('CMS Block');
    }

    public function getDescription(): string
    {
        return 'Create, read, update and delete native Magento CMS blocks (cms_block). '
            . 'Actions: list | get | create | update | delete. '
            . 'Identify a block by "block_id" or "identifier". '
            . 'Pass editable fields inside "data" (title, identifier, content, is_active). '
            . 'Use "store_id" (array; [0] = All Store Views) to scope the block. '
            . 'IMPORTANT: on Hyvä stores a block may have liveview enabled — the storefront then renders the '
            . 'Hyvä published content and NOT this "content" field. The get response flags this; '
            . 'use scandiweb_mcpcontent_hyvacms to change what visitors actually see.';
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
                'block_id' => [
                    'type'        => 'integer',
                    'description' => 'Block ID for get/update/delete.',
                ],
                'identifier' => [
                    'type'        => 'string',
                    'description' => 'Block identifier. Used to look up a block, or as a list filter.',
                ],
                'is_active' => [
                    'type'        => 'boolean',
                    'description' => 'For list: filter by status. For create/update: may also be set inside "data".',
                ],
                'store_id' => [
                    'type'        => 'array',
                    'items'       => ['type' => 'integer'],
                    'description' => 'Store-view IDs the block belongs to. [0] = All Store Views. Applied on create/update.',
                ],
                'data' => [
                    'type'        => 'object',
                    'description' => 'Editable field map for create/update. Allowed keys: title, identifier, content, is_active.',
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
                'list'   => $this->listBlocks($arguments),
                'get'    => $this->getBlock($arguments),
                'create' => $this->saveBlock($arguments, true),
                'update' => $this->saveBlock($arguments, false),
                'delete' => $this->deleteBlock($arguments),
                default  => $this->error(sprintf('Unknown action "%s".', $action)),
            };
        } catch (NoSuchEntityException $e) {
            return $this->error($e->getMessage());
        } catch (\Throwable $e) {
            return $this->error('CMS block operation failed: ' . $e->getMessage());
        }
    }

    private function listBlocks(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Cms::block')) {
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

        $result = $this->blockRepository->getList($this->searchCriteriaBuilder->create());

        $items = [];
        foreach ($result->getItems() as $block) {
            $items[] = [
                'block_id'   => (int)$block->getId(),
                'identifier' => $block->getIdentifier(),
                'title'      => $block->getTitle(),
                'is_active'  => (bool)$block->isActive(),
                'stores'     => $this->getStoreIds($block),
            ];
        }

        return $this->success([
            'total_count'  => $result->getTotalCount(),
            'page_size'    => $pageSize,
            'current_page' => $currentPage,
            'items'        => $items,
        ]);
    }

    private function getBlock(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Cms::block')) {
            return $deny;
        }

        $block = $this->resolveBlock($arguments);
        if ($block === null) {
            return $this->error('Provide "block_id" or "identifier" to load a block.');
        }

        $data = $this->blockToArray($block);
        $hyva = $this->getHyvaLiveviewStatus('block', (int)$block->getId());
        if ($hyva !== null) {
            $data['hyva_liveview'] = $hyva;
        }

        return $this->success($data);
    }

    private function saveBlock(array $arguments, bool $isCreate): array
    {
        if ($deny = $this->requireAnyResource('Magento_Cms::save')) {
            return $deny;
        }

        $data = $arguments['data'] ?? [];
        if (!is_array($data)) {
            return $this->error('"data" must be an object of block fields.');
        }

        if ($isCreate) {
            $block = $this->blockFactory->create();
            if (empty($data['identifier']) && empty($arguments['identifier'])) {
                return $this->error('"identifier" is required to create a block.');
            }
            if (empty($data['title'])) {
                return $this->error('"title" is required to create a block.');
            }
        } else {
            $block = $this->resolveBlock($arguments);
            if ($block === null) {
                return $this->error('Provide "block_id" or "identifier" to update a block.');
            }
        }

        if (!empty($arguments['identifier']) && !isset($data['identifier'])) {
            $data['identifier'] = $arguments['identifier'];
        }

        foreach (['identifier', 'title', 'content'] as $field) {
            if (array_key_exists($field, $data)) {
                $block->setData($field, $data[$field]);
            }
        }

        if (array_key_exists('is_active', $data)) {
            $block->setData('is_active', $data['is_active'] ? 1 : 0);
        } elseif (array_key_exists('is_active', $arguments)) {
            $block->setData('is_active', $arguments['is_active'] ? 1 : 0);
        }

        if (isset($arguments['store_id']) && is_array($arguments['store_id'])) {
            $stores = array_map('intval', $arguments['store_id']);
            $block->setData('store_id', $stores);
            $block->setData('stores', $stores);
        } elseif ($isCreate) {
            $block->setData('store_id', [0]);
            $block->setData('stores', [0]);
        }

        $saved = $this->runSecure(fn() => $this->blockRepository->save($block));

        $result = array_merge(
            ['message' => $isCreate ? 'Block created.' : 'Block updated.'],
            $this->blockToArray($saved)
        );

        $hyva = $this->getHyvaLiveviewStatus('block', (int)$saved->getId());
        if ($hyva !== null && ($hyva['liveview_enabled'] ?? false)) {
            $result['hyva_liveview'] = $hyva;
        }

        return $this->success($result);
    }

    private function deleteBlock(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Cms::block')) {
            return $deny;
        }

        $block = $this->resolveBlock($arguments);
        if ($block === null) {
            return $this->error('Provide "block_id" or "identifier" to delete a block.');
        }

        $id = (int)$block->getId();
        $this->runSecure(fn() => $this->blockRepository->delete($block));

        return $this->success(['message' => 'Block deleted.', 'block_id' => $id]);
    }

    private function resolveBlock(array $arguments): ?BlockInterface
    {
        if (!empty($arguments['block_id'])) {
            return $this->blockRepository->getById((int)$arguments['block_id']);
        }

        if (!empty($arguments['identifier'])) {
            $this->searchCriteriaBuilder->addFilter('identifier', $arguments['identifier']);
            $result = $this->blockRepository->getList($this->searchCriteriaBuilder->create());
            $items  = $result->getItems();
            $block  = reset($items);

            return $block ?: null;
        }

        return null;
    }

    /**
     * @return array<string,mixed>
     */
    private function blockToArray(BlockInterface $block): array
    {
        return [
            'block_id'      => (int)$block->getId(),
            'identifier'    => $block->getIdentifier(),
            'title'         => $block->getTitle(),
            'content'       => $block->getContent(),
            'is_active'     => (bool)$block->isActive(),
            'stores'        => $this->getStoreIds($block),
            'creation_time' => $block->getCreationTime(),
            'update_time'   => $block->getUpdateTime(),
        ];
    }

    /**
     * @return int[]
     */
    private function getStoreIds(BlockInterface $block): array
    {
        $stores = method_exists($block, 'getStores') ? $block->getStores() : $block->getData('store_id');

        return array_map('intval', (array)($stores ?? []));
    }
}
