<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Acl;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Promo\Promo;

/**
 * Role-scope check for every built-in change type, in one place. ChangeService calls it with the proposer's scope,
 * again with the approver's and with the reverting admin's; only for restricted roles. Change types not listed
 * here (API calls, cache, reindex, Hyvä CMS, Snowdog menus, other modules' targets) are refused for them.
 */
class ChangeScope
{
    public function __construct(
        private readonly ScopeRules $rules,
        private readonly Promo $promo,
        private readonly ResourceConnection $resource
    ) {
    }

    public function supports(string $type): bool
    {
        return in_array($type, [
            'product', 'stock', 'cms_page', 'cms_block', 'config', 'sales_order_action', 'cart_rule', 'cart_rule_create',
            'cart_rule_coupons', 'catalog_rule', 'category', 'category_create', 'category_move', 'cms_page_create',
            'cms_block_create', 'product_create', 'product_delete', 'product_image', 'product_image_add', 'product_image_remove',
        ], true);
    }

    /**
     * @param array<string, mixed> $values field changes, or the action payload
     * @throws LocalizedException
     */
    public function assert(string $type, RoleScope $scope, string $ref, ?int $storeId, array $values): void
    {
        if (!$scope->isRestricted()) {
            return;
        }
        $p = (array)($values['params'] ?? []);
        match ($type) {
            'product' => $this->rules->assertProductChange($scope, $this->rules->productIdBySku($ref), $storeId, array_keys($values)),
            'stock' => $this->rules->assertStockChange($scope, $this->rules->productIdBySku($ref), array_keys($values)),
            'cms_page' => $this->rules->assertCms($scope, 'page', (int)$ref),
            'cms_block' => $this->rules->assertCms($scope, 'block', (int)$ref),
            'cms_page_create', 'cms_block_create' => $this->rules->assertNewCms($scope, array_map('intval', (array)($p['stores'] ?? []))),
            'config' => $this->config($scope, $ref),
            'sales_order_action' => $this->rules->assertOrderAction($scope, $this->orderStoreId((int)($values['order_id'] ?? 0))),
            'cart_rule' => $this->rules->assertRule($scope, $this->cartRuleWebsites((int)$ref)),
            'cart_rule_coupons' => $this->rules->assertRule($scope, $this->cartRuleWebsites((int)($values['rule_id'] ?? 0))),
            'cart_rule_create' => $this->rules->assertRule($scope, array_map('intval', (array)($p['website_ids'] ?? []))),
            'catalog_rule' => $this->rules->assertRule($scope, array_map('intval', (array)$this->promo->catalogRule((int)$ref)->getWebsiteIds())),
            'category' => $this->rules->assertCategoryChange($scope, (int)$ref, $storeId, array_keys($values)),
            'category_create' => $this->rules->assertCategoryExclusive($scope, (int)($p['parent_id'] ?? 0), 'add a subcategory'),
            'category_move' => $this->categoryMove($scope, (int)$ref, $values),
            'product_create' => ($values['action'] ?? '') === 'duplicate'
                ? $this->rules->assertProductExclusive($scope, (int)($p['source_id'] ?? 0), 'duplicate it')
                : $this->rules->assertNewProduct($scope, array_map('intval', (array)($p['website_ids'] ?? [])), (array)($p['category_ids'] ?? [])),
            'product_delete' => $this->rules->assertProductExclusive($scope, (int)($p['product_id'] ?? 0), 'delete it'),
            'product_image' => $this->rules->assertProductChange($scope, $this->rules->productIdBySku(self::imageSku($ref)), $storeId, []),
            'product_image_add', 'product_image_remove' => $this->rules->assertProductExclusive($scope, (int)($p['product_id'] ?? 0), 'change its image gallery'),
            default => throw new LocalizedException(__('Admins whose role is limited to some websites cannot make this kind of change (%1).', $type)),
        };
    }

    private function config(RoleScope $scope, string $ref): void
    {
        if (!preg_match('#@(default|websites|stores):(\d+)$#', $ref, $m)) {
            throw new LocalizedException(__('Bad config reference %1.', $ref));
        }
        $scope->assert($scope->hasConfigScope($m[1], (int)$m[2]), self::configMessage($scope));
    }

    public static function configMessage(RoleScope $scope): string
    {
        return sprintf(
            'Your admin role is limited to some websites (role scopes): it may use config only in its own websites (scope "websites", ids %s) or store views (scope "stores", ids %s), not the default scope.',
            implode(', ', $scope->websiteIds()) ?: 'none', implode(', ', $scope->storeIds()) ?: 'none'
        );
    }

    private function categoryMove(RoleScope $scope, int $categoryId, array $values): void
    {
        $this->rules->assertCategoryExclusive($scope, $categoryId, 'move this category');
        if (isset($values['parent_id'])) {
            $this->rules->assertCategoryExclusive($scope, (int)$values['parent_id'], 'move a category');
        }
    }

    private function orderStoreId(int $orderId): int
    {
        $connection = $this->resource->getConnection();
        $storeId = $connection->fetchOne($connection->select()
            ->from($this->resource->getTableName('sales_order'), ['store_id'])
            ->where('entity_id = ?', $orderId));
        if ($storeId === false) {
            throw new LocalizedException(__('No order with id %1.', $orderId));
        }
        return (int)$storeId;
    }

    /** @return int[] */
    private function cartRuleWebsites(int $ruleId): array
    {
        return array_map('intval', (array)$this->promo->cartRule($ruleId)->getWebsiteIds());
    }

    private static function imageSku(string $ref): string
    {
        $at = strrpos($ref, '|');
        return $at === false ? $ref : substr($ref, 0, $at);
    }
}
