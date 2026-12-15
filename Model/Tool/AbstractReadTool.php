<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Tool;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SortOrderBuilder;
use Scandiweb\Mcp\Api\ConnectorToolInterface;

abstract class AbstractReadTool implements ConnectorToolInterface
{
    protected const MAX_PAGE_SIZE = 50;

    public function __construct(
        protected readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        protected readonly SortOrderBuilder $sortOrderBuilder
    ) {
    }

    public function isWrite(): bool
    {
        return false;
    }

    protected static function pagingSchema(): array
    {
        return [
            'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000000, 'description' => 'Page number, default 1. Prefer filters over deep paging.'],
            'page_size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PAGE_SIZE, 'description' => 'Results per page, default 20, max 50.'],
        ];
    }

    /**
     * @param array<int, array{0: string, 1: mixed, 2: string}> $filters [field, value, condition]
     */
    protected function criteria(array $filters, array $arguments, string $sortField, string $direction = 'DESC'): SearchCriteriaInterface
    {
        foreach ($filters as [$field, $value, $condition]) {
            $this->searchCriteriaBuilder->addFilter($field, $value, $condition);
        }
        return $this->searchCriteriaBuilder
            ->setCurrentPage((int)($arguments['page'] ?? 1))
            ->setPageSize(min(self::MAX_PAGE_SIZE, (int)($arguments['page_size'] ?? 20)))
            ->addSortOrder($this->sortOrderBuilder->setField($sortField)->setDirection($direction)->create())
            ->create();
    }

    protected function paged(array $items, int $total, array $arguments): array
    {
        $page = (int)($arguments['page'] ?? 1);
        $size = min(self::MAX_PAGE_SIZE, (int)($arguments['page_size'] ?? 20));
        return [
            'items' => $items,
            'total_count' => $total,
            'page' => $page,
            'page_size' => $size,
            'has_more' => $page * $size < $total,
        ];
    }

    protected static function like(string $value): string
    {
        return '%' . addcslashes($value, '%_\\') . '%';
    }

    protected static function plain(?string $html, int $max = 2000): ?string
    {
        if ($html === null) {
            return null;
        }
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))) ?? '');
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . '…' : $text;
    }
}
