<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Catalog;

use Magento\Framework\Indexer\IndexerRegistry;
use Psr\Log\LoggerInterface;

/**
 * With indexers on "Update by Schedule" a saved product shows Out of stock (and its old price) until cron runs.
 * After an approved change the changed products are reindexed at once; indexers on "Update on Save" did it already.
 */
class ProductIndex
{
    public const INDEXERS = ['cataloginventory_stock', 'catalog_product_price'];
    public const CATEGORY_INDEXERS = ['catalog_product_category'];

    public function __construct(
        private readonly IndexerRegistry $indexerRegistry,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param int[] $productIds
     * @param string[] $indexers
     */
    public function refresh(array $productIds, array $indexers = self::INDEXERS): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        if (!$ids) {
            return;
        }
        foreach ($indexers as $code) {
            try {
                $indexer = $this->indexerRegistry->get($code);
                if ($indexer->isScheduled()) {
                    $indexer->reindexList($ids);
                }
            } catch (\Throwable $e) {
                // The change is saved; cron catches the index up.
                $this->logger->warning(sprintf('Scandiweb_Mcp: reindex %s failed: %s', $code, $e->getMessage()));
            }
        }
    }
}
