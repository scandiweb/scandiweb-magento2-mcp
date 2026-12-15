<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Catalog;

use Magento\Catalog\Api\ProductTypeListInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;

class ProductStats implements RoleScopedToolInterface
{
    private const VISIBILITY = [
        Visibility::VISIBILITY_NOT_VISIBLE => 'not_visible_individually',
        Visibility::VISIBILITY_IN_CATALOG => 'catalog',
        Visibility::VISIBILITY_IN_SEARCH => 'search',
        Visibility::VISIBILITY_BOTH => 'catalog_and_search',
    ];

    public function __construct(
        private readonly CollectionFactory $collectionFactory,
        private readonly ProductTypeListInterface $productTypeList,
        private readonly AdminScope $adminScope
    ) {
    }

    public function toolName(): string
    {
        return 'catalog_product_stats';
    }

    public function toolTitle(): string
    {
        return 'Product counts';
    }

    public function aiGuidance(): string
    {
        return 'Counts products in one call: total, by status (enabled/disabled), by product type and by visibility. '
            . 'Optional filters narrow every count (e.g. only disabled, only configurable, name or SKU fragment, updated after a date). '
            . 'Use this for "how many" questions instead of paging through catalog_product_search.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'status' => ['type' => 'string', 'enum' => ['enabled', 'disabled']],
                'type_id' => ['type' => 'string', 'maxLength' => 32],
                'name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Part of the product name.'],
                'sku' => ['type' => 'string', 'maxLength' => 64, 'description' => 'Part of the SKU.'],
                'updated_after' => ['type' => 'string', 'maxLength' => 19, 'format' => 'datetime', 'description' => 'YYYY-MM-DD'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Catalog::products';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $byStatus = [];
        foreach (['enabled' => Status::STATUS_ENABLED, 'disabled' => Status::STATUS_DISABLED] as $label => $value) {
            $byStatus[$label] = isset($arguments['status']) && $arguments['status'] !== $label
                ? 0
                : $this->count($arguments, fn(Collection $c) => $c->addAttributeToFilter('status', $value));
        }
        $byType = [];
        foreach ($this->productTypeList->getProductTypes() as $type) {
            $code = $type->getName();
            if (isset($arguments['type_id']) && $arguments['type_id'] !== $code) {
                continue;
            }
            $n = $this->count($arguments, fn(Collection $c) => $c->addFieldToFilter('type_id', $code));
            if ($n > 0) {
                $byType[$code] = $n;
            }
        }
        $byVisibility = [];
        foreach (self::VISIBILITY as $value => $label) {
            $byVisibility[$label] = $this->count($arguments, fn(Collection $c) => $c->addAttributeToFilter('visibility', $value));
        }

        return ToolOutcome::ok([
            'filters' => $arguments ?: new \stdClass(),
            'total' => $this->count($arguments),
            'by_status' => $byStatus,
            'by_type' => $byType,
            'by_visibility' => $byVisibility,
        ]);
    }

    private function count(array $arguments, ?callable $extra = null): int
    {
        $collection = $this->collectionFactory->create();
        $scope = $this->adminScope->current();
        if ($scope->isRestricted()) {
            $collection->addWebsiteFilter($scope->websiteFilter());
        }
        if (isset($arguments['status'])) {
            $collection->addAttributeToFilter('status', $arguments['status'] === 'enabled' ? Status::STATUS_ENABLED : Status::STATUS_DISABLED);
        }
        if (!empty($arguments['type_id'])) {
            $collection->addFieldToFilter('type_id', $arguments['type_id']);
        }
        if (!empty($arguments['name'])) {
            $collection->addAttributeToFilter('name', ['like' => '%' . addcslashes($arguments['name'], '%_\\') . '%']);
        }
        if (!empty($arguments['sku'])) {
            $collection->addFieldToFilter('sku', ['like' => '%' . addcslashes($arguments['sku'], '%_\\') . '%']);
        }
        if (!empty($arguments['updated_after'])) {
            $collection->addFieldToFilter('updated_at', ['gteq' => $arguments['updated_after']]);
        }
        if ($extra) {
            $extra($collection);
        }
        return (int)$collection->getSize();
    }
}
