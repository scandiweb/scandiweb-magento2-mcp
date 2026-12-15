<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Cms;

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrderBuilder;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Tool\AbstractReadTool;

class BlockList extends AbstractReadTool implements RoleScopedToolInterface
{
    public function __construct(
        SearchCriteriaBuilder $searchCriteriaBuilder,
        SortOrderBuilder $sortOrderBuilder,
        private readonly BlockRepositoryInterface $repository,
        private readonly AdminScope $adminScope
    ) {
        parent::__construct($searchCriteriaBuilder, $sortOrderBuilder);
    }

    public function toolName(): string
    {
        return 'cms_block_list';
    }

    public function toolTitle(): string
    {
        return 'List CMS blocks';
    }

    public function aiGuidance(): string
    {
        return 'List CMS blocks (id, identifier, title, active flag, last update), optionally filtered by title fragment or active flag. Use cms_block_get for the content.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Part of the title.'],
                'is_active' => ['type' => 'boolean'],
            ] + self::pagingSchema(),
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Cms::block';
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $filters = [];
        if (!empty($arguments['title'])) {
            $filters[] = ['title', self::like($arguments['title']), 'like'];
        }
        if (isset($arguments['is_active'])) {
            $filters[] = ['is_active', (int)$arguments['is_active'], 'eq'];
        }
        $scope = $this->adminScope->current();
        if ($scope->isRestricted()) {
            $filters[] = ['store_id', array_merge([0], $scope->storeFilter()), 'in'];
        }
        $result = $this->repository->getList($this->criteria($filters, $arguments, 'update_time'));
        $items = [];
        foreach ($result->getItems() as $item) {
            $items[] = [
                'id' => (int)$item->getId(),
                'identifier' => $item->getIdentifier(),
                'title' => $item->getTitle(),
                'is_active' => (bool)$item->isActive(),
                'updated_at' => $item->getUpdateTime(),
            ];
        }
        return ToolOutcome::ok($this->paged($items, (int)$result->getTotalCount(), $arguments));
    }
}
