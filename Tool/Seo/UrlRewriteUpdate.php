<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Seo;

use Scandiweb\Mcp\Model\Change\Target\UrlRewriteTarget;
use Scandiweb\Mcp\Tool\Change\AbstractProposeTool;

class UrlRewriteUpdate extends AbstractProposeTool
{
    public function toolName(): string
    {
        return 'url_rewrite_update';
    }

    public function toolTitle(): string
    {
        return 'Propose a URL redirect change';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a change to one custom URL rewrite (id from url_rewrite_search): request_path, target_path, redirect_type (301, 302, 0) '
            . 'or description. Product, category and CMS rewrites are refused (Magento regenerates them). Nothing changes until a human approves; '
            . 'Revert puts the old values back.';
    }

    protected function targetType(): string
    {
        return UrlRewriteTarget::TYPE;
    }

    protected function refSchema(): array
    {
        return ['id' => ['type' => 'integer', 'minimum' => 1]];
    }

    protected function ref(array $arguments): string
    {
        return (string)$arguments['id'];
    }
}
