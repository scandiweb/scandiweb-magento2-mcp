# Scandiweb MCP for Magento 2

Connect AI assistants (Claude, ChatGPT, …) to a Magento 2 store over the
[Model Context Protocol](https://modelcontextprotocol.io) — letting them securely **view and
edit store content** through tools that respect Magento's admin permissions.

This repository bundles two modules:

| Module | Composer package | Purpose |
|---|---|---|
| **Scandiweb_Mcp** | `scandiweb/module-mcp` | The MCP server — `/mcp` JSON-RPC endpoint, Streamable HTTP transport, Bearer + OAuth 2.1 authentication, and a tool framework. **Magento-core dependencies only.** |
| **Scandiweb_McpContent** | `scandiweb/module-mcp-content` | Content-editing tools (CMS pages/blocks, categories and products + image upload, Hyvä liveview CMS, Snowdog menus) that register into the server. |

`Scandiweb_Mcp` runs on its own; `Scandiweb_McpContent` is optional and adds the content tools.
Full, module-specific documentation lives in each module:

- [`Scandiweb/Mcp/README.md`](Scandiweb/Mcp/README.md) — server, authentication, and **step-by-step instructions to connect Claude and ChatGPT**.
- [`Scandiweb/McpContent/README.md`](Scandiweb/McpContent/README.md) — the content-editing tools and their actions.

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
---

## Quick start

1. **Confirm the endpoint is live:**
   ```bash
   curl -s -X POST https://your-store.com/mcp \
     -H "Content-Type: application/json" \
     -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
   # → HTTP 401 with a WWW-Authenticate header = endpoint is up (authentication required).
   ```
2. **Grant permissions:** *System → User Roles → (role) → Role Resources → MCP Server → MCP Tools* —
   grant the tools the role may use (a super-admin role has them all).
3. **Connect a client:** see [`Scandiweb/Mcp/README.md`](Scandiweb/Mcp/README.md) —
   Claude Code (Bearer token) and the Claude / ChatGPT apps (OAuth) are covered step by step.

---

## Configuration

**Stores → Configuration → Scandiweb → MCP Server** — enable/disable, server name, allowed IPs,
OAuth options, and request logging. Full table in the server module's README.

---

## Repository layout

```
.
├── README.md            # this file — overview + install
├── LICENSE              # Open Software License 3.0
└── Scandiweb/
    ├── Mcp/             # scandiweb/module-mcp — MCP server, auth, tool framework
    └── McpContent/      # scandiweb/module-mcp-content — content-editing tools
```

The `Scandiweb/` directory mirrors Magento's `app/code/Scandiweb/`, so a manual install is a
straight copy.

---

## Security

Every tool call runs as an authenticated Magento admin user and is gated by that user's **role
ACL** — the AI can only do what the role allows. Prefer a dedicated, least-privilege admin role
for AI access, keep token lifetimes short, and use the *Allowed IP Addresses* setting where the
client's egress IP is known. See the server module's README for details.

---

## License

[Open Software License 3.0 (OSL-3.0)](https://opensource.org/licenses/OSL-3.0). See [LICENSE](LICENSE).

© 2026 Scandiweb, Inc — https://scandiweb.com
