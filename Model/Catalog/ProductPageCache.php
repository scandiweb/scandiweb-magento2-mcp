<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Catalog;

use Magento\Catalog\Model\Product;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Indexer\CacheContextFactory;

/**
 * Purges the cached pages of products written through Product\Action::updateAttributes. Magento does that only in
 * a plugin registered for the admin area; an approval in chat runs in the REST area, where pages would stay stale.
 */
class ProductPageCache
{
    public function __construct(
        private readonly CacheContextFactory $cacheContextFactory,
        private readonly EventManager $eventManager
    ) {
    }

    /**
     * @param int[] $productIds
     */
    public function clean(array $productIds): void
    {
        if (!$productIds) {
            return;
        }
        $context = $this->cacheContextFactory->create();
        $context->registerEntities(Product::CACHE_TAG, array_values(array_unique(array_map('intval', $productIds))));
        $this->eventManager->dispatch('clean_cache_by_tags', ['object' => $context]);
    }
}
