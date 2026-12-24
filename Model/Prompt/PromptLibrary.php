<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Prompt;

/**
 * Ready MCP prompts: short instructions that tell the AI which of our tools to call and how to answer.
 * A prompt is shown only when the caller may use every tool in "requires"; "optional" tools are mentioned only if available.
 */
class PromptLibrary
{
    /** The tools these prompts feed (sales_orders_attention, inventory_low_stock_report) accept at most 365 days. */
    private const MAX_DAYS = 365;

    private const PROMPTS = [
        'whats_new' => [
            'title' => 'What\'s new and useful',
            'description' => 'What the AI connector learned lately, and what is worth doing in this store now.',
            'arguments' => [],
            'requires' => ['whats_new'],
            'optional' => [],
            'text' => "Tell me what is new and useful for my store.\n"
                . "1. Call whats_new.\n"
                . "2. Run up to three of its checks_for_suggestions that fit this store best.\n"
                . "3. List at most five new things in plain language, each with an example of what I can ask. No tool names.\n"
                . "4. Then suggest at most three things worth doing now, with the real numbers from the checks. If a check found nothing, do not make up a problem.\n"
                . 'If an update of the connector is available, say so in one line at the end.',
        ],
        'daily_summary' => [
            'title' => 'Daily summary',
            'description' => 'Today vs yesterday and the last 7 days: sales, top products, orders needing attention, stock and store health.',
            'arguments' => [
                'store_id' => 'Optional store view id; all stores if empty.',
            ],
            'requires' => ['report_store_overview'],
            'optional' => [],
            'text' => "Give me a daily summary of the store{store}.\n"
                . "1. Call report_store_overview{store_args}.\n"
                . "2. Start with a 3-line headline: today's revenue and orders against yesterday and the 7-day daily average, per currency.\n"
                . "3. Then a short table per period (orders, revenue, AOV, units, customers, new accounts), one row per currency. Never add up different currencies.\n"
                . "4. List the top products, then the counts of orders needing attention, out of stock / low stock / restock items and health problems, if present.\n"
                . "5. End with at most 3 concrete actions, each naming the tool that would help (for example sales_orders_attention).\n"
                . 'If a section is listed under not_shown_no_access, say the role cannot see it instead of guessing.',
        ],
        'weekly_business_review' => [
            'title' => 'Weekly business review',
            'description' => 'Last 7 days against the 7 days before: revenue, orders, AOV, units, customers, refunds, bestsellers and promotions.',
            'arguments' => [
                'store_id' => 'Optional store view id; all stores if empty.',
            ],
            'requires' => ['report_period_compare'],
            'optional' => ['report_bestsellers', 'report_coupon_usage'],
            'text' => "Prepare a weekly business review{store}.\n"
                . "1. Call report_period_compare with period_a {\"preset\":\"last_7_days\"}{store_args_comma} (period_b defaults to the 7 days before).\n"
                . "{optional:report_bestsellers}2. Call report_bestsellers with period {\"preset\":\"last_7_days\"} and limit 5{store_args_comma}.\n"
                . "{optional:report_coupon_usage}3. Call report_coupon_usage with period {\"preset\":\"last_7_days\"}{store_args_comma}.\n"
                . "Present: a table of metrics (this week, last week, change, change %) per currency, then the 3 biggest movements explained in plain words, "
                . "then bestsellers and promotions if you called those tools. Never add up different currencies. Keep it under one page.",
        ],
        'orders_needing_attention' => [
            'title' => 'Orders needing attention',
            'description' => 'Stuck, on hold, payment review and paid-but-not-shipped orders, oldest first, with next steps.',
            'arguments' => [
                'days' => 'Optional: an order is stuck after this many days without change, 1 to 365. Default 3.',
            ],
            'requires' => ['sales_orders_attention'],
            'optional' => ['sales_order_investigate'],
            'text' => "Which orders need attention?\n"
                . "1. Call sales_orders_attention{days_args}.\n"
                . "2. Show each non-empty group with its total count and the oldest orders (increment id, status, days since change, total and currency).\n"
                . "{optional:sales_order_investigate}3. For the 3 oldest orders overall, call sales_order_investigate and say in one line what blocks each one and what to do next.\n"
                . 'Do not change any order. If an action is needed, say which tool would propose it; changes need approval.',
        ],
        'investigate_order' => [
            'title' => 'Investigate order',
            'description' => 'Everything about one order: status history, payment, invoices, shipments, refunds, and what can be done next.',
            'arguments' => [
                'increment_id' => 'Order number, for example 000000123.',
            ],
            'required' => ['increment_id'],
            'requires' => ['sales_order_investigate'],
            'optional' => [],
            'text' => "Investigate order {increment_id}.\n"
                . "1. Call sales_order_investigate with increment_id \"{increment_id}\".\n"
                . "2. Summarise: current state and since when, what was paid, invoiced, shipped and refunded, and any problems found.\n"
                . "3. List the actions that are allowed now (from allowed_actions) and recommend one, with the reason.\n"
                . 'Customer details may be masked for this role; do not try to unmask them. Do not change the order unless I ask.',
        ],
        'low_stock_restock_plan' => [
            'title' => 'Low stock and restock plan',
            'description' => 'Out of stock, low stock and products that will run out soon at the current sales rate, as a restock plan.',
            'arguments' => [
                'cover_days' => 'Optional: restock what lasts fewer days than this, 1 to 365. Default 14.',
            ],
            'requires' => ['inventory_low_stock_report'],
            'optional' => ['inventory_stock_bulk_update'],
            'text' => "Make a low stock and restock plan.\n"
                . "1. Call inventory_low_stock_report{cover_args}.\n"
                . "2. Show out of stock items that still sell first, then restock candidates (days of cover, units sold per day), then low stock.\n"
                . "3. Suggest a restock quantity per SKU for 30 days of sales, rounded up, and say it is a suggestion.\n"
                . "{optional:inventory_stock_bulk_update}4. Only if I confirm, propose the new quantities with inventory_stock_bulk_update (one approval for all).\n"
                . 'Mention products whose stock is not managed, because their quantity does not stop sales.',
        ],
        'promotion_performance' => [
            'title' => 'Promotion performance',
            'description' => 'Orders, discount and revenue per coupon code and per cart price rule for a period.',
            'arguments' => [
                'period' => 'Optional preset: last_7_days, last_30_days (default), this_month, last_month, this_year, last_year.',
            ],
            'requires' => ['report_coupon_usage'],
            'optional' => ['promo_cart_rule_get'],
            'text' => "How did our promotions perform ({period})?\n"
                . "1. Call report_coupon_usage with period {\"preset\":\"{period}\"}.\n"
                . "2. Table per coupon and per rule: orders, discount, revenue, AOV, discount as % of revenue, per currency.\n"
                . "{optional:promo_cart_rule_get}3. For the rule with the highest discount, call promo_cart_rule_get and say whether its conditions look right.\n"
                . 'Remember that one order can count under several rules. Never add up different currencies.',
        ],
        'catalog_quality_check' => [
            'title' => 'Catalog quality check',
            'description' => 'Products without image, description, price or meta data, and disabled products that still hold stock.',
            'arguments' => [],
            'requires' => ['report_catalog_quality'],
            'optional' => ['catalog_product_bulk_update'],
            'text' => "Check the catalog quality.\n"
                . "1. Call report_catalog_quality.\n"
                . "2. Show a table of the checks with their counts, worst first, with 3 example SKUs each.\n"
                . "3. Say what each problem costs (no image or price: cannot sell well; missing meta: weaker search results).\n"
                . "{optional:catalog_product_bulk_update}4. Offer to draft meta titles or descriptions for a few products and propose them with catalog_product_bulk_update, only if I agree.\n",
        ],
        'category_seo_review' => [
            'title' => 'Category SEO review',
            'description' => 'Meta titles, meta descriptions and descriptions of categories in every store view: what is missing, too long, duplicated or not translated.',
            'arguments' => [
                'category_id' => 'Optional category id to review with its subcategories; the whole catalog if empty.',
                'store_id' => 'Optional store view id; every store view you may access if empty.',
            ],
            'requires' => ['catalog_category_tree', 'catalog_category_get'],
            'optional' => ['catalog_category_bulk_update'],
            'text' => "Review the SEO texts of the categories{category}{store}.\n"
                . "1. Call catalog_category_tree{root_args} with depth 3 to get the category ids.\n"
                . "2. Call catalog_category_get for those ids, at most 50 per call, with store_ids {store_ids}.\n"
                . "3. Show one table row per category: name, breadcrumb, meta title and meta description with their lengths, plain-text length of the description, Page Builder yes/no, and per store view which of these it has its own and which it inherits from All Store Views.\n"
                . "4. Flag missing meta titles or meta descriptions, meta titles over 60 and meta descriptions over 160 characters, duplicate meta titles, empty or very short descriptions, and store views that show the All Store Views text where another language is expected.\n"
                . "{optional:catalog_category_bulk_update}5. Offer to draft better texts for the flagged categories and propose them in one catalog_category_bulk_update (one row per category and store view), only if I agree. In a Page Builder description change only the text inside the markup.\n",
        ],
        'store_health_check' => [
            'title' => 'Store health check',
            'description' => 'Cache, indexers, cron and logs: what is wrong and what to do about it.',
            'arguments' => [],
            'requires' => ['health_overview'],
            'optional' => ['health_indexer_status', 'health_cron_status', 'health_log_read'],
            'text' => "Run a store health check.\n"
                . "1. Call health_overview.\n"
                . "{optional:health_indexer_status}2. If indexers are invalid or have a backlog, call health_indexer_status for them.\n"
                . "{optional:health_cron_status}3. If cron has problems, call health_cron_status.\n"
                . "{optional:health_log_read}4. Call health_log_read for exception.log with since \"24h\" and group repeated errors.\n"
                . 'Present the problems as a short list, most serious first, each with its likely cause and the fix. '
                . 'Do not flush caches or reindex unless I ask; those are proposals that need approval.',
        ],
    ];

    /**
     * @param string[] $availableTools tool names the caller may use
     * @return array<int, array<string, mixed>> MCP Prompt definitions
     */
    public function listPrompts(array $availableTools): array
    {
        $list = [];
        foreach (self::PROMPTS as $name => $p) {
            if (!$this->isVisible($p, $availableTools)) {
                continue;
            }
            $arguments = [];
            foreach ($p['arguments'] as $arg => $description) {
                $arguments[] = ['name' => $arg, 'description' => $description, 'required' => in_array($arg, $p['required'] ?? [], true)];
            }
            $list[] = ['name' => $name, 'title' => $p['title'], 'description' => $p['description'], 'arguments' => $arguments];
        }
        return $list;
    }

    /**
     * @return array MCP GetPromptResult
     * @throws \InvalidArgumentException unknown/hidden prompt or bad arguments
     */
    public function getPrompt(string $name, array $arguments, array $availableTools): array
    {
        $p = self::PROMPTS[$name] ?? null;
        if ($p === null || !$this->isVisible($p, $availableTools)) {
            throw new \InvalidArgumentException('Unknown prompt: ' . $name);
        }
        foreach ($arguments as $key => $value) {
            if (!isset($p['arguments'][$key])) {
                throw new \InvalidArgumentException(sprintf('Unknown argument "%s" for prompt %s.', $key, $name));
            }
            if (!is_string($value) && !is_int($value)) {
                throw new \InvalidArgumentException(sprintf('Argument "%s" must be a string.', $key));
            }
        }
        foreach ($p['required'] ?? [] as $required) {
            if (trim((string)($arguments[$required] ?? '')) === '') {
                throw new \InvalidArgumentException(sprintf('Argument "%s" is required for prompt %s.', $required, $name));
            }
        }
        $values = $this->clean($arguments);
        $text = $p['text'];
        // Optional steps survive only when the caller may use that tool.
        $text = (string)preg_replace_callback('/\{optional:([a-z_]+)\}([^\n]*\n?)/', fn($m) => in_array($m[1], $availableTools, true) ? $m[2] : '', $text);
        $step = 0;
        $text = (string)preg_replace_callback('/^\d+\. /m', function () use (&$step) {
            return ++$step . '. ';
        }, $text);
        $store = $values['store_id'] ?? null;
        $text = strtr($text, [
            '{store}' => $store ? " (store view $store)" : '',
            '{store_args}' => $store ? " with store_id $store" : '',
            '{store_args_comma}' => $store ? ", store_id $store" : '',
            '{days_args}' => isset($values['days']) ? " with days {$values['days']}" : '',
            '{cover_args}' => isset($values['cover_days']) ? " with cover_days {$values['cover_days']}" : '',
            '{period}' => $values['period'] ?? 'last_30_days',
            '{increment_id}' => $values['increment_id'] ?? '',
            '{category}' => isset($values['category_id']) ? " under category {$values['category_id']}" : '',
            '{root_args}' => isset($values['category_id']) ? " with root_id {$values['category_id']}" : '',
            '{store_ids}' => $store ? "[$store]" : '["all"]',
        ]);
        return [
            'description' => $p['description'],
            'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => $text]]],
        ];
    }

    private function isVisible(array $prompt, array $availableTools): bool
    {
        return !array_diff($prompt['requires'], $availableTools);
    }

    /**
     * Arguments end up inside instructions, so only plain values are accepted.
     */
    private function clean(array $arguments): array
    {
        $out = [];
        foreach ($arguments as $key => $value) {
            $value = trim((string)$value);
            if ($value === '') {
                continue;
            }
            $ok = match ($key) {
                'store_id', 'category_id' => ctype_digit($value) && (int)$value >= 1 && (int)$value <= 100000,
                'days', 'cover_days' => ctype_digit($value) && (int)$value >= 1 && (int)$value <= self::MAX_DAYS,
                'period' => in_array($value, ['today', 'yesterday', 'last_7_days', 'last_30_days', 'this_month', 'last_month', 'this_year', 'last_year'], true),
                'increment_id' => (bool)preg_match('/^[A-Za-z0-9_-]{1,50}$/', $value),
                default => false,
            };
            if (!$ok) {
                throw new \InvalidArgumentException(in_array($key, ['days', 'cover_days'], true)
                    ? sprintf('Argument "%s" must be a whole number from 1 to %d.', $key, self::MAX_DAYS)
                    : sprintf('Argument "%s" has an invalid value.', $key));
            }
            $out[$key] = $value;
        }
        return $out;
    }
}
