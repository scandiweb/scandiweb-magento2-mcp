<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Catalog;

use Scandiweb\Mcp\Api\ConnectorToolInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\Target\ProductLinksTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Promo\CartRuleCreate;

class ProductLinks implements ConnectorToolInterface
{
    public function __construct(
        private readonly ChangeService $changes,
        private readonly McpTokenUserContext $userContext,
        private readonly ProductLinksTarget $target,
        private readonly Config $config
    ) {
    }

    public function toolName(): string
    {
        return 'catalog_product_links';
    }

    public function toolTitle(): string
    {
        return 'Propose related, up-sell and cross-sell products';
    }

    public function aiGuidance(): string
    {
        return 'Proposes changing the related, up-sell or cross-sell products of one SKU. mode add (default) puts the SKUs after the current ones, remove takes them out, replace sets the whole list in the given order. The current lists are in the answer. Same for every store view. Nothing changes until a human approves; Revert puts the old lists back.';
    }

    public function requiredPermission(): string
    {
        return ProductLinksTarget::ACL;
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function argumentsSchema(): array
    {
        $list = ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64]];
        return [
            'type' => 'object',
            'properties' => ['sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64]]
                + array_fill_keys(array_keys(ProductLinksTarget::KINDS), $list)
                + ['mode' => ['type' => 'string', 'enum' => ['add', 'remove', 'replace']], 'reason' => ['type' => 'string', 'maxLength' => 2000]],
            'required' => ['sku'],
            'additionalProperties' => false,
        ];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $now = $this->target->load($arguments['sku'], null)['values'];
        $changes = [];
        foreach (array_keys(ProductLinksTarget::KINDS) as $kind) {
            if (!isset($arguments[$kind])) {
                continue;
            }
            $have = ProductLinksTarget::split($now[$kind]);
            $given = array_map('strtolower', $arguments[$kind]);
            $changes[$kind] = ProductLinksTarget::join(match ($arguments['mode'] ?? 'add') {
                'replace' => $arguments[$kind],
                'remove' => array_filter($have, static fn(string $s) => !in_array(strtolower($s), $given, true)),
                default => [...$have, ...array_filter($arguments[$kind], static fn(string $s) => !in_array(strtolower($s), array_map('strtolower', $have), true))],
            });
        }
        if (!$changes) {
            return ToolOutcome::fail('Give at least one of related, up_sell, cross_sell. Current lists: ' . json_encode(array_map([ProductLinksTarget::class, 'split'], $now)));
        }
        return ToolOutcome::ok(['applied' => false, 'next_step' => CartRuleCreate::nextStep($this->config)] + $this->changes->propose(
            (array)$this->userContext->getIdentity(), $this->toolName(), ProductLinksTarget::TYPE, $arguments['sku'], null, $changes, $arguments['reason'] ?? null
        ));
    }
}
