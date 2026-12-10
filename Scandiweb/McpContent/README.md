# Scandiweb_McpContent — Content-editing MCP tools for Magento 2

Adds content-management tools to the [`Scandiweb_Mcp`](https://packagist.org/packages/scandiweb/module-mcp)
server so a connected AI assistant can **view and edit** a store's content: CMS pages, CMS
blocks, catalog categories and products (including image upload), Hyvä liveview CMS content,
and Snowdog navigation menus.

This module contains **only tools**. Transport, authentication (OAuth 2.1) and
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

This module registers six tools: `scandiweb_mcpcontent_cmspage`, `scandiweb_mcpcontent_cmsblock`,
`scandiweb_mcpcontent_category`, `scandiweb_mcpcontent_product`, `scandiweb_mcpcontent_hyvacms`
and `scandiweb_mcpcontent_snowdogmenu`.

The **full feature overview — every tool, its actions, capability highlights, and the
store-scope model — lives in the [repository root README](../../README.md#features).**

Each tool's `tools/list` entry carries a full description and JSON input schema, so clients learn
how to call it. Every write is gated by the corresponding native Magento ACL
(e.g. `Magento_Cms::save`, `Magento_Catalog::categories`), and destructive/cascading deletes
require an explicit confirmation.

## Security notes

- **The CMS and Hyvä tools publish raw HTML and JavaScript.** Whatever the connected AI writes
  into a page, block or Hyvä component is served to storefront visitors. That is the point of the
  tools, and also why a **prompt injection** matters: instructions hidden in content the AI reads
  can try to make it publish markup an attacker chose. Give these tools only to a dedicated admin
  user whose role holds nothing else, and review changes — every call is in the server's audit
  log (`var/log/scandiweb_mcp.log`).
- **Category `upload_image`** only sets attributes whose input type is *image*, and always stores
  the file under a unique name, so it cannot overwrite another attribute or an existing file.
- **Error messages** returned to the client are limited to Magento's own user-facing messages.
  Anything else is logged on the server and replaced by a reference.
- Tool calls run with the admin area code emulated but through the storefront entry point; see
  ["How tool calls execute"](../Mcp/README.md#how-tool-calls-execute) if your project has save
  logic declared only for the admin area.

## Guidance docs

`etc/mcp/*.md` contain human-readable usage notes for each tool group (CMS, category, Hyvä,
Snowdog). They double as reference material for editors and AI operators.
