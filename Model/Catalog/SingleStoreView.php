<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Catalog;

use Magento\Store\Model\StoreManagerInterface;

/**
 * With one store view Magento saves catalog values for All Store Views whatever store is given
 * (Catalog AbstractResource::_saveAttributeValue, hasSingleStore), so a store-view proposal is turned into an
 * All Store Views one and says so, instead of showing a store-view diff that would really change every view.
 */
class SingleStoreView
{
    public function __construct(private readonly StoreManagerInterface $storeManager)
    {
    }

    public function applies(?int $storeId): bool
    {
        return $storeId > 0 && $this->storeManager->hasSingleStore();
    }

    /** @return array{0: ?int, 1: ?string} store id to use, warning */
    public function resolve(?int $storeId): array
    {
        if (!$this->applies($storeId)) {
            return [$storeId, null];
        }
        return [null, self::warning($storeId)];
    }

    public static function warning(int $storeId): string
    {
        return sprintf('This store has only one store view, so Magento saves catalog values for All Store Views (a store-view value would '
            . 'overwrite All Store Views anyway). store_id %d was proposed as All Store Views.', $storeId);
    }
}
