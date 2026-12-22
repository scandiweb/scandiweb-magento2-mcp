<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Catalog;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;

/**
 * Product reviews. Magento_Review can be switched off, so its classes are created by name only when it is on.
 */
class Reviews
{
    public const ACL = 'Magento_Review::reviews_all';
    public const STATUSES = ['approved' => 1, 'pending' => 2, 'not_approved' => 3];
    public const MISSING = 'Not supported in this store: needs Magento_Review.';

    public function __construct(
        private readonly ObjectManagerInterface $objectManager,
        private readonly ModuleManager $modules
    ) {
    }

    public function available(): bool
    {
        return $this->modules->isEnabled('Magento_Review');
    }

    public function get(int $id): object
    {
        $review = $this->objectManager->create(\Magento\Review\Model\Review::class)->load($id);
        if (!$review->getId() || (int)$review->getEntityId() !== (int)$review->getEntityIdByCode('product')) {
            throw new LocalizedException(__('No product review with id %1.', $id));
        }
        return $review;
    }

    /** @return array{total: int, reviews: object[]} */
    public function find(?string $status, ?int $productId, int $limit): array
    {
        $collection = $this->objectManager->create(\Magento\Review\Model\ResourceModel\Review\Collection::class);
        $collection->addFieldToFilter('main_table.entity_id', 1);
        if ($status !== null) {
            $collection->addFieldToFilter('main_table.status_id', self::STATUSES[$status]);
        }
        if ($productId !== null) {
            $collection->addFieldToFilter('main_table.entity_pk_value', $productId);
        }
        $collection->setOrder('main_table.created_at', 'DESC')->setPageSize($limit)->setCurPage(1);
        return ['total' => $collection->getSize(), 'reviews' => $collection->getItems()];
    }

    public static function statusName(int $id): string
    {
        return (string)(array_search($id, self::STATUSES, true) ?: $id);
    }
}
