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
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Store scope for catalog/CMS writes. Product and category repositories write EAV values in the *current* store;
 * an approval in chat runs in the REST area, whose current store is the default store view, so every write is
 * wrapped in run() with the intended store (0 = all store views, as in the admin).
 */
class CatalogScope
{
    public function __construct(private readonly StoreManagerInterface $storeManager)
    {
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function run(callable $fn, int $storeId = 0): mixed
    {
        $previous = $this->storeManager->getStore()->getCode();
        $this->storeManager->setCurrentStore($storeId === 0 ? Store::ADMIN_CODE : $storeId);
        try {
            return $fn();
        } finally {
            $this->storeManager->setCurrentStore($previous);
        }
    }

    /**
     * @return array<int, string> website id => code (admin excluded)
     */
    public function websites(): array
    {
        $list = [];
        foreach ($this->storeManager->getWebsites() as $website) {
            $list[(int)$website->getId()] = (string)$website->getCode();
        }
        return $list;
    }

    /**
     * @return array<int, string> store view id => code (admin excluded)
     */
    public function storeViews(): array
    {
        $list = [];
        foreach ($this->storeManager->getStores() as $store) {
            $list[(int)$store->getId()] = (string)$store->getCode();
        }
        return $list;
    }

    /**
     * Website codes or ids → ids; ["all"] = every website.
     *
     * @return int[]
     */
    public function resolveWebsites(array $values): array
    {
        return $this->resolve($values, $this->websites(), 'website', false);
    }

    /**
     * Store view codes or ids → ids; ["all"] or [0] = all store views ([0]).
     *
     * @return int[]
     */
    public function resolveStoreViews(array $values): array
    {
        return $this->resolve($values, $this->storeViews(), 'store view', true);
    }

    public function storeViewExists(int $storeId): bool
    {
        return $storeId === 0 || isset($this->storeViews()[$storeId]);
    }

    /**
     * @param int[] $ids
     */
    public function names(array $ids, bool $stores): string
    {
        if ($stores && in_array(0, $ids, true)) {
            return 'all store views';
        }
        $known = $stores ? $this->storeViews() : $this->websites();
        return implode(', ', array_map(fn($id) => $known[$id] ?? ('#' . $id), $ids));
    }

    private function resolve(array $values, array $known, string $what, bool $allIsZero): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (!is_scalar($value)) {
                throw new LocalizedException(__('Each %1 must be a code or an id.', $what));
            }
            if ((is_string($value) && strtolower($value) === 'all') || ($allIsZero && (string)$value === '0')) {
                return $allIsZero ? [0] : array_keys($known);
            }
            $id = is_numeric($value) ? (int)$value : array_search((string)$value, $known, true);
            if ($id === false || !isset($known[$id])) {
                $list = [];
                foreach ($known as $k => $code) {
                    $list[] = $k . ' ' . $code;
                }
                throw new LocalizedException(__('Unknown %1 "%2". Known: %3.', $what, (string)$value, implode(', ', $list)));
            }
            $ids[$id] = $id;
        }
        if (!$ids) {
            throw new LocalizedException(__('At least one %1 is required.', $what));
        }
        return array_values($ids);
    }
}
