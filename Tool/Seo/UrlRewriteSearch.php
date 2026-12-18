<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Seo;

use Scandiweb\Mcp\Api\ConnectorToolInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Model\Seo\UrlRewrites;

class UrlRewriteSearch implements ConnectorToolInterface
{
    public function __construct(private readonly UrlRewrites $rewrites)
    {
    }

    public function toolName(): string
    {
        return 'url_rewrite_search';
    }

    public function toolTitle(): string
    {
        return 'Find URL rewrites and redirects';
    }

    public function aiGuidance(): string
    {
        return 'Lists URL rewrites like Marketing → SEO & Search → URL Rewrites: request path, target path, redirect type (0 = internal rewrite, '
            . '301, 302), store view, entity type (product, category, cms-page, custom). Filter by parts of the request or target path, entity type, '
            . 'store_id, or redirects_only. Newest first. Custom ones can be changed with url_rewrite_create / url_rewrite_update / url_rewrite_delete.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'request_path' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Part of the path on the store, e.g. "old-sale"'],
                'target_path' => ['type' => 'string', 'maxLength' => 255],
                'entity_type' => ['type' => 'string', 'enum' => ['product', 'category', 'cms-page', 'custom']],
                'store_id' => ['type' => 'integer', 'minimum' => 0],
                'redirects_only' => ['type' => 'boolean'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50],
            ],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return UrlRewrites::ACL;
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        return ToolOutcome::ok($this->rewrites->search($arguments, (int)($arguments['limit'] ?? 50)));
    }
}
