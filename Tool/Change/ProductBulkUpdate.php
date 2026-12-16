<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Change;

use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Change\BatchTargetInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Change\Target\ProductTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;

/**
 * Proposes the same kind of change as catalog_product_update for up to 500 products at once.
 */
class ProductBulkUpdate implements RoleScopedToolInterface
{
    public const TYPE = 'product_bulk';

    public function __construct(
        private readonly ChangeService $changes,
        private readonly TargetPool $targets,
        private readonly McpTokenUserContext $userContext,
        private readonly Config $config
    ) {
    }

    public function toolName(): string
    {
        return 'catalog_product_bulk_update';
    }

    public function toolTitle(): string
    {
        return 'Propose a change to many products';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a change to up to ' . BatchTargetInterface::MAX_ROWS . ' products in one go: the same fields as catalog_product_update '
            . '(URL key, price, special price and dates, enabled, texts, meta, allowed extra attributes). Give each product its own values in products[].changes, '
            . 'or one value for all in changes_for_all (a product\'s own value wins). For "-10%" compute each new price yourself from catalog_product_get / search. '
            . 'Store scope works as in catalog_product_update (store_id = that store view; prices for its website when price scope is website; '
            . 'URL keys only without store_id, the old URL then 301-redirects if the store\'s permanent-redirect setting is on). '
            . 'Nothing changes until a human approves; one approval applies all, one Revert restores all. Products that already have the values are skipped.';
    }

    public function argumentsSchema(): array
    {
        $row = $this->target()->getRowTarget();
        $changes = $row instanceof ProductTarget ? ProductUpdate::changesSchema($row)
            : ['type' => 'object', 'properties' => AbstractProposeTool::fieldProperties($row->getFields()), 'additionalProperties' => false];
        return [
            'type' => 'object',
            'properties' => [
                'store_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Store view; omit for the default scope.'],
                'products' => ['type' => 'array', 'maxItems' => BatchTargetInterface::MAX_ROWS, 'items' => [
                    'type' => 'object',
                    'properties' => ['sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64], 'changes' => $changes],
                    'required' => ['sku'],
                    'additionalProperties' => false,
                ]],
                'changes_for_all' => $changes + ['description' => 'Values applied to every listed product.'],
                'reason' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why, in one sentence. Shown to the approving admin.'],
            ],
            'required' => ['products'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return $this->target()->requiredPermission();
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $common = (array)($arguments['changes_for_all'] ?? []);
        $row = $this->target()->getRowTarget();
        $rows = [];
        $skipped = [];
        foreach ($arguments['products'] as $product) {
            $changes = (array)($product['changes'] ?? []) + $common;
            if ($row instanceof ProductTarget) {
                [$changes, $notHere] = ProductUpdate::splitChanges($row, $changes);
                $skipped += $notHere;
            }
            if (!$changes) {
                return ToolOutcome::fail(sprintf('No changes for SKU %s: give products[].changes or changes_for_all.%s', $product['sku'],
                    $skipped ? ' Not changeable: ' . ProductUpdate::describe($skipped) . '.' : ''));
            }
            if (!empty($arguments['store_id']) && array_key_exists('url_key', $changes)) {
                return ToolOutcome::fail(sprintf('SKU %s: URL keys can only be changed for All Store Views (leave out store_id).', $product['sku']));
            }
            $rows[] = ['ref' => $product['sku'], 'changes' => $changes];
        }
        $change = $this->changes->proposeBatch(
            (array)$this->userContext->getIdentity(),
            $this->toolName(),
            self::TYPE,
            isset($arguments['store_id']) ? (int)$arguments['store_id'] : null,
            $rows,
            $arguments['reason'] ?? null
        );
        $how = $this->config->isChatApprovalEnabled()
            ? 'Show the user the number of products, the fields and a few rows; the full table is at review_url. If the user explicitly confirms, call change_apply with this change_id; or the user approves at review_url in Magento admin.'
            : 'Show the user the number of products, the fields, a few rows and the review_url. An admin must open it and click Approve in Magento admin; you cannot apply it yourself.';
        return ToolOutcome::ok(['applied' => false, 'undo' => 'One Revert on the review page restores every product.', 'next_step' => $how] + $change
            + ($skipped ? ['skipped_fields' => $skipped] : []));
    }

    private function target(): BatchTargetInterface
    {
        $target = $this->targets->get(self::TYPE);
        if (!$target instanceof BatchTargetInterface) {
            throw new LocalizedException(__('Bulk product changes are not available.'));
        }
        return $target;
    }
}
