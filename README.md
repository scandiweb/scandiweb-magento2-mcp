# Scandiweb MCP for Magento 2

Connect AI assistants (Claude, ChatGPT, …) to a Magento 2 store over the
[Model Context Protocol](https://modelcontextprotocol.io) — letting them securely **view and
edit store content** through tools that respect Magento's admin permissions.

This repository bundles two modules:

| Module | Composer package | Purpose |
|---|---|---|
| **Scandiweb_Mcp** | `scandiweb/module-mcp` | The MCP server — `/mcp` JSON-RPC endpoint, Streamable HTTP transport, OAuth 2.1 authentication with MCP-only access tokens, and a tool framework. **Magento-core dependencies only.** |
| **Scandiweb_McpContent** | `scandiweb/module-mcp-content` | Content-editing tools (CMS pages/blocks, categories and products + image upload, Hyvä liveview CMS, Snowdog menus) that register into the server. |

`Scandiweb_Mcp` runs on its own; `Scandiweb_McpContent` is optional and adds the content tools.
Module-specific documentation:

- [`Scandiweb/Mcp/README.md`](Scandiweb/Mcp/README.md) — server, authentication, endpoint
  reference, and **step-by-step instructions to connect Claude and ChatGPT**.
- [`Scandiweb/McpContent/README.md`](Scandiweb/McpContent/README.md) — content-tools module
  (install, optional platform dependencies, guidance docs).

---

## Features

### Example

A single prompt in Claude, using the CMS and category tools, end to end:

> "Create a Black Friday 2026 landing page using Magento CMS MCP. Make it genuinely great -
> research current landing page best practices first, no emojis. Add it to the main nav right
> after 'Sale', using whatever fallback works if Snowdog Menu isn't available."

Claude researches current landing page conventions, then creates a CMS block, a CMS page, and
a nav entry via `scandiweb_mcpcontent_cmsblock`, `scandiweb_mcpcontent_cmspage`, and
`scandiweb_mcpcontent_category` — no manual admin work required.

<p align="center">
  <img src="assets/screenshots/black-friday-chat.png" width="45%" alt="Claude building the landing page via Magento CMS MCP" />
  <img src="assets/screenshots/black-friday-page.png" width="45%" alt="Resulting Black Friday landing page live on the storefront" />
</p>

### The MCP server (Scandiweb_Mcp)

- **Standard MCP endpoint** — a single JSON-RPC 2.0 endpoint at `POST /mcp` speaking the MCP
  *Streamable HTTP* transport (`initialize`, `tools/list`, `tools/call`), compatible with
  Claude Code, Claude Desktop / claude.ai, ChatGPT, and any other MCP client.
- **OAuth 2.1 authentication** (Authorization Code + mandatory PKCE, dynamic client
  registration, discovery via `/.well-known/*`) — automatic for Claude, Claude Code and ChatGPT:
  paste the URL, sign in to Magento admin, click Authorize. It issues an **MCP-only access
  token**: opaque, time-limited, revocable from the admin, and useless against Magento's REST
  or GraphQL APIs. Authorizations can only be sent to an admin-configured list of redirect
  hosts.
- **Magento admin tokens as Bearer** — supported as an explicit opt-in (off by default), for
  clients that cannot use OAuth.
- **Native access control** — every tool is a resource in Magento's admin **role ACL**
  (*System → User Roles → MCP Server → MCP Tools*); a tool call succeeds only if the
  authenticated admin's role holds it. The AI can never do more than the role allows.
- **Self-describing tools** — each tool's `tools/list` entry carries a full description and
  JSON input schema, so connected clients discover exactly how to call it.
- **Extensible tool framework** — add your own tools by implementing one interface and
  registering them via `di.xml`; ACL entries are generated automatically.
- **Operational controls** — off until enabled, IP allowlist with CIDR ranges covering every
  endpoint, OAuth consent screen that shows where access is being sent, admin grids to list and
  revoke tokens and clients, and an audit log of every tool call
  (`var/log/scandiweb_mcp.log`, on by default).
- **Zero third-party dependencies** — Magento core only.

Built-in tool:

| Tool | Purpose |
|---|---|
| `scandiweb_mcp_whoami` | Return the authenticated admin id/role — a connection smoke test. |

### Content-editing tools (Scandiweb_McpContent)

| Tool | Actions | What the AI can do |
|---|---|---|
| `scandiweb_mcpcontent_cmspage` | list, get, create, update, delete | Native CMS pages — content, layout, meta fields; per-store-view scoping (the reliable store scoping the generic REST API lacks). |
| `scandiweb_mcpcontent_cmsblock` | list, get, create, update, delete | Native CMS blocks; per-store-view scoping. Flags blocks whose storefront output is overridden by Hyvä liveview. |
| `scandiweb_mcpcontent_category` | tree, get, create, update, delete, move, upload_image, assign_products | Category tree / storefront menu — create, edit, re-parent; upload a base64 image (e.g. AI-generated) straight into the category; link product SKUs. |
| `scandiweb_mcpcontent_product` | list, get, create, update, delete, upload_image, remove_image, attribute_options | Products — filtered/paginated listing, default-Magento attribute whitelist (extend per project via `di.xml`), stock (qty / in-stock), websites & categories, media gallery with image roles, select-attribute option lookup. |
| `scandiweb_mcpcontent_hyvacms` | list, get, replace_text, set_content, set_liveview_enabled | Hyvä liveview CMS content — the layer that actually renders on a Hyvä storefront. Exact-string or per-node text replacement, full component-tree writes, draft/published targeting. Requires Hyvä CMS. |
| `scandiweb_mcpcontent_snowdogmenu` | list_menus, get_menu, create/update/delete_menu, create/update/delete/move_node | Snowdog navigation menus & nodes (category, product, CMS page/block, custom-URL links…) — the generic REST API can only read these. Cache is cleaned automatically. Requires Snowdog_Menu. |

Highlights:

- **Image upload built in** — categories and products accept base64 images (including `data:`
  URIs), so an assistant can generate an image and publish it in one step.
- **Safe by design** — every write is gated by the corresponding native Magento ACL
  (e.g. `Magento_Cms::save`, `Magento_Catalog::categories`), and destructive/cascading deletes
  require an explicit `confirm=true`.
- **Hyvä-aware** — on Hyvä stores, pages/blocks with liveview enabled render Hyvä content, not
  the native `content` field; the CMS tools flag this and the `hyvacms` tool edits what
  visitors actually see.
- **Optional integrations degrade gracefully** — the Hyvä and Snowdog tools appear only when
  those platforms are installed; everything else needs Magento core alone.

### Scope model

- **CMS pages/blocks:** `store_id` is an array of store **assignments** (`[0]` = All Store Views).
- **Categories & products:** attributes are per-store-view; writes default to
  **All Store Views (0)** and accept a `store_id` for a per-view override.
- **Hyvä liveview content:** global (no per-store variant).

---

## Requirements

- Magento **2.4.4+** (uses Magento's JWT user tokens) — PHP 8.1–8.4.
- The store must be reachable over **HTTPS** at a public host (MCP clients reject non-HTTPS remote
  servers; localhost is the only exception). `web/secure/base_url` must be that public host.

---

## Installation

From a checkout of this repository, copy the module tree into your Magento installation:

```bash
cp -R Scandiweb <magento-root>/app/code/

cd <magento-root>
bin/magento module:enable Scandiweb_Mcp Scandiweb_McpContent
bin/magento setup:upgrade
bin/magento setup:di:compile         # production mode only
bin/magento cache:flush
```

The server is **disabled after installation** — no endpoint responds until you enable it:

```bash
bin/magento config:set scandiweb_mcp/general/enabled 1
bin/magento config:set scandiweb_mcp/oauth/enabled 1
bin/magento cache:flush
```

Upgrading an existing installation? Read
[Upgrading from an earlier version](Scandiweb/Mcp/README.md#upgrading-from-an-earlier-version)
first: defaults and the token model changed.

---

## Quick start

1. **Confirm the endpoint is live:**
   ```bash
   curl -s -X POST https://your-store.com/mcp \
     -H "Content-Type: application/json" \
     -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
   # → HTTP 401 with a WWW-Authenticate header = endpoint is up (authentication required).
   # → HTTP 404 = the MCP server is not enabled yet.
   ```
2. **Grant permissions:** *System → User Roles → (role) → Role Resources → MCP Server → MCP Tools* —
   grant the tools the role may use (a super-admin role has them all).
3. **Check the redirect allowlist:** *Stores → Configuration → Scandiweb → MCP Server → OAuth 2.1 →
   Allowed Redirect Hosts* — keep only the AI services you connect.
4. **Connect a client:** see [`Scandiweb/Mcp/README.md`](Scandiweb/Mcp/README.md) —
   Claude Code, the Claude apps and ChatGPT (all via OAuth) are covered step by step.

---

## Configuration

**Stores → Configuration → Scandiweb → MCP Server** — enable/disable, server name, allowed IPs,
OAuth options (redirect hosts, token lifetime, registration limits), and the audit log. Full
table in the server module's README. Issued tokens and registered clients are managed under
**System → MCP Server**.

---

## Repository layout

```
.
├── README.md            # this file — overview, features, install
├── LICENSE              # Open Software License 3.0
├── phpunit.xml.dist     # standalone unit-test runner (see dev/tests/unit/bootstrap.php)
└── Scandiweb/
    ├── Mcp/             # scandiweb/module-mcp — MCP server, auth, tool framework
    └── McpContent/      # scandiweb/module-mcp-content — content-editing tools
```

The `Scandiweb/` directory mirrors Magento's `app/code/Scandiweb/`, so a manual install is a
straight copy.

---

## Security

Every tool call runs as an authenticated Magento admin user and is gated by that user's **role
ACL** — the AI can only do what the role allows.

- Use a **dedicated admin user with a least-privilege role** for AI access, never a super-admin.
- The CMS and Hyvä tools let the connected AI **write raw HTML and JavaScript to the storefront**.
  That is by design, and it makes **prompt injection** a real risk: text hidden in a page or
  document the AI reads can try to steer it into publishing attacker-supplied markup. Grant
  content tools only where needed and review changes — the audit log records every call.
- OAuth access tokens work on `/mcp` only and can be revoked under *System → MCP Server*. Keep
  the redirect-host allowlist short and read the consent screen before approving.
- Use *Allowed IP Addresses* where the client's addresses are known, and keep the module disabled
  when no integration is in use.

See the [server module's README](Scandiweb/Mcp/README.md#security) for the full list.

---

## License

[Open Software License 3.0 (OSL-3.0)](https://opensource.org/licenses/OSL-3.0). See [LICENSE](LICENSE).

© 2026 Scandiweb, Inc — https://scandiweb.com
