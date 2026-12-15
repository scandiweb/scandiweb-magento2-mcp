<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Content;

use Magento\Cms\Model\ResourceModel\Block\CollectionFactory as BlockCollectionFactory;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as PageCollectionFactory;
use Magento\Framework\Exception\LocalizedException;

/**
 * Snowdog cms_page / cms_block nodes are rendered by identifier, so an id given by the AI is turned into the identifier.
 */
class CmsReference
{
    public const TYPES = ['cms_page', 'cms_block'];

    public function __construct(
        private readonly PageCollectionFactory $pages,
        private readonly BlockCollectionFactory $blocks
    ) {
    }

    /**
     * @throws LocalizedException when no page/block has that id or identifier
     */
    public function identifier(string $type, ?string $value): string
    {
        $isPage = $type === 'cms_page';
        $kind = $isPage ? 'CMS page' : 'CMS block';
        $value = trim((string)$value);
        if ($value === '') {
            throw new LocalizedException(__('content must be the %1 id or identifier.', $kind));
        }
        if (ctype_digit($value) && ($found = $this->find($isPage, $isPage ? 'page_id' : 'block_id', (int)$value)) !== null) {
            return $found;
        }
        return $this->find($isPage, 'identifier', $value)
            ?? throw new LocalizedException(__('No %1 with id or identifier "%2"; menu items must link to an existing one.', $kind, $value));
    }

    private function find(bool $isPage, string $field, int|string $value): ?string
    {
        $collection = ($isPage ? $this->pages : $this->blocks)->create();
        $collection->addFieldToFilter($field, $value)->setPageSize(1);
        $item = $collection->getFirstItem();
        return $item->getId() ? (string)$item->getData('identifier') : null;
    }
}
