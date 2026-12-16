<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Content;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Model\PageLayout\Config\BuilderInterface;

/**
 * The page layouts the store's themes offer (the admin's "Layout" dropdown on a CMS page).
 */
class PageLayouts
{
    public function __construct(private readonly BuilderInterface $builder)
    {
    }

    /** @return array<string, string> code => label */
    public function options(): array
    {
        return array_map('strval', (array)$this->builder->getPageLayoutsConfig()->getOptions());
    }

    public function assert(string $code): string
    {
        $options = $this->options();
        if (!isset($options[$code])) {
            throw new LocalizedException(__('page_layout "%1" is not a layout of this store. Layouts: %2.', $code, implode(', ', array_keys($options))));
        }
        return $code;
    }
}
