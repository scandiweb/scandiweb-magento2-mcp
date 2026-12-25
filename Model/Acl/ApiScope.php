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
use Scandiweb\Mcp\Model\Api\RecordState;
use Scandiweb\Mcp\Model\Api\RouteCatalog;
use Scandiweb\Mcp\Model\Promo\Promo;

/**
 * REST routes for admins limited to some websites. Magento's Web API ignores role scopes, so every call needs proof
 * that its data belongs to the role: known Magento routes are looked up in the database, other records must name their
 * website, store view or order themselves. No proof, no access.
 */
class ApiScope
{
    public const LIST_NOTE = 'Your admin role is limited to some websites: records of other websites are left out, and so is the total number.';
    private const NO_PROOF = 'Your admin role is limited to some websites (role scopes), and this data does not say which website or store view it belongs to.';

    /** The same for every website, and only read. */
    private const SHARED = [
        '#^/V1/(directory|eav/attribute-sets|attributeMetadata|returnsAttributeMetadata|taxClasses|taxRates|taxRules)(/|$)#',
        '#^/V1/customerGroups/(:id|search|default)$#',
        '#^/V1/products/(attributes|attribute-sets|types|links/types|options/types|media/types)(/|$)#',
        '#^/V1/products/links/:type/attributes$#',
        '#^/V1/categories/attributes(/|$)#',
        '#^/V1/bundle-products/options/types$#',
    ];

    /** Routes about one thing: pattern of the route => [kind, path parameter]. */
    private const ONE = [
        '#^/V1/products/:sku(/|$)#' => ['product', 'sku'],
        '#^/V1/(configurable|bundle)-products/:sku(/|$)#' => ['product', 'sku'],
        '#^/V1/bundle-products/:productSku(/|$)#' => ['product', 'productSku'],
        '#^/V1/(stockItems|stockStatuses)/:productSku$#' => ['product', 'productSku'],
        '#^/V1/categories/:categoryId(/products)?$#' => ['category', 'categoryId'],
        '#^/V1/cmsPage/:pageId$#' => ['cms_page', 'pageId'],
        '#^/V1/cmsBlock/:blockId$#' => ['cms_block', 'blockId'],
        '#^/V1/orders/:id(/statuses|/comments)?$#' => ['order', 'id'],
        '#^/V1/orders/items/:id$#' => ['order_item', 'id'],
        '#^/V1/invoices/:id(/comments)?$#' => ['invoice', 'id'],
        '#^/V1/creditmemo/:id(/comments)?$#' => ['creditmemo', 'id'],
        '#^/V1/shipment/:id(/comments|/label)?$#' => ['shipment', 'id'],
        '#^/V1/transactions/:id$#' => ['transaction', 'id'],
        '#^/V1/returns/:id(/|$)#' => ['return', 'id'],
        '#^/V1/carts/:cartId(/|$)#' => ['cart', 'cartId'],
        '#^/V1/customers/:customerId(/confirm|/permissions/readonly|/billingAddress|/shippingAddress)?$#' => ['customer', 'customerId'],
        '#^/V1/customers/addresses/:addressId$#' => ['address', 'addressId'],
        '#^/V1/salesRules/:ruleId$#' => ['cart_rule', 'ruleId'],
        '#^/V1/coupons/:couponId$#' => ['coupon', 'couponId'],
    ];

    /** Lists: route => [kind, field that identifies a row, search field Magento can limit by]. */
    private const LISTS = [
        '/V1/products' => ['product', 'sku', 'website_id'],
        '/V1/categories/list' => ['category', 'id', null],
        '/V1/cmsPage/search' => ['cms_page', 'id', null],
        '/V1/cmsBlock/search' => ['cms_block', 'id', null],
        '/V1/orders' => ['order', 'entity_id', 'store_id'],
        '/V1/orders/items' => ['order_item', 'item_id', 'store_id'],
        '/V1/invoices' => ['invoice', 'entity_id', 'store_id'],
        '/V1/creditmemos' => ['creditmemo', 'entity_id', 'store_id'],
        '/V1/shipments' => ['shipment', 'entity_id', 'store_id'],
        '/V1/transactions' => ['transaction', 'transaction_id', null],
        '/V1/returns' => ['return', 'entity_id', 'store_id'],
        '/V1/carts/search' => ['cart', 'id', 'store_id'],
        '/V1/customers/search' => ['customer', 'id', 'website_id'],
        '/V1/salesRules/search' => ['cart_rule', 'rule_id', null],
        '/V1/coupons/search' => ['coupon', 'coupon_id', null],
        '/V1/store/storeViews' => ['store_view', 'id', null],
        '/V1/store/storeConfigs' => ['store_view', 'id', null],
        '/V1/store/storeGroups' => ['store_group', 'id', null],
        '/V1/store/websites' => ['website', 'id', null],
        '/V1/inventory/sources' => ['source', 'source_code', null],
        '/V1/inventory/source-items' => ['source', 'source_code', null],
    ];

    /** kind => [table, id column, column that says where it belongs]. */
    private const TABLES = [
        'order' => ['sales_order', 'entity_id', 'store_id'],
        'order_item' => ['sales_order_item', 'item_id', 'store_id'],
        'invoice' => ['sales_invoice', 'entity_id', 'store_id'],
        'creditmemo' => ['sales_creditmemo', 'entity_id', 'store_id'],
        'shipment' => ['sales_shipment', 'entity_id', 'store_id'],
        'return' => ['magento_rma', 'entity_id', 'store_id'],
        'cart' => ['quote', 'entity_id', 'store_id'],
        'customer' => ['customer_entity', 'entity_id', 'website_id'],
        'transaction' => ['sales_payment_transaction', 'transaction_id', 'order_id'],
        'address' => ['customer_address_entity', 'entity_id', 'parent_id'],
        'coupon' => ['salesrule_coupon', 'coupon_id', 'rule_id'],
    ];

    /** Changes a limited admin may propose on Magento's own routes: "METHOD pattern" => [check, path parameter]. */
    private const WRITES = [
        '#^POST /V1/products$#' => ['writeProduct', null],
        '#^(PUT|DELETE) /V1/products/:sku$#' => ['writeProduct', 'sku'],
        '#^(POST|PUT|DELETE) /V1/products/:sku/(links|media|websites|group-prices)(/|$)#' => ['writeProductPart', 'sku'],
        '#^POST /V1/categories$#' => ['writeCategory', null],
        '#^PUT /V1/categories/:id$#' => ['writeCategory', 'id'],
        '#^DELETE /V1/categories/:categoryId$#' => ['writeCategory', 'categoryId'],
        '#^PUT /V1/categories/:categoryId/move$#' => ['writeCategoryMove', 'categoryId'],
        '#^(POST|PUT|DELETE) /V1/categories/:categoryId/products(/:sku)?$#' => ['writeCategoryProducts', 'categoryId'],
        '#^POST /V1/orders/:id/(cancel|emails|hold|unhold|comments)$#' => ['writeOrder', 'id'],
        '#^POST /V1/order/:orderId/(invoice|ship|refund)$#' => ['writeOrder', 'orderId'],
        '#^POST /V1/invoices/:id/(emails|void)$#' => ['writeInvoice', 'id'],
        '#^POST /V1/invoice/:invoiceId/refund$#' => ['writeInvoice', 'invoiceId'],
        '#^POST /V1/creditmemo/:id/emails$#' => ['writeCreditmemo', 'id'],
        '#^POST /V1/shipment/:id/emails$#' => ['writeShipment', 'id'],
        '#^(PUT|DELETE) /V1/customers/:customerId$#' => ['writeCustomer', 'customerId'],
        '#^POST /V1/salesRules$#' => ['writeCartRule', null],
        '#^(PUT|DELETE) /V1/salesRules/:ruleId$#' => ['writeCartRule', 'ruleId'],
        '#^POST /V1/coupons(/generate)?$#' => ['writeCoupon', null],
        '#^(PUT|DELETE) /V1/coupons/:couponId$#' => ['writeCoupon', 'couponId'],
    ];

    /** Everything else on these is refused instead of judged by its fields. */
    private const KNOWN = '#^/V\d+/(products|configurable-products|bundle-products|categories|cmsPage|cmsBlock|orders?|invoices?|creditmemo|shipment|customers|addresses'
        . '|salesRules|coupons|carts|store|inventory|stockItems|tax|customerGroups|eav|returns|company|companyCredits|team|hierarchy|sharedCatalog|negotiable)#';

    private const WEBSITE_KEYS = ['website_id', 'website_ids', 'websites'];
    private const STORE_KEYS = ['store_id', 'store_ids', 'stores', 'store_view_ids'];

    /** Parts of a product in extension_attributes that are checked; anything else could reach other products. */
    private const PRODUCT_EXTENSIONS = ['website_ids', 'category_links'];
    private const PRODUCT_FIELDS = ['id', 'sku', 'name', 'attribute_set_id', 'price', 'status', 'visibility', 'type_id', 'created_at', 'updated_at', 'weight',
        'extension_attributes', 'product_links', 'options', 'media_gallery_entries', 'tier_prices', 'custom_attributes'];
    /** Product fields that are attributes with a scope of their own; the others concern the whole product. */
    private const PRODUCT_ATTRIBUTES = ['name', 'price', 'status', 'visibility', 'weight'];
    private const CATEGORY_FIELDS = ['id', 'parent_id', 'name', 'is_active', 'position', 'level', 'children', 'created_at', 'updated_at', 'path',
        'available_sort_by', 'include_in_menu', 'extension_attributes', 'custom_attributes'];
    private const OTHER_FIELDS = ['entity_id', 'product_sku', 'linked_product_sku', 'category_id', 'order_id', 'attribute_code', 'rule_id', 'coupon_id',
        'coupon_spec', 'is_subscribed'];

    public function __construct(
        private readonly ScopeRules $rules,
        private readonly RouteCatalog $catalog,
        private readonly RecordState $records,
        private readonly ResourceConnection $resource,
        private readonly Promo $promo
    ) {
    }

    /** Why a limited admin can never use this route, or null when the call itself decides. */
    public function denialReason(RoleScope $scope, array $route): ?string
    {
        if (!$scope->isRestricted()) {
            return null;
        }
        if ($route['method'] === 'GET') {
            if ($this->isShared($route) || $this->one($route) || isset(self::LISTS[self::url($route)]) || self::url($route) === '/V1/categories') {
                return null;
            }
            return preg_match(self::KNOWN, $route['url']) || !$this->mayNameItsPlace($this->catalog->returnType($route)) ? self::NO_PROOF : null;
        }
        if ($this->write($route)) {
            return null;
        }
        if (str_starts_with($route['url'], '/V1/cms')) {
            return 'For admins limited to some websites use the cms_page_* and cms_block_* tools instead of this route.';
        }
        return preg_match(self::KNOWN, $route['url']) || $route['method'] === 'POST'
            ? 'Admins whose role is limited to some websites cannot use this route: the connector cannot check that it stays within their websites.' : null;
    }

    /**
     * Checks what the path names and limits a search to the role's websites.
     *
     * @return array the query to run
     * @throws LocalizedException
     */
    public function prepareRead(RoleScope $scope, array $match, array $query): array
    {
        $route = $match['route'];
        $scope->assert(($reason = $this->denialReason($scope, $route)) === null, $reason);
        $query = $this->plainQuery($scope, $query);
        if ($this->isShared($route)) {
            return $query;
        }
        if ($one = $this->one($route)) {
            $scope->assert($this->canSee($scope, $one[0], $match['path_params'][$one[1]] ?? ''));
            return $query;
        }
        if (self::url($route) === '/V1/categories') {
            $roots = $scope->allowedRootCategoryIds();
            $query['rootCategoryId'] ??= $query['root_category_id'] ?? (count($roots) === 1 ? $roots[0] : null);
            unset($query['root_category_id']);
            $scope->assert($query['rootCategoryId'] !== null, sprintf('Give rootCategoryId: one of your root categories (%s) or a category below them.', implode(', ', $roots) ?: 'none'));
            $scope->assert($this->canSee($scope, 'category', $query['rootCategoryId']));
            return $query;
        }
        $field = self::LISTS[self::url($route)][2] ?? null;
        if ($field !== null) {
            $criteria = (array)($query['searchCriteria'] ?? []);
            $criteria['filterGroups'] = array_values((array)($criteria['filterGroups'] ?? []));
            $criteria['filterGroups'][] = ['filters' => [['field' => $field, 'condition_type' => 'in',
                'value' => implode(',', $field === 'store_id' ? $scope->storeFilter() : $scope->websiteFilter())]]];
            $query['searchCriteria'] = $criteria;
        }
        return $query;
    }

    /** One spelling per name, so that nothing the caller sends can replace the website filter, and no other store view. */
    private function plainQuery(RoleScope $scope, array $query): array
    {
        $criteria = [];
        foreach ($query as $key => $value) {
            $name = self::squash((string)$key);
            if ($name === 'searchcriteria') {
                if ($criteria || !is_array($value)) {
                    throw new LocalizedException(__('Give searchCriteria once, as an object.'));
                }
                $criteria = $value;
                unset($query[$key]);
            } elseif (in_array($name, ['storeid', 'websiteid'], true)) {
                $id = self::id($value);
                $scope->assert($id === 0 || ($name === 'storeid' ? $scope->hasStore($id) : $scope->hasWebsite($id)));
            }
        }
        $groups = null;
        foreach ($criteria as $key => $value) {
            if (self::squash((string)$key) === 'filtergroups') {
                if ($groups !== null) {
                    throw new LocalizedException(__('Give filterGroups once.'));
                }
                $groups = $value;
                unset($criteria[$key]);
            }
        }
        if ($groups !== null) {
            $criteria['filterGroups'] = $groups;
        }
        return $criteria ? ['searchCriteria' => $criteria] + $query : $query;
    }

    /**
     * The answer without what belongs to other websites.
     *
     * @return array{0: mixed, 1: string|null} output, note
     * @throws LocalizedException
     */
    public function filterRead(RoleScope $scope, array $route, mixed $output): array
    {
        if (!$scope->isRestricted()) {
            return [$output, null];
        }
        if ($this->isShared($route) || $this->one($route) || self::url($route) === '/V1/categories') {
            return [$this->clean($scope, $output), null];
        }
        $list = self::LISTS[self::url($route)] ?? null;
        $sees = fn(mixed $row): bool => is_array($row) && ($list
            ? isset($row[$list[1]]) && $this->listed($scope, $list[0], $row[$list[1]])
            : $this->recordVisible($scope, $row));
        if (!is_array($output)) {
            throw new LocalizedException(__(self::NO_PROOF));
        }
        $isSearch = is_array($output['items'] ?? null) && array_is_list($output['items']);
        if (!$isSearch && $output !== [] && !array_is_list($output)) {
            $scope->assert($sees($output));
            return [$this->clean($scope, $output), null];
        }
        $rows = array_values(array_filter($isSearch ? $output['items'] : $output, $sees));
        $rows = $this->clean($scope, $rows, false);
        if (!$isSearch) {
            return [$rows, self::LIST_NOTE];
        }
        $output['items'] = $rows;
        if (($list[2] ?? null) !== null) {
            return [$output, null];
        }
        unset($output['total_count']);
        return [$output, self::LIST_NOTE];
    }

    /**
     * Checks a proposed call against the role. Used for the proposer, the approver and the admin who reverts.
     *
     * @return array{website_ids?: int[], store_ids?: int[]} where the record belongs
     * @throws LocalizedException
     */
    public function assertWrite(RoleScope $scope, array $match, string $path, array $body, int $storeId): array
    {
        if (!$scope->isRestricted()) {
            return [];
        }
        $route = $match['route'];
        $scope->assert(($reason = $this->denialReason($scope, $route)) === null, $reason);
        $scope->assert($storeId === 0 || $scope->hasStore($storeId), 'This store view is outside the store views your admin role may access (role scopes).');
        $sent = self::snake($body);
        $this->assertNested($scope, $sent);
        if ($write = $this->write($route)) {
            $id = $write[1] === null ? null : (string)($match['path_params'][$write[1]] ?? '');
            return $this->{$write[0]}($scope, $route, $id, $sent, $storeId, $match['path_params']);
        }
        return $this->writeRecord($scope, $route, $path, $body);
    }

    /** For a record that is already deleted: where it was when the deletion was proposed. */
    public function assertBelonged(RoleScope $scope, array $belongs): void
    {
        $scope->assert(($belongs['website_ids'] ?? []) !== [] || ($belongs['store_ids'] ?? []) !== []);
        $scope->assert(empty($belongs['website_ids']) || $scope->hasExclusiveWebsites((array)$belongs['website_ids']));
        $scope->assert(empty($belongs['store_ids']) || $scope->hasExclusiveStores((array)$belongs['store_ids']));
    }

    private function writeProduct(RoleScope $scope, array $route, ?string $sku, array $sent, int $storeId): array
    {
        if ($route['method'] === 'DELETE') {
            $id = $this->rules->productIdBySku((string)$sku);
            $this->rules->assertProductExclusive($scope, $id, 'delete it');
            return ['website_ids' => $this->rules->productWebsiteIds($id)];
        }
        $product = (array)($sent['product'] ?? []);
        $extension = (array)($product['extension_attributes'] ?? []);
        if ($other = array_diff(array_keys($extension), self::PRODUCT_EXTENSIONS)) {
            throw new LocalizedException(__('Admins limited to some websites cannot send %1 here.', 'extension_attributes: ' . implode(', ', $other)));
        }
        self::onlyFields($product, self::PRODUCT_FIELDS);
        $attributes = self::customAttributes($product);
        $websites = self::ids($extension['website_ids'] ?? []);
        $categories = array_merge(array_column((array)($extension['category_links'] ?? []), 'category_id'), self::ids($attributes['category_ids'] ?? []));
        $id = $this->sameProduct($sku, $product);
        if ($id === null) {
            $this->rules->assertNewProduct($scope, $websites, $categories);
            return ['website_ids' => $websites];
        }
        $codes = array_merge(array_intersect(array_keys($product), self::PRODUCT_ATTRIBUTES), array_keys($attributes));
        $this->rules->assertProductChange($scope, $id, $storeId ?: null, $codes);
        $whole = array_diff(array_keys($product), self::PRODUCT_ATTRIBUTES, ['id', 'sku', 'custom_attributes']);
        if ($whole || isset($attributes['category_ids'])) {
            $this->rules->assertProductExclusive($scope, $id, 'change ' . (implode(', ', $whole) ?: 'its categories'));
        }
        if (array_key_exists('website_ids', $extension)) {
            $scope->assert($scope->hasExclusiveWebsites($websites), sprintf('A product may only be assigned to your websites (ids %s).', implode(', ', $scope->websiteIds())));
        }
        foreach ($categories as $categoryId) {
            $scope->assert($this->canSee($scope, 'category', $categoryId));
        }
        return ['website_ids' => $this->rules->productWebsiteIds($id)];
    }

    /** Magento saves the product with the body's id, else the body's sku; both must be the one the path names. */
    private function sameProduct(?string $sku, array $product): ?int
    {
        $ids = $sku === null ? [] : [$this->rules->productIdBySku($sku)];
        if (isset($product['id'])) {
            $ids[] = (int)$product['id'];
        }
        if (isset($product['sku'])) {
            try {
                $ids[] = $this->rules->productIdBySku((string)$product['sku']);
            } catch (LocalizedException) {
                $ids[] = 0;
            }
        }
        $ids = array_values(array_unique($ids));
        if ($ids === [] || count($ids) > 1) {
            throw new LocalizedException(__('The body and the path must name the same product.'));
        }
        return $ids[0] ?: null;
    }

    private function writeProductPart(RoleScope $scope, array $route, string $sku, array $sent, int $storeId, array $params): array
    {
        $id = $this->rules->productIdBySku($sku);
        $this->rules->assertProductExclusive($scope, $id, 'change its links, images, websites or tier prices');
        foreach (self::values($sent, ['sku', 'product_sku']) as $named) {
            $scope->assert($this->rules->productIdBySku((string)$named) === $id, 'The body and the path must name the same product.');
        }
        foreach (self::values($sent, ['linked_product_sku']) as $linked) {
            $this->rules->assertProductVisible($scope, $this->rules->productIdBySku((string)$linked));
        }
        if (isset($params['websiteId']) || str_contains($route['url'], '/websites')) {
            foreach ([...self::values($sent, ['website_id']), ...array_values(array_intersect_key($params, ['websiteId' => 1]))] as $websiteId) {
                $scope->assert($scope->hasWebsite((int)$websiteId, true));
            }
        }
        return ['website_ids' => $this->rules->productWebsiteIds($id)];
    }

    private function writeCategory(RoleScope $scope, array $route, ?string $id, array $sent, int $storeId): array
    {
        $category = (array)($sent['category'] ?? []);
        if ($id === null) {
            $scope->assert(empty($category['id']), 'A new category must not have an id; change an existing one with PUT.');
            $scope->assert(!empty($category['parent_id']), 'Give parent_id: a category under one of your root categories.');
            $this->rules->assertCategoryExclusive($scope, (int)$category['parent_id'], 'add a subcategory');
        } elseif ($route['method'] === 'DELETE') {
            $this->rules->assertCategoryExclusive($scope, self::id($id), 'delete this category');
        } else {
            $this->sameId($id, $category, ['id']);
            self::onlyFields($category, self::CATEGORY_FIELDS);
            $this->rules->assertCategoryChange($scope, self::id($id), $storeId ?: null,
                array_merge(array_diff(array_keys($category), ['id', 'custom_attributes']), array_keys(self::customAttributes($category))));
        }
        return ['website_ids' => $scope->websiteIds()];
    }

    private function writeCategoryMove(RoleScope $scope, array $route, string $id, array $sent): array
    {
        $this->rules->assertCategoryExclusive($scope, self::id($id), 'move this category');
        $this->rules->assertCategoryExclusive($scope, (int)($sent['parent_id'] ?? 0), 'move a category');
        return ['website_ids' => $scope->websiteIds()];
    }

    private function writeCategoryProducts(RoleScope $scope, array $route, string $id, array $sent, int $storeId, array $params): array
    {
        $this->rules->assertCategoryExclusive($scope, self::id($id), 'change the products of this category');
        foreach (self::values($sent, ['category_id']) as $named) {
            $scope->assert((string)$named === $id, 'The body and the path must name the same category.');
        }
        foreach ([...self::values($sent, ['sku']), ...array_values(array_intersect_key($params, ['sku' => 1]))] as $sku) {
            $this->rules->assertProductVisible($scope, $this->rules->productIdBySku((string)$sku));
        }
        return ['website_ids' => $scope->websiteIds()];
    }

    private function writeOrder(RoleScope $scope, array $route, string $id, array $sent): array
    {
        return $this->sales($scope, 'order', $id, $sent);
    }

    private function writeInvoice(RoleScope $scope, array $route, string $id, array $sent): array
    {
        return $this->sales($scope, 'invoice', $id, $sent);
    }

    private function writeCreditmemo(RoleScope $scope, array $route, string $id, array $sent): array
    {
        return $this->sales($scope, 'creditmemo', $id, $sent);
    }

    private function writeShipment(RoleScope $scope, array $route, string $id, array $sent): array
    {
        return $this->sales($scope, 'shipment', $id, $sent);
    }

    private function sales(RoleScope $scope, string $kind, string $id, array $sent): array
    {
        $storeId = (int)$this->place($kind, self::id($id));
        $this->rules->assertOrderAction($scope, $storeId);
        // A comment with an entity_id overwrites that comment, whichever order it is on.
        $scope->assert(self::values($sent, ['entity_id']) === [], 'Leave entity_id out: this call may not change existing records.');
        foreach (self::values($sent, ['parent_id', 'order_id']) as $named) {
            $scope->assert((string)$named === $id, 'The body and the path must name the same record.');
        }
        return ['store_ids' => [$storeId]];
    }

    private function writeCustomer(RoleScope $scope, array $route, string $id, array $sent): array
    {
        $websiteId = (int)$this->place('customer', self::id($id));
        $scope->assert($scope->hasWebsite($websiteId, true), 'This customer belongs to a website your admin role cannot change (role scopes).');
        $customer = (array)($sent['customer'] ?? []);
        $this->sameId($id, $customer, ['id']);
        if (array_key_exists('website_id', $customer)) {
            $scope->assert($scope->hasWebsite((int)$customer['website_id'], true));
        }
        $scope->assert(array_diff(array_keys((array)($customer['extension_attributes'] ?? [])), ['is_subscribed']) === [], 'Admins limited to some websites can send only is_subscribed in extension_attributes of a customer.');
        foreach ((array)($customer['addresses'] ?? []) as $address) {
            if (!empty($address['id'])) {
                $scope->assert((string)$this->place('address', self::id($address['id'])) === $id, 'An address in the body belongs to another customer.');
            }
        }
        return ['website_ids' => [$websiteId]];
    }

    private function writeCartRule(RoleScope $scope, array $route, ?string $id, array $sent): array
    {
        $rule = (array)($sent['rule'] ?? []);
        $websites = [];
        if ($id === null) {
            $scope->assert(empty($rule['rule_id']), 'A new rule must not have a rule_id; change an existing one with PUT.');
        } else {
            $this->sameId($id, $rule, ['rule_id']);
            $websites = $this->ruleWebsites(self::id($id));
            $this->rules->assertRule($scope, $websites);
        }
        if ($id === null || array_key_exists('website_ids', $rule)) {
            $new = self::ids($rule['website_ids'] ?? []);
            $this->rules->assertRule($scope, $new);
            $websites = $websites ?: $new;
        }
        return ['website_ids' => $websites];
    }

    private function writeCoupon(RoleScope $scope, array $route, ?string $id, array $sent): array
    {
        $coupon = (array)($sent['coupon'] ?? $sent['coupon_spec'] ?? []);
        $websites = [];
        if ($id === null) {
            $scope->assert(empty($coupon['coupon_id']), 'A new coupon must not have a coupon_id.');
            $scope->assert(!empty($coupon['rule_id']), 'Give rule_id: one of the cart price rules of your websites.');
        } else {
            $this->sameId($id, $coupon, ['coupon_id']);
            $websites = $this->ruleWebsites((int)$this->place('coupon', self::id($id)));
            $this->rules->assertRule($scope, $websites);
        }
        if (isset($coupon['rule_id'])) {
            $websites = $this->ruleWebsites((int)$coupon['rule_id']);
            $this->rules->assertRule($scope, $websites);
        }
        return ['website_ids' => $websites];
    }

    /** A record of an extension: what it says now, and what it would say, must be the role's alone. */
    private function writeRecord(RoleScope $scope, array $route, string $path, array $body): array
    {
        if ($route['method'] === 'DELETE') {
            $scope->assert($body === [], 'Leave the body out: the path names the record to delete.');
            $now = $this->records->current($route, $path, $body, 0);
            $then = [];
        } else {
            $full = $this->records->full($route, $path, $body, 0);
            $now = $full === null ? null : current($full);
            $then = $full === null ? [] : self::snake((array)$body[key($full)]);
            if ($full !== null && count($body) > 1) {
                throw new LocalizedException(__('Send only "%1" in the body.', key($full)));
            }
        }
        $scope->assert($now !== null, 'The connector cannot read this record, so it cannot check that it belongs to your websites (role scopes).');
        $belongs = $this->belongs($now);
        $scope->assert($belongs !== null, self::NO_PROOF);
        $this->assertBelonged($scope, $belongs);
        $changed = $this->belongs($then);
        if ($changed !== null) {
            $this->assertBelonged($scope, $changed);
        }
        foreach (array_intersect_key($then, array_flip([...self::WEBSITE_KEYS, ...self::STORE_KEYS])) as $value) {
            $scope->assert(self::ids($value) !== [], 'The record must stay in your websites or store views.');
        }
        $fields = [];
        foreach (array_keys($now) as $field) {
            $fields[self::squash((string)$field)] = $field;
        }
        foreach ($then as $key => $value) {
            $name = self::squash((string)$key);
            if (preg_match('/ids?$/', $name) && !in_array($key, [...self::WEBSITE_KEYS, ...self::STORE_KEYS], true)) {
                $scope->assert(isset($fields[$name]) && RecordState::same($value, $now[$fields[$name]]), sprintf('"%s" of this record cannot be changed by admins limited to some websites.', $key));
            }
        }
        $known = self::values($now, ['id', 'entity_id']);
        foreach (self::values($then, ['id', 'entity_id']) as $id) {
            $scope->assert(in_array((string)$id, array_map('strval', $known), true), 'The body names a record that is not part of this one.');
        }
        return $belongs;
    }

    /** In a list a row that cannot be traced (its order is gone) is left out, not an error. */
    private function listed(RoleScope $scope, string $kind, mixed $id): bool
    {
        try {
            return $this->canSee($scope, $kind, $id);
        } catch (LocalizedException) {
            return false;
        }
    }

    private function canSee(RoleScope $scope, string $kind, mixed $id): bool
    {
        if (!is_scalar($id) || (string)$id === '') {
            return false;
        }
        if ($kind === 'product') {
            return $this->rules->canSeeProduct($scope, $this->rules->productIdBySku((string)$id));
        }
        if ($kind === 'source') {
            return in_array((string)$id, $this->rules->allowedSources($scope, false), true);
        }
        $id = self::id($id);
        return match ($kind) {
            'category' => $scope->canSeeCategory($this->rules->categoryPath($id)),
            'cms_page' => $this->rules->canSeeCms($scope, 'page', $id),
            'cms_block' => $this->rules->canSeeCms($scope, 'block', $id),
            'customer' => $scope->hasWebsite((int)$this->place('customer', $id)),
            'address' => $this->canSee($scope, 'customer', $this->place('address', $id)),
            'transaction' => $this->canSee($scope, 'order', $this->place('transaction', $id)),
            'coupon' => $this->canSee($scope, 'cart_rule', $this->place('coupon', $id)),
            'cart_rule' => $scope->hasAnyWebsite($this->ruleWebsites($id)),
            'store_view' => $scope->hasStore($id),
            'store_group' => in_array($id, $scope->storeGroupIds(), true),
            'website' => $scope->hasWebsite($id),
            default => $scope->hasStore((int)$this->place($kind, $id)),
        };
    }

    /** The store view, website or parent a record of a known table belongs to. */
    private function place(string $kind, int $id): string
    {
        [$table, $idColumn, $column] = self::TABLES[$kind];
        $connection = $this->resource->getConnection();
        $value = $connection->fetchOne($connection->select()->from($this->resource->getTableName($table), [$column])->where($idColumn . ' = ?', $id));
        if ($value === false || $value === null) {
            throw new LocalizedException(__('No %1 with id %2.', str_replace('_', ' ', $kind), $id));
        }
        return (string)$value;
    }

    /** @return int[] */
    private function ruleWebsites(int $ruleId): array
    {
        return array_map('intval', (array)$this->promo->cartRule($ruleId)->getWebsiteIds());
    }

    private function recordVisible(RoleScope $scope, array $record): bool
    {
        $belongs = $this->belongs($record);
        if ($belongs === null) {
            throw new LocalizedException(__(self::NO_PROOF));
        }
        // Content of All Store Views (0) shows in the role's store views too.
        $stores = $belongs['store_ids'] ?? null;
        return ($stores === null || in_array(0, $stores, true) || $scope->hasAnyStore($stores))
            && (!isset($belongs['website_ids']) || $scope->hasAnyWebsite($belongs['website_ids']));
    }

    /** @return array{website_ids?: int[], store_ids?: int[]}|null what the record itself says; null when it says nothing */
    private function belongs(array $record): ?array
    {
        $out = [];
        foreach ([$record, (array)($record['extension_attributes'] ?? [])] as $fields) {
            foreach (['website_ids' => self::WEBSITE_KEYS, 'store_ids' => self::STORE_KEYS] as $kind => $keys) {
                foreach ($keys as $key) {
                    if (isset($fields[$key])) {
                        $out[$kind] = array_values(array_unique([...($out[$kind] ?? []), ...self::ids($fields[$key])]));
                    }
                }
            }
        }
        if (!$out && !empty($record['order_id']) && is_scalar($record['order_id']) && ctype_digit((string)$record['order_id'])) {
            $out['store_ids'] = [(int)$this->place('order', (int)$record['order_id'])];
        }
        return $out ?: null;
    }

    /** Rows inside a record that name another website or store view, such as prices or labels, are taken out. */
    private function clean(RoleScope $scope, mixed $value, bool $dropRows = true): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if ($dropRows && array_is_list($value)) {
            $value = array_values(array_filter($value, static fn($row): bool => !is_array($row)
                || ((int)($row['website_id'] ?? 0) === 0 || $scope->hasWebsite((int)$row['website_id']))
                && ((int)($row['store_id'] ?? 0) === 0 || $scope->hasStore((int)$row['store_id']))
                && (!isset($row['extension_attributes']['website_ids']) || $scope->hasAnyWebsite((array)$row['extension_attributes']['website_ids']))));
        }
        return array_map(fn($item) => $this->clean($scope, $item), $value);
    }

    /** No website or store view of others anywhere in what is sent; 0 (all) depends on the record and is checked there. */
    private function assertNested(RoleScope $scope, array $sent): void
    {
        foreach (self::values($sent, ['website_id']) as $id) {
            $scope->assert((int)$id === 0 || $scope->hasWebsite((int)$id, true), sprintf('Website %s is outside the websites your admin role may change (role scopes).', $id));
        }
        foreach (self::values($sent, ['store_id']) as $id) {
            $scope->assert((int)$id === 0 || $scope->hasStore((int)$id), sprintf('Store view %s is outside the store views your admin role may access (role scopes).', $id));
        }
    }

    private function sameId(string $id, array $record, array $keys): void
    {
        foreach ($keys as $key) {
            if (isset($record[$key]) && (string)$record[$key] !== $id) {
                throw new LocalizedException(__('The body and the path must name the same record.'));
            }
        }
    }

    private function isShared(array $route): bool
    {
        if (str_starts_with($route['class'], 'Magento\\')) {
            foreach (self::SHARED as $pattern) {
                if (preg_match($pattern, $route['url'])) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return array{0: string, 1: string}|null */
    private function one(array $route): ?array
    {
        foreach (self::ONE as $pattern => $rule) {
            if (preg_match($pattern, $route['url'])) {
                return $rule;
            }
        }
        return null;
    }

    /** @return array{0: string, 1: string|null}|null */
    private function write(array $route): ?array
    {
        foreach (self::WRITES as $pattern => $rule) {
            if (preg_match($pattern, $route['method'] . ' ' . self::url($route))) {
                return $rule;
            }
        }
        return null;
    }

    /** False only when the declared answer clearly has no website, store view or order in it. */
    private function mayNameItsPlace(string $type): bool
    {
        $type = str_ends_with($type, '[]') ? substr($type, 0, -2) : $type;
        if (!str_contains($type, '\\')) {
            return false;
        }
        if (str_starts_with(ltrim($type, '\\'), 'Magento\\Framework\\')) {
            return true;
        }
        $fields = $this->catalog->fields($type);
        if (isset($fields['items'])) {
            $row = rtrim(ltrim((string)$fields['items'], '\\'), '[]');
            // A generic list says nothing about its rows; the rows themselves decide.
            return !str_contains($row, '\\Data\\') || $row === ltrim($type, '\\') || $this->mayNameItsPlace($row);
        }
        return array_intersect(array_keys($fields), [...self::WEBSITE_KEYS, ...self::STORE_KEYS, 'order_id']) !== [];
    }

    private static function url(array $route): string
    {
        return rtrim($route['url'], '/');
    }

    private static function id(mixed $id): int
    {
        if (!is_scalar($id) || !ctype_digit((string)$id)) {
            throw new LocalizedException(__('"%1" is not an id.', is_scalar($id) ? $id : '?'));
        }
        return (int)$id;
    }

    /** @return int[] "1,2", 1 or [1, 2] */
    private static function ids(mixed $value): array
    {
        $values = is_array($value) ? $value : explode(',', (string)$value);
        $ids = [];
        foreach ($values as $id) {
            $id = is_scalar($id) ? trim((string)$id) : '?';
            if ($id !== '') {
                // Anything that is not a plain id matches no website.
                $ids[] = ctype_digit($id) ? (int)$id : -1;
            }
        }
        return array_values(array_unique($ids));
    }

    /** Every value under these keys, at any depth. */
    private static function values(array $data, array $keys): array
    {
        $found = [];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                array_push($found, ...self::values($value, $keys));
            } elseif ($value !== null && in_array($key, $keys, true)) {
                $found[] = $value;
            }
        }
        return $found;
    }

    /** @return array<string, mixed> code => value */
    private static function customAttributes(array $record): array
    {
        $out = [];
        foreach ((array)($record['custom_attributes'] ?? []) as $key => $attribute) {
            $attribute = (array)$attribute;
            $out[(string)($attribute['attribute_code'] ?? $key)] = $attribute['value'] ?? null;
        }
        return $out;
    }

    private static function onlyFields(array $record, array $allowed): void
    {
        if ($unknown = array_diff(array_keys($record), $allowed)) {
            throw new LocalizedException(__('Unknown fields: %1.', implode(', ', $unknown)));
        }
    }

    /**
     * Magento finds a field in any spelling (websiteIds, website_ids, websiteids), so names are compared the same way,
     * and one field in two spellings is refused: only one of them would be checked.
     */
    private static function snake(array $data): array
    {
        static $names = null;
        if ($names === null) {
            foreach ([...self::PRODUCT_FIELDS, ...self::PRODUCT_EXTENSIONS, ...self::CATEGORY_FIELDS, ...self::OTHER_FIELDS, ...self::WEBSITE_KEYS, ...self::STORE_KEYS] as $name) {
                $names[self::squash($name)] = $name;
            }
        }
        $out = [];
        foreach ($data as $key => $value) {
            $name = is_string($key) ? $names[self::squash($key)] ?? self::squash($key) : $key;
            if (array_key_exists($name, $out)) {
                throw new LocalizedException(__('"%1" is given twice.', $key));
            }
            $out[$name] = is_array($value) ? self::snake($value) : $value;
        }
        return $out;
    }

    private static function squash(string $name): string
    {
        return strtolower(str_replace('_', '', $name));
    }
}
