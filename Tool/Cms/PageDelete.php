<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Cms;

class PageDelete extends AbstractDelete
{
    public function toolName(): string
    {
        return 'cms_page_delete';
    }

    public function toolTitle(): string
    {
        return 'Propose deleting a CMS page';
    }

    public function aiGuidance(): string
    {
        return 'Proposes deleting one CMS page by id (see cms_page_list). Nothing is deleted until a human approves. '
            . 'Revert creates it again with the same identifier, content and store views, under a new id. '
            . 'Disabling it with cms_page_update (is_active=false) is the gentler option.';
    }
}
