<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Seo;

use Scandiweb\Mcp\Api\OptionalToolInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\Target\SitemapTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

class SitemapGenerate extends AbstractActionProposeTool implements OptionalToolInterface
{
    public function __construct(
        ChangeService $changes,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly SitemapTarget $target
    ) {
        parent::__construct($changes, $userContext, $config);
    }

    protected function target(): PreparingTargetInterface
    {
        return $this->target;
    }

    public function isOffered(): bool
    {
        return $this->target->isAvailable();
    }

    public function notOfferedReason(): string
    {
        return 'Not supported in this store: needs Magento_Sitemap.';
    }

    public function toolName(): string
    {
        return 'seo_sitemap_generate';
    }

    public function toolTitle(): string
    {
        return 'Propose generating the XML sitemap';
    }

    public function aiGuidance(): string
    {
        return 'Proposes generating the XML sitemap files set up in Marketing → Site Map, like its Generate link: all of them, or the given '
            . 'sitemap_ids. The files are rewritten with the current catalog and CMS pages; nothing to undo. Nothing happens until a human approves.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'sitemap_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'description' => 'Omit for every sitemap'],
                'reason' => self::reasonProperty(),
            ],
            'additionalProperties' => false,
        ];
    }
}
