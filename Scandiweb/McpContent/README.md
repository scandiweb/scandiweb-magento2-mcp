# Scandiweb_McpContent — Content-editing MCP tools for Magento 2

Adds content-management tools to the [`Scandiweb_Mcp`](https://packagist.org/packages/scandiweb/module-mcp)
server so a connected AI assistant can **view and edit** a store's content: CMS pages, CMS
blocks, catalog categories and products (including image upload), Hyvä liveview CMS content,
and Snowdog navigation menus.

This module contains **only tools**. Transport, authentication (Bearer / OAuth 2.1) and
access control are provided by `Scandiweb_Mcp` — see that module's README for how to connect
Claude, ChatGPT and other clients.

## Requirements

- `Scandiweb_Mcp` (the MCP server) — required.
- Magento **2.4.4+**, PHP 8.1–8.4.
- Optional platform integrations, each enabling one tool only when present:
  - **Hyvä CMS** (`hyva-themes/commerce-module-cms`) → `hyvacms` tool.
  - **Snowdog Menu** (`snowdog/module-menu`) → `snowdogmenu` tool.
  - The CMS page/block, category and product tools need only Magento core.

## Installation

```bash
bin/magento module:enable Scandiweb_McpContent
bin/magento setup:upgrade
bin/magento setup:di:compile   # production mode only
bin/magento cache:flush
```

The tools register themselves into the `Scandiweb_Mcp` tool pool and appear under
**System → User Roles → *(role)* → MCP Server → MCP Tools**. Grant a role the tools it may use
(a super-admin role has all of them).

## Tools

| Tool | Actions | Notes |
|---|---|---|
| `scandiweb_mcpcontent_cmspage` | list, get, create, update, delete | Native CMS pages; per-store-view scoping. |
| `scandiweb_mcpcontent_cmsblock` | list, get, create, update, delete | Native CMS blocks; per-store-view scoping. |
| `scandiweb_mcpcontent_category` | tree, get, create, update, delete, move, upload_image, assign_products | Category tree/menu; base64 image upload; global or per-store scope. |
| `scandiweb_mcpcontent_product` | list, get, create, update, delete, upload_image, remove_image | Products: default-Magento attribute whitelist (per-project attributes via di.xml), stock, websites/categories, media gallery. |
| `scandiweb_mcpcontent_hyvacms` | list, get, replace_text, set_content, set_liveview_enabled | Hyvä liveview content (the layer that renders on a Hyvä storefront). Requires Hyvä CMS. |
| `scandiweb_mcpcontent_snowdogmenu` | list_menus, get_menu, create/update/delete_menu, create/update/delete/move_node | Snowdog navigation menus & nodes. Requires Snowdog_Menu. |

Each tool's `tools/list` entry carries a full description and JSON input schema, so clients learn
how to call it. Every write is gated by the corresponding native Magento ACL
(e.g. `Magento_Cms::save`, `Magento_Catalog::categories`), and destructive/cascading deletes
require an explicit confirmation.

## Scope model (important)

- **CMS pages/blocks:** `store_id` is an array of store **assignments** (`[0]` = All Store Views).
- **Categories & products:** attributes are per-store-view; writes default to **All Store Views (0)**
  and accept a `store_id` for a per-view override.
- **Hyvä liveview content:** global (no per-store variant).

## Guidance docs

`etc/mcp/*.md` contain human-readable usage notes for each tool group (CMS, category, Hyvä,
Snowdog). They double as reference material for editors and AI operators.
