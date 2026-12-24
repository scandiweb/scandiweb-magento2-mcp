<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Content;

use Magento\Cms\Model\Page;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Indexer\CacheContextFactory;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Cached storefront pages after a settings change. Another homepage or 404 page shows at once: only the cached copies of
 * the page served until now are purged. Any other setting marks the page cache as invalidated, as saving in the admin does.
 */
class ConfigPageCache
{
    private const PAGE_PATHS = ['web/default/cms_home_page', 'web/default/cms_no_route', 'web/default/cms_no_cookies'];

    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ResourceConnection $resource,
        private readonly CacheContextFactory $cacheContextFactory,
        private readonly EventManager $eventManager,
        private readonly TypeListInterface $cacheTypes
    ) {
    }

    public function isPageChoice(string $path): bool
    {
        return in_array($path, self::PAGE_PATHS, true);
    }

    /** @return string[] identifiers of the CMS pages the stores serve for this setting now; call before writing */
    public function servedPages(string $path): array
    {
        if (!$this->isPageChoice($path)) {
            return [];
        }
        $identifiers = [];
        foreach ($this->storeManager->getStores() as $store) {
            // "identifier|id" when several pages share the identifier
            $identifiers[] = explode('|', (string)$this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $store->getId()))[0];
        }
        return array_values(array_unique(array_filter($identifiers)));
    }

    /** @param string[] $servedBefore from servedPages() */
    public function afterChange(string $path, array $servedBefore): void
    {
        if (!$this->isPageChoice($path)) {
            $this->cacheTypes->invalidate('full_page');
            return;
        }
        if (!$servedBefore) {
            return;
        }
        $db = $this->resource->getConnection();
        $ids = $db->fetchCol($db->select()->from($this->resource->getTableName('cms_page'), ['page_id'])->where('identifier IN (?)', $servedBefore));
        if ($ids) {
            $context = $this->cacheContextFactory->create();
            $context->registerEntities(Page::CACHE_TAG, array_map('intval', $ids));
            $this->eventManager->dispatch('clean_cache_by_tags', ['object' => $context]);
        }
    }
}
