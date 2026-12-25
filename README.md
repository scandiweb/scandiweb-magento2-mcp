# Scandiweb AI Connector for Magento

**Quick setup in 5 steps: [docs/SETUP.md](docs/SETUP.md).**

Connects AI assistants (Claude, ChatGPT and other MCP clients) to a Magento 2 / Adobe Commerce store.
The AI works **as the admin who connected**, with that admin's role.

- **Reads** run immediately.
- **Changes** are only proposed. A person approves them in Magento admin or in the chat, and then they are applied.
- **Every call is logged.**

- Package: `scandiweb/module-mcp` (module `Scandiweb_Mcp`), version 2.4.9
- Requirements:
  - Magento Open Source / Adobe Commerce 2.4.4 or newer. Tested on 2.4.4-p13 and 2.4.5-p14 (Open Source, PHP 8.1), 2.4.7-p10 (B2B, PHP 8.2) and 2.4.9 (PHP 8.5).
  - PHP 8.1+.
- MCP: Streamable HTTP (JSON responses), protocol 2025-11-25 / 2025-06-18 / 2025-03-26. OAuth 2.1 with PKCE.

## How it works

```
AI client ──OAuth (admin login + consent)──▶ /rest/V1/mcp  (Magento webapi_rest area)
                                               │ token → admin user → Magento ACL of that role
                                               ├─ read tools ───────────────▶ result (PII masked by role)
                                               └─ change tools ─▶ proposal ─▶ approve (admin / chat) ─▶ apply
                                                                                 conflict check, undo, audit
```

- **The endpoint runs inside Magento's REST area.** So Magento's own permission plugins apply, e.g. "Edit Product Design".
- **Tokens are ours.** They are random and stored as SHA-256 hashes, with a 1-hour access token and a rotating 30-day refresh. They work only on `/rest/V1/mcp`, never as Magento API tokens.
- **Checks on each tool call, in this order:**
  1. scope (`mcp:read` / `mcp:write`)
  2. *Use the AI connector* permission
  3. the tool's Magento ACL
  4. write gate
  5. argument schema
  6. rate limit (60/min per token)
  7. audit

## Install

The module is installed from its public GitHub repository (it is not on Packagist):

```bash
composer config repositories.scandiweb-mcp vcs https://github.com/scandiweb/scandiweb-magento2-mcp
composer require scandiweb/module-mcp:^2.4      # or copy to app/code/Scandiweb/Mcp
bin/magento module:enable Scandiweb_Mcp
bin/magento setup:upgrade
bin/magento setup:di:compile                    # production mode
bin/magento cache:flush
```

After install everything is **on**: the connector, proposals (every change waits for approval), approving your own proposals in chat (the AI client asks you first), the REST bridge for every route the admin role may use (writes are proposals too), sign-in with a metadata URL and self-registration for Claude, ChatGPT and Copilot, usage reporting, the rate limit and the audit log. The configuration page shows only the switches a store owner decides on; the rest are under *Advanced settings* below. Nobody connects without an admin login, the *Use the AI connector* role permission and clicking **Allow**.

Releases are git tags on `master` (`v2.4.2`, …), so `composer update scandiweb/module-mcp` picks up fixes. Settings, clients and tokens live in the store's database and are kept across updates.

### Web server: `/.well-known`

AI clients discover the login through these two URLs:
- `https://<store>/.well-known/oauth-protected-resource`
- `https://<store>/.well-known/oauth-authorization-server`

Magento's stock `nginx.conf.sample` passes them to Magento. Some setups serve `/.well-known/` as static files only: Create Magento App, and many hosts that do this for SSL certificates. On those, add this rule **before** the existing `/.well-known/` block:

```nginx
location ~ ^/\.well-known/(oauth-authorization-server|oauth-protected-resource|openid-configuration) {
    rewrite ^ /index.php last;
}
```

Check: `curl https://<store>/.well-known/oauth-protected-resource` returns JSON.

Claude connects from Anthropic's cloud, so the store needs a public HTTPS address on port 443.

### CDN, firewall and geo-redirects (Fastly, Cloudflare, Adobe Commerce Cloud)

AI apps sign in and call the store from their own servers, not from the admin's browser. A CDN or firewall rule that redirects, challenges or caches those requests stops the connection after the admin clicks **Allow** (Claude shows "couldn't finish connecting"). Make sure these paths are passed to Magento unchanged, for every visitor and on the first visit:

- `/.well-known/` (sign-in discovery)
- `/scandiweb_mcp/` (sign-in, token and client registration)
- `/rest/V1/mcp` (the connector itself)

**Connect AI → Check connection** in the admin tests these addresses and names what blocks them (password page, bot check, firewall, redirect, missing `Authorization` header). It runs from the store's own server, so a rule that blocks only outside visitors does not show there.

A hosting password on a staging store blocks AI apps too, because they cannot type it: open the three paths above without it (ReadyMage: Portal → Access → Password Protection → Public paths).

Concretely: no geo-redirect or store-switch redirect, no bot challenge or CAPTCHA, no caching, and the `Authorization` header passed through. Example on Adobe Commerce Cloud (Fastly): a custom VCL that redirects first visits to a country store must exclude these paths, e.g. `req.url.path !~ "(media|static|rest|graphql|admin|.well-known|scandiweb_mcp)"`.

## Set up

1. **Stores → Configuration → Scandiweb → Scandiweb AI Connector for Magento → Connector endpoint → Accept AI connections = Yes.**
2. **Admin roles** (System → User Roles → Role Resources → *Scandiweb AI Connector for Magento*):

   | Resource | Allows |
   |---|---|
   | Use the AI connector | connecting and using tools at all |
   | See unmasked customer data through AI | real emails, names, phones, addresses (otherwise masked) |
   | Review and approve AI-proposed changes | the *AI proposed changes* screen |
   | Approve own AI-proposed changes in chat | `change_apply` (only if chat approval is switched on) |
   | Manage AI clients and tokens | the *AI clients and tokens* screen |
   | View AI audit log | the *AI requests not supported yet* screen |

   Each tool also needs the normal Magento permission for its area, e.g. *Catalog → Products* or *Sales → Orders → View*.

   **Adobe Commerce role scopes:** roles limited to some websites work: they see and change only their own websites and store views. The REST bridge and the admin grids work for them too: rows of other websites are left out, changes must stay in their websites, and data that does not say which website it belongs to is refused. Tools that cannot be limited (store health, extension records, Hyvä CMS, Snowdog menus) are hidden for them with the reason.
3. **Register the AI client** (Scandiweb → Scandiweb AI Connector for Magento → Connect AI → **Connections and clients**):
   - Claude: redirect URI `https://claude.ai/api/mcp/auth_callback`
   - Claude Code: `http://localhost:<port>/callback`, used with `claude mcp add --transport http --client-id <id> --callback-port <port> …`

   or with the CLI:

   ```bash
   bin/magento scandiweb:mcp:client:create --name=Claude --redirect-uri=https://claude.ai/api/mcp/auth_callback --scope=mcp:read
   bin/magento scandiweb:mcp:client:list
   bin/magento scandiweb:mcp:client:scopes <client_id> mcp:read mcp:write
   bin/magento scandiweb:mcp:client:revoke <client_id>
   ```

   Optional: **CIMD** (Security → *Allow AI clients that sign in with a metadata URL*) lets Claude or ChatGPT use their default sign-in without a registered client. It is on by default; switch it off if only registered clients may connect, which makes consent-phishing links harder. Client documents are fetched only from the allowed hosts, over https.
4. **Connect from the AI client.**
   - Use the MCP URL `https://<store>/rest/V1/mcp`.
   - In Claude: *Customize → Connectors → Add custom connector* → URL → *Sign-in method: OAuth → Your own OAuth client* → client ID. On Team/Enterprise only an Owner can add a custom connector.
   - The browser opens the Magento admin login and then the consent screen. The consent screen shows the client name, **the host the access goes to**, the scopes and the admin's role.

### Microsoft Copilot

Copilot Studio connects with *Dynamic discovery*: it reads `/.well-known/oauth-authorization-server`, registers itself at `registration_endpoint` (RFC 7591, setting *Allow AI apps to register themselves*, on by default, 10 per hour per address) and signs in with its client secret plus PKCE. Self-registered clients are listed in *AI clients and tokens* and can be revoked. Admins can also give any client a secret (*issue a client secret* / *Add secret*) for apps that use Manual OAuth settings. Clients without a secret keep working with PKCE only.

## Tools

Read tools (R) run immediately. Change tools (W) need scope `mcp:write` and *Let the AI propose store changes*, and they only create proposals.

| Tool | | What it does |
|---|---|---|
| `store_info` | R | websites, store views, currencies, Magento version |
| `whats_new` | R | what the latest versions brought, only what works in this store and for this role, and checks that give useful suggestions |
| `catalog_product_search` / `_get` / `_stats` | R | find products, details (prices with currency and price scope, stock, attributes), counts by status/type/visibility |
| `catalog_category_tree` | R | category tree |
| `catalog_category_get` | R | up to 50 categories with SEO texts, All Store Views and per store view (own value or "use default"), Page Builder flag and plain text |
| `sales_order_search` / `_get` / `_stats` | R | orders; counts and revenue by status/day/month/store, one currency per row |
| `customer_search` / `_get` | R | customers, masked unless the role has the PII permission |
| `cms_page_list` / `_get`, `cms_block_list` / `_get` | R | CMS content |
| `config_get` | R | Stores → Configuration values by path or section; secrets never shown |
| `api_routes_search`, `api_get` | R | REST bridge: find and call any allowed GET route |
| `admin_grid_list`, `admin_grid_read` | R | admin grids of any module (UI component listings), also of extensions without an API: columns, filters, sorting, search. Part of the REST bridge switch; the allowed routes can limit them (`GET /V1/admin-grid/<grid name>`) |
| `record_type_list`, `record_read`, `record_propose` | R / W | records of extensions that have a repository class but no REST route: find, read, and create, update or delete with approval. Changing is off for every record type until its name is added in Configuration → REST bridge → "Records the AI may propose changes to". Needs a full-access admin role, because a repository does not say which permission it needs. Updates and creates can be reverted, deletes cannot. Part of the REST bridge switch; the allowed routes can limit them (`GET /V1/admin-record/<record name>`) |
| `change_list` | R | my proposed changes and their status |
| `request_capability` | R | records something users asked for that no tool can do |
| `catalog_product_update` | W | propose: name, URL key (All Store Views; 301 from the old URL if the store setting is on), prices, special price and dates, enabled, descriptions, meta, plus configured extra attributes |
| `catalog_product_rule_update` | W | propose a change to all products that match conditions, e.g. "prices in category 12 −10%, ending in .99"; the store finds the products and works out the prices; up to 500 per proposal, more in parts; one Revert per part |
| `catalog_category_bulk_update` | W | propose category texts and meta for up to 200 category × store view rows; one approval, one Revert; HTML and Page Builder warnings |
| `cms_page_update`, `cms_block_update` | W | propose CMS changes |
| `config_update` | W | propose configuration changes, one per setting and scope |
| `customer_update`, `customer_address_update`, `customer_create`, `customer_address_add`, `customer_address_delete`, `customer_delete` | W | propose customer name, email, group, date of birth, newsletter and address changes, new customers and addresses, deleting addresses (revertible) and accounts (not revertible); needs the PII permission |
| `sales_order_address_update` | W | propose a change to an order's billing or shipping address (needs the PII permission) |
| `url_rewrite_search` | R | URL rewrites and redirects, filtered by path, type, store view |
| `url_rewrite_create`, `url_rewrite_update`, `url_rewrite_delete` | W | propose custom redirects (301/302) and changes to them; product, category and CMS rewrites stay Magento's |
| `promo_catalog_rule_create`, `promo_catalog_rule_delete` | W | propose a new catalog price rule (SKUs and/or categories) or deleting one; applied like Save and Apply (not on Content Staging stores) |
| `catalog_product_links` | W | propose the related, up-sell and cross-sell products of a SKU: add, remove or replace, in the given order |
| `catalog_attribute_option_add` | W | propose new options for a dropdown or multiselect product attribute; Revert deletes them while no product uses them |
| `catalog_review_list` | R | product reviews by status or SKU; reviewer names hidden or masked |
| `catalog_review_update` | W | propose approving or hiding a review |
| `report_dead_stock` | R | products in stock that were not ordered in the last N days, with stock value |
| `seo_sitemap_generate` | W | propose generating the XML sitemaps set up in Marketing → Site Map |
| `api_propose` | W | REST bridge: propose any allowed POST/PUT/DELETE call |
| `change_apply` | W | approve or reject my proposal in chat (only if enabled) |

Tool annotations (`readOnlyHint`, `destructiveHint`) are set. MCP clients use them to ask the person before running a destructive tool.

## Changes and approval

- **A proposal stores the exact before/after.** Nothing changes until approval.
- **Approve in admin:** Scandiweb → Scandiweb AI Connector for Magento → Connect AI → **AI proposed changes**, or the review link the AI shows. The page has Approve / Reject, and **Revert** for applied changes.
- **Approve in chat:** Configuration → *Approving AI changes* → *Allow approving in chat*.
  - Only the admin who proposed the change can approve it, through the same connection.
  - It relies on the AI client asking the person before it runs `change_apply`; the server cannot prove a human clicked.
  - For certainty keep it off.
- **Conflict check:** before applying, the store checks that nobody changed the same fields since the proposal. Revert checks that nobody changed them after the apply.
- **What can be changed with field-level undo:**
  - product fields (store-view scope; price per website when price scope is website);
  - extra product attributes listed in *Additional product attributes*. Allowed types: text, textarea, price, weight, yes/no, dropdown, date. System, design, URL and media attributes are always refused;
  - CMS pages and blocks;
  - configuration settings: simple fields only, no secrets, never the sections `scandiweb_mcp`, `admin`, `web`, `dev`, `system`, `oauth`, `webapi`, `twofactorauth`, `crontab`, `cron`, `security`, `trans_email`, `contact`, `smtp` (or any SMTP/mailer section); in `payment` and `carriers` only titles, on/off, sort order, order totals, prices and fees, never bank details, gateway mode or URLs; never email copy-to, recipient or sender fields.
- **REST bridge** (on by default for every route, `* *`; change it under *Advanced settings*):
  - Any REST route of any installed module, if the store allows it in *Allowed routes* (e.g. `GET *`, `POST /V1/salesRules`).
  - It runs as the approving admin, with the route's own ACL.
  - Writes are proposals. What can be undone depends on the call, and the proposal says it:
    - **PUT:** when a GET route returns the same record, the proposal shows the values before and after. The store checks for later edits before applying and before Revert. If Magento resets fields that were not sent, they are listed and Revert puts them back too. In a single store view there is before/after but no Revert.
    - **DELETE:** a copy is kept, and Revert creates simple records (tax rates, customer groups, CMS pages, cart rules) again with a new id. Products, categories, customers and orders cannot be restored.
    - **POST:** no automatic undo; reverse it with another call.
  - Magento's own rules still apply. Example: `POST /V1/coupons` adds a coupon with your own code, but on a rule with auto generation the coupon needs `type: 1`, and the usage limits always come from the rule, not from the coupon body.
  - Integration and token, admin user, 2FA, customer-own, guest, bulk/async and event/webhook routes are always blocked.

## Usage reporting (optional)

*Usage reporting to scandiweb*, on by default, to `https://ai-reports.scandiweb.com/ingest`; switch it off in the same section to send nothing. On its first report the store registers itself: it sends its base URL, module and Magento versions and a key it makes itself (kept encrypted). Reports are accepted once scandiweb approves the store; until then they stay in the store and are sent later. *Send report now* in the same section tests it without shell access. Every 15 minutes the store sends to the collector URL:
- counts of tool calls by tool, status and duration;
- error types;
- *not supported yet* requests;
- module and Magento versions.

It never sends tool arguments, results or customer data. Requests are HMAC-signed with the store key. The reply may carry a **signed policy** from scandiweb (`disabled` → the endpoint returns 503, `read_only` → no proposals or approvals). An unsigned or wrongly signed policy is ignored.

Run manually: `bin/magento scandiweb:mcp:telemetry:send`.

Stores that still report to the first, temporary server move to the default one by themselves during `bin/magento setup:upgrade` (from 2.4.5); any other saved address is kept.

**Moving to another server:** `bin/magento scandiweb:mcp:telemetry:setup` connects the store to the default server above (`--endpoint=https://…` for another one). It drops the old server's address and key, registers again and sends the first report. If the server does not answer or refuses the store, the old settings come back.

## Advanced settings

*Stores → Configuration → Scandiweb → Scandiweb AI Connector for Magento* shows only: Accept AI connections, Keep customer data away from the AI, Let the AI propose store changes, Allow approving in chat, Usage reporting and *Send report now*. Everything else keeps its default and is changed from the command line (`bin/magento config:set <path> <value>`, then `bin/magento cache:clean config`):

| Path (`scandiweb_mcp/…`) | Default | What it does |
|---|---|---|
| `api_bridge/enabled` | `1` | REST bridge on/off |
| `api_bridge/allowed_routes` | `* *` | One rule per line: method (or `*`) and URL pattern, e.g. `GET *`, `POST /V1/salesRules` |
| `approval/all_product_attributes` | `1` | The AI may propose the store's own product attributes (text, text area, price, weight, yes/no, dropdown, date) |
| `approval/extra_product_attributes` | empty | Further attribute codes (when the line above is off, or for non-store attributes), one per line |
| `approval/image_hosts` | empty | Hosts the AI may add product and category images from; also set on the Connect AI page |
| `security/browser_origins` | empty | Web pages allowed to call the connector from a browser |
| `security/cimd_enabled` | `1` | Sign-in with a metadata URL (Claude, ChatGPT) |
| `security/cimd_hosts` | `claude.ai`, `claude.com`, `chatgpt.com` | Hosts allowed for metadata-URL sign-in |
| `security/dcr_enabled` | `1` | Self-registration (Microsoft Copilot) |
| `security/access_token_ttl` | `3600` | Access token lifetime, seconds |
| `security/refresh_token_ttl` | `2592000` | Refresh token lifetime, seconds (30 days) |
| `throttle/active`, `throttle/calls_per_minute` | `1`, `60` | Tool calls per connection per minute. `throttle/active` also limits the public sign-in addresses, per IP and minute: 30 sign-in starts, 60 failed token requests |
| `audit/enabled`, `audit/keep_days` | `1`, `90` | Audit log and how long it is kept |
| `telemetry/endpoint` | `https://ai-reports.scandiweb.com/ingest` | Collector URL for usage reporting; change it with `scandiweb:mcp:telemetry:setup` |
| `telemetry/key` | empty | Store key; a store without one registers itself. Set by hand with `bin/magento config:set scandiweb_mcp/telemetry/key <key>` (stored encrypted) |

## Audit and data

- `scandiweb_mcp_audit`: every tool call (admin, client, tool, status, duration, PII-redacted arguments). Kept 90 days by default (cron `scandiweb_mcp_purge`).
- `scandiweb_mcp_change`: proposals with before/after, decision, result.
- `scandiweb_mcp_capability_request`: *not supported yet* requests (PII-redacted).
- Errors with details go to `var/log/scandiweb_mcp.log`. Clients only see `Internal error (ref …)`.

## Security notes

- **Customer data stays in the store by default.** *Keep customer data away from the AI* (Configuration → Customer data, on by default) overrides every admin role, full administrators included:
  - Customer names, emails, phone numbers, addresses (only the country is left), order comments and text typed into product options are removed from order tools, change history and REST bridge results.
  - The customer tools, `sales_order_address_update` and `health_log_read` (names in free text cannot be recognised) are not offered.
  - The REST bridge refuses routes about people (customers, carts, quotes, addresses, newsletter, companies, reviews, returns, gift messages, wishlists) and third-party routes near orders or people.
  - Order numbers, dates, totals, items, status, country and reports stay. The AI cannot change this setting. It does not cover what a person types into the chat, or personal details someone wrote into product or CMS texts.
  - Off: the admin role decides, through *See unmasked customer data through AI*; other roles get masked values.
- Defaults: connector on, proposals on, chat approval on, REST bridge on (every route the admin's role allows, writes as proposals), CIMD and self-registration on, usage reporting on. Each can be switched off (see *Advanced settings*).
- MCP tokens are rejected by Magento's REST, GraphQL and SOAP APIs; they work only on `/rest/V1/mcp`.
- A foreign browser `Origin` is rejected (403). Origins listed in *Web pages that may call the connector* get CORS headers for exactly that origin (preflight answered, never `*`, no credentials). Tokens in the URL are ignored.
- The consent screen needs an admin login. Its approve POST is protected by the admin form key.
- Before enabling writes on a client store, have a senior developer review the configuration and the allowed routes.

## Development

- Unit tests: `MAGENTO_ROOT=/path/to/magento /path/to/magento/vendor/bin/phpunit -c phpunit.xml.dist`.
- `bin/stdio-bridge.php`: lets a stdio-only MCP host (a Claude Desktop config file) use the HTTP endpoint with a stored token.

## License

[Open Software License 3.0 (OSL-3.0)](https://opensource.org/licenses/OSL-3.0). See [LICENSE.txt](LICENSE.txt).

© 2026 Scandiweb, Inc. https://scandiweb.com
