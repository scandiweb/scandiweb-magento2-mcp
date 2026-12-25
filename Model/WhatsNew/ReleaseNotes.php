<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Model\WhatsNew;

/**
 * What each release brought, in the words of a store owner. Add an entry with every release that changes something
 * for them; "tools" are the tools an entry needs, so nobody is told about a thing their store or role cannot do.
 */
class ReleaseNotes
{
    private const RELEASES = [
        '2.4.11' => [
            ['title' => 'Edit a whole menu at once',
                'text' => 'Items of a Snowdog menu can be added, renamed, moved, reordered and removed in one proposal, and a menu can be copied, for example for a season. You approve once and can undo once.',
                'try' => 'Copy the main menu and prepare a winter version of it.', 'tools' => ['snowdog_menu_items_update', 'snowdog_menu_copy']],
            ['title' => 'More for admins limited to some websites',
                'text' => 'Admins whose role covers only some websites can now read admin lists and the data of extensions too, and propose changes to it, always within their own websites.', 'tools' => ['admin_grid_read', 'api_get']],
        ],
        '2.4.10' => [
            ['title' => 'Change many products by a rule',
                'text' => 'Name the products and the rule, for example all prices in a category 10% lower and ending in .99. The store works out the new prices; you approve once and can undo once.',
                'try' => 'Lower all prices in one category by 10%, ending in .99.', 'tools' => ['catalog_product_rule_update']],
        ],
        '2.4.9' => [
            ['title' => 'Read the lists of the Magento admin',
                'text' => 'The assistant can read the grids of the admin, also those of extensions that offer no other way in, with the permissions of your role.',
                'try' => 'Which admin lists do my extensions have, and what is in them?', 'tools' => ['admin_grid_list', 'admin_grid_read']],
            ['title' => 'Read and change records of extensions without an API',
                'text' => 'The assistant can read records of many extensions that offer no API. It can also propose changes to them, once a person allows that kind of record in the settings; every change needs approval.',
                'try' => 'Which records of my extensions can you read or change?', 'tools' => ['record_type_list', 'record_read', 'record_propose']],
        ],
        '2.4.8' => [
            ['title' => 'Check the connection',
                'text' => 'A button on the Connect AI page in the Magento admin tests whether a password page, firewall or redirect keeps AI apps out, and says what to ask the hosting for.', 'tools' => []],
        ],
        '2.4.7' => [
            ['title' => 'Ask what is new',
                'text' => 'The assistant can tell what the latest versions brought and suggest what is worth looking at in this store.',
                'try' => 'What is new and useful for my store?', 'tools' => ['whats_new']],
            ['title' => 'Before and after, and undo, for more kinds of data',
                'text' => 'Changes to data without a tool of its own (tax rates, customer groups and data of other extensions) show the old and the new values where Magento lets them be read, and can be reverted.',
                'try' => 'Show me the customer groups and propose a clearer name for one of them.', 'tools' => ['api_propose', 'api_get']],
        ],
        '2.4.6' => [
            ['title' => 'Choose the home page',
                'text' => 'The home page, the 404 page and the "no cookies" page can be switched to another CMS page. Visitors see the change at once.',
                'try' => 'Create a seasonal page with a banner and make it the home page.', 'tools' => ['config_update', 'cms_page_create']],
        ],
        '2.4.4' => [
            ['title' => 'Customer data stays in the store',
                'text' => 'Names, emails, phones and addresses are not sent to the assistant unless the store switches that on.', 'tools' => []],
            ['title' => 'Products that do not sell',
                'text' => 'A report of products that are in stock but had no sales in a period.',
                'try' => 'Which products have not sold in the last 90 days?', 'tools' => ['report_dead_stock']],
            ['title' => 'Related, up-sell and cross-sell products',
                'text' => 'Product links can be read and changed.',
                'try' => 'Suggest related products for my bestsellers.', 'tools' => ['catalog_product_links']],
            ['title' => 'Reviews',
                'text' => 'Reviews can be listed, approved or rejected.',
                'try' => 'Show me the reviews waiting for approval.', 'tools' => ['catalog_review_list', 'catalog_review_update']],
            ['title' => 'Dropdown options',
                'text' => 'New options can be added to dropdown attributes such as colour or size.',
                'try' => 'Add the colour "Forest green" to the colour attribute.', 'tools' => ['catalog_attribute_option_add']],
        ],
        '2.4.3' => [
            ['title' => 'URL redirects',
                'text' => 'Redirects can be found, created, changed and deleted.',
                'try' => 'Redirect /old-sale to /sale.', 'tools' => ['url_rewrite_create']],
            ['title' => 'Catalog price rules',
                'text' => 'Discounts on products without a coupon can be created and deleted.',
                'try' => 'Prepare a 10% discount on one category for next weekend.', 'tools' => ['promo_catalog_rule_create']],
            ['title' => 'XML sitemap',
                'text' => 'The sitemap for search engines can be generated on request.',
                'try' => 'Generate the sitemap again.', 'tools' => ['seo_sitemap_generate']],
        ],
    ];

    /** Read-only checks that turn into suggestions from the store's own data, most useful first. */
    private const CHECKS = [
        'sales_orders_attention' => 'orders that are stuck and need somebody',
        'inventory_low_stock_report' => 'products that sell and will run out soon',
        'report_dead_stock' => 'products in stock that do not sell',
        'report_catalog_quality' => 'products without an image, description or search texts',
        'report_period_compare' => 'how sales changed against the period before',
        'health_overview' => 'store problems that customers may notice',
    ];

    /**
     * @param string[] $availableTools
     * @return array<int, array{version: string, items: array}> newest first
     */
    public function since(?string $version, array $availableTools, int $limit = 3): array
    {
        $out = [];
        foreach (self::RELEASES as $release => $items) {
            if ($version !== null && version_compare((string)$release, $version, '<=')) {
                continue;
            }
            $usable = [];
            foreach ($items as $item) {
                if (!array_diff($item['tools'], $availableTools)) {
                    unset($item['tools']);
                    $usable[] = $item;
                }
            }
            if ($usable) {
                $out[] = ['version' => (string)$release, 'items' => $usable];
            }
        }
        return $version === null ? array_slice($out, 0, $limit) : $out;
    }

    /**
     * @param string[] $availableTools
     * @return array<int, array{tool: string, finds: string}>
     */
    public function checks(array $availableTools): array
    {
        $out = [];
        foreach (self::CHECKS as $tool => $finds) {
            if (in_array($tool, $availableTools, true)) {
                $out[] = ['tool' => $tool, 'finds' => $finds];
            }
        }
        return $out;
    }
}
