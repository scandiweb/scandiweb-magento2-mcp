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
class CmsPageUpdate extends AbstractProposeTool implements RoleScopedToolInterface
{
    public function toolName(): string
    {
        return 'cms_page_update';
    }

    public function toolTitle(): string
    {
        return 'Propose a CMS page change';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a change to one CMS page (title, URL key = identifier, page_layout (e.g. 1column), content, active flag, heading, meta). Nothing is changed until a human approves it.';
    }

    protected function targetType(): string
    {
        return 'cms_page';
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
