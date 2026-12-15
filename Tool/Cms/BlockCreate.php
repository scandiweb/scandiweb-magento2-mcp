<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Cms;

class BlockCreate extends AbstractCreate
{
    public function toolName(): string
    {
        return 'cms_block_create';
    }

    public function toolTitle(): string
    {
        return 'Propose a new CMS block';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a new CMS block: identifier, title, HTML content, store views, enabled. A block shows only where a page, widget '
            . 'or layout places it. Scripts, iframes, forms and inline event handlers are flagged to the approver. Nothing is created until '
            . 'a human approves; Revert deletes the block again while nobody changed it.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => $this->commonProperties() + ['reason' => self::reasonProperty()],
            'required' => ['identifier', 'title'],
            'additionalProperties' => false,
        ];
    }
}
