<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Change;

use Scandiweb\Mcp\Api\RoleScopedToolInterface;
class CmsBlockUpdate extends AbstractProposeTool implements RoleScopedToolInterface
{
    public function toolName(): string
    {
        return 'cms_block_update';
    }

    public function toolTitle(): string
    {
        return 'Propose a CMS block change';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a change to one CMS block (title, content, active flag; switching a block on refreshes the cached pages that show it). Nothing is changed until a human approves it.';
    }

    protected function targetType(): string
    {
        return 'cms_block';
    }

    protected function refSchema(): array
    {
        return ['id' => ['type' => 'integer', 'minimum' => 1]];
    }

    protected function ref(array $arguments): string
    {
        return (string)$arguments['id'];
    }

    protected function storeId(array $arguments): ?int
    {
        return null;
    }
}
