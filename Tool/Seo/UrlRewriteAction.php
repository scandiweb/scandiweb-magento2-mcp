<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Seo;

use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\Target\UrlRewriteActionTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

/**
 * url_rewrite_create or url_rewrite_delete (set in di.xml).
 */
class UrlRewriteAction extends AbstractActionProposeTool
{
    public function __construct(
        ChangeService $changes,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly UrlRewriteActionTarget $target,
        private readonly string $action = 'create'
    ) {
        parent::__construct($changes, $userContext, $config);
    }

    protected function target(): PreparingTargetInterface
    {
        return $this->target;
    }

    protected function input(array $arguments): array
    {
        return parent::input($arguments) + ['action' => $this->action];
    }

    public function toolName(): string
    {
        return 'url_rewrite_' . $this->action;
    }

    public function toolTitle(): string
    {
        return $this->action === 'create' ? 'Propose a URL redirect' : 'Propose deleting a URL redirect';
    }

    public function aiGuidance(): string
    {
        return $this->action === 'create'
            ? 'Proposes a custom URL rewrite, usually a 301 redirect from an old path to a new one (e.g. old-sale.html → sale.html), in one store view, '
                . 'like Add URL Rewrite → Custom in the admin. target_path is a path on the store or a full https URL. Refused when the store view '
                . 'already has a rewrite for that path. Nothing happens until a human approves; Revert deletes it again.'
            : 'Proposes deleting one custom URL rewrite (id from url_rewrite_search). Product, category and CMS rewrites are managed by Magento and '
                . 'are refused. Nothing happens until a human approves; Revert creates it again.';
    }

    public function argumentsSchema(): array
    {
        $properties = $this->action === 'create'
            ? [
                'store' => ['type' => ['string', 'integer'], 'description' => 'Store view code or id'],
                'request_path' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'description' => 'Path on the store, without the domain'],
                'target_path' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'redirect_type' => ['type' => 'integer', 'enum' => [301, 302, 0], 'default' => 301],
                'description' => ['type' => 'string', 'maxLength' => 255],
            ]
            : ['id' => ['type' => 'integer', 'minimum' => 1]];
        return [
            'type' => 'object',
            'properties' => $properties + ['reason' => self::reasonProperty()],
            'required' => $this->action === 'create' ? ['store', 'request_path', 'target_path'] : ['id'],
            'additionalProperties' => false,
        ];
    }
}
