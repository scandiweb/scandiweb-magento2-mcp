<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Cms;

class PageCreate extends AbstractCreate
{
    public function toolName(): string
    {
        return 'cms_page_create';
    }

    public function toolTitle(): string
    {
        return 'Propose a new CMS page';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a new CMS page: identifier (its URL key), title, HTML content, store views, enabled, heading and meta. '
            . 'Scripts, iframes, forms and inline event handlers in the content are flagged to the approver. Nothing is created until a '
            . 'human approves; Revert deletes the page again while nobody changed it. Check cms_page_list first to avoid duplicates.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => $this->commonProperties() + [
                'content_heading' => ['type' => 'string', 'maxLength' => 255],
                'page_layout' => ['type' => 'string', 'maxLength' => 64, 'description' => 'Layout code, e.g. 1column (full width), 2columns-left, cms-full-width; default = the store default for CMS pages.'],
                'meta_title' => ['type' => 'string', 'maxLength' => 255],
                'meta_keywords' => ['type' => 'string', 'maxLength' => 2000],
                'meta_description' => ['type' => 'string', 'maxLength' => 2000],
                'reason' => self::reasonProperty(),
            ],
            'required' => ['identifier', 'title'],
            'additionalProperties' => false,
        ];
    }
}
