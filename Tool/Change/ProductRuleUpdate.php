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
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Catalog\PriceRule;
use Scandiweb\Mcp\Model\Catalog\ProductSelection;
use Scandiweb\Mcp\Model\Change\BatchTargetInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\Target\ProductTarget;
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Model\Tool\PriceContext;

/**
 * Bulk change where the store finds the products and works out the prices. Ends as an ordinary bulk proposal.
 */
class ProductRuleUpdate implements RoleScopedToolInterface
{
    /** Their price is worked out from other products. */
    private const NO_PRICE_TYPES = ['configurable', 'bundle', 'grouped'];

    public function __construct(
        private readonly ProductSelection $selection,
        private readonly ChangeService $changes,
        private readonly TargetPool $targets,
        private readonly PriceContext $priceContext,
        private readonly CatalogScope $catalogScope,
        private readonly AdminScope $adminScope,
        private readonly McpTokenUserContext $userContext,
        private readonly Config $config
    ) {
    }

    public function toolName(): string
    {
        return 'catalog_product_rule_update';
    }

    public function toolTitle(): string
    {
        return 'Propose a change to products by rule';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a change to all products that match conditions, e.g. "all prices in category 12 -10%, ending in .99" or "disable everything of brand X". '
            . 'The store finds the products and works out the prices, so do not list or calculate them yourself. A price rule on a configurable product goes to its variants (also when only the parent is in the category, or only the variant has the colour); '
            . '"changes" (fixed values) go to the matching products themselves. Use only_count first when you are not sure how many match. '
            . 'One proposal holds up to ' . BatchTargetInterface::MAX_ROWS . ' products; when there are more, the answer gives next_after_id for the next part: '
            . 'never repeat a part that was already proposed, or its prices change twice. For different values per product use catalog_product_bulk_update. '
            . 'Nothing changes until a human approves; one Revert restores a whole part.';
    }

    public function argumentsSchema(): array
    {
        $row = $this->target()->getRowTarget();
        return [
            'type' => 'object',
            'properties' => [
                'where' => ProductSelection::schema(),
                'price' => ['type' => 'object', 'properties' => PriceRule::PROPERTIES, 'additionalProperties' => false],
                'special_price' => ['type' => 'object', 'properties' => [
                    'percent_off_price' => ['type' => 'number', 'minimum' => 1, 'maximum' => 95, 'description' => 'E.g. 20 = 20% below the (new) price'],
                    'remove' => ['type' => 'boolean'],
                ] + PriceRule::PROPERTIES, 'additionalProperties' => false],
                'changes' => ['description' => 'Fixed values for every matching product, e.g. {"enabled":false} or {"special_to_date":"2027-01-31"}']
                    + ($row instanceof ProductTarget ? ProductUpdate::changesSchema($row) : ['type' => 'object']),
                'store_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Store view; omit for the default scope.'],
                'only_count' => ['type' => 'boolean', 'description' => 'Propose nothing, only say how many products match.'],
                'after_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'next_after_id of the previous part'],
                'reason' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why, in one sentence. Shown to the approving admin.'],
            ],
            'required' => ['where'],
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
        $where = (array)$arguments['where'];
        $rules = array_filter(['price' => $arguments['price'] ?? null, 'special_price' => $arguments['special_price'] ?? null], 'is_array');
        $changes = (array)($arguments['changes'] ?? []);
        $storeId = (int)($arguments['store_id'] ?? 0);
        if (!array_diff_key($where, ['include_subcategories' => 1])) {
            return ToolOutcome::fail('Give at least one condition in "where".');
        }
        if ($storeId && !$this->adminScope->current()->hasStore($storeId)) {
            return ToolOutcome::fail(sprintf('Store view %d is outside the store views your admin role may access (role scopes).', $storeId));
        }
        if (!$this->catalogScope->storeViewExists($storeId)) {
            return ToolOutcome::fail(sprintf('No store view with id %d.', $storeId));
        }
        if (array_key_exists('url_key', $changes)) {
            return ToolOutcome::fail('Products cannot share one URL key; use catalog_product_bulk_update.');
        }
        if ($both = array_intersect_key($rules, $changes)) {
            return ToolOutcome::fail(sprintf('%s is given both as a rule and in "changes".', implode(', ', array_keys($both))));
        }
        PriceRule::assertValid($rules);
        $row = $this->target()->getRowTarget();
        $skippedFields = [];
        if ($row instanceof ProductTarget) {
            [$changes, $skippedFields] = ProductUpdate::splitChanges($row, $changes);
        }
        $matched = $this->selection->ids($where, $storeId);
        [$priced, $configurables] = $rules || !empty($arguments['only_count']) ? $this->selection->pricedIds($where, $storeId) : [[], 0];
        $counts = ['matching_products' => count($matched)] + ($configurables ? ['configurable_products' => $configurables, 'configurable_products_note' => 'Price rules go to their variants.'] : [])
            + ($priced ? ['price_rule_reaches' => count($priced)] : []);
        if (!empty($arguments['only_count'])) {
            return ToolOutcome::ok(['proposed' => false] + $counts);
        }
        if (!$rules && !$changes) {
            return ToolOutcome::fail('Say what to change: price, special_price or changes.' . ($skippedFields ? ' Not changeable: ' . ProductUpdate::describe($skippedFields) . '.' : ''));
        }
        if (!($changes ? $matched : []) && !$priced) {
            return ToolOutcome::fail('No product matches these conditions.');
        }
        return $this->propose($arguments, $rules, $changes, $matched, $priced, $storeId, $counts, $skippedFields);
    }

    private function propose(array $arguments, array $rules, array $changes, array $matched, array $priced, int $storeId, array $counts, array $skippedFields): ToolOutcome
    {
        $all = array_unique(array_merge($changes ? $matched : [], $priced));
        sort($all);
        $afterId = (int)($arguments['after_id'] ?? 0);
        $all = array_values(array_filter($all, static fn(int $id): bool => $id > $afterId));
        $part = array_slice($all, 0, BatchTargetInterface::MAX_ROWS);
        $isMatched = array_flip($matched);
        $isPriced = array_flip($priced);
        $rows = [];
        $leftOut = [];
        $errors = [];
        foreach ($this->selection->prices($part, $storeId) as $id => $product) {
            $new = $changes && isset($isMatched[$id]) ? $changes : [];
            if ($rules && isset($isPriced[$id])) {
                $why = 'their price comes from other products';
                if (!in_array($product['type_id'], self::NO_PRICE_TYPES, true)) {
                    try {
                        [$prices, $why] = PriceRule::apply($rules, $product['price'], $product['special_price']);
                        $new += $prices;
                    } catch (LocalizedException $e) {
                        $errors[] = $product['sku'] . ': ' . $e->getMessage();
                        continue;
                    }
                }
                if ($why !== null) {
                    $leftOut[$why][] = $product['sku'];
                }
            }
            if ($new) {
                $rows[] = ['ref' => $product['sku'], 'changes' => $new];
            }
        }
        if ($errors) {
            return ToolOutcome::fail(sprintf('Nothing was proposed: %d prices would not be above zero. %s', count($errors), implode('; ', array_slice($errors, 0, 5))));
        }
        $more = count($all) > count($part);
        $next = $more ? ['more_products' => count($all) - count($part), 'next_after_id' => end($part)] : [];
        $notes = array_map(static fn(array $skus): array => ['count' => count($skus), 'skus' => array_slice($skus, 0, 20)], $leftOut);
        if (!$rows) {
            return ToolOutcome::fail('Nothing to propose' . ($more ? ' in this part; continue with after_id ' . $next['next_after_id'] : '') . ($notes ? ': ' . implode(', ', array_keys($notes)) : '') . '.'
                . ($rules && !$storeId && $this->priceContext->scope() === 'website' ? ' This store sets prices per website: give a store_id of the website (see store_info).' : ''));
        }
        $change = $this->changes->proposeBatch(
            (array)$this->userContext->getIdentity(),
            $this->toolName(),
            ProductBulkUpdate::TYPE,
            $storeId ?: null,
            $rows,
            $arguments['reason'] ?? null
        );
        $how = 'Show the user the number of products, a few rows' . ($more ? ', that this is only one part' : '') . ' and review_url with the full table. ' . ($this->config->isChatApprovalEnabled()
            ? 'If the user explicitly confirms, call change_apply with this change_id; or the user approves at review_url in Magento admin.'
            : 'An admin must open it and click Approve in Magento admin; you cannot apply it yourself.');
        return ToolOutcome::ok(['applied' => false] + $counts + ['in_this_proposal' => count($rows) - (int)($change['skipped_unchanged']['count'] ?? 0)] + $next
            + ($rules ? ['pricing' => $this->pricing($storeId)] : [])
            + ['left_out' => $notes ?: new \stdClass(), 'undo' => 'One Revert on the review page restores every product.', 'next_step' => $how]
            + $change
            + ($skippedFields ? ['skipped_fields' => $skippedFields] : []));
    }

    private function pricing(int $storeId): array
    {
        $pricing = $this->priceContext->describe($storeId);
        return $pricing + ($storeId === 0 && $pricing['price_scope'] === 'website'
            ? ['note' => 'These are the default prices. A website with its own price for a product keeps it; run the rule with a store_id of that website too. Tell the user.'] : []);
    }

    private function target(): BatchTargetInterface
    {
        $target = $this->targets->get(ProductBulkUpdate::TYPE);
        if (!$target instanceof BatchTargetInterface) {
            throw new LocalizedException(__('Bulk product changes are not available.'));
        }
        return $target;
    }
}
