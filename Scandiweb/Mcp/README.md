# Scandiweb_Mcp — MCP Server for Magento 2

A self-contained [Model Context Protocol](https://modelcontextprotocol.io) (MCP) server for
Magento 2. It lets AI assistants (Claude, ChatGPT, …) securely **view and edit store data**
through admin-permission-gated *tools*, over a standard MCP endpoint.

**Zero third-party dependencies** — Magento core only. Authentication and access control
reuse Magento's own mechanisms (admin tokens, ACL), so there is no parallel user/token store
to manage.

---

## Contents

- [How it works](#how-it-works)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Authentication](#authentication)
- [Connecting AI tools](#connecting-ai-tools)
  - [Claude Code (CLI)](#claude-code-cli)
  - [Claude Desktop / claude.ai (app)](#claude-desktop--claudeai-app)
  - [ChatGPT](#chatgpt)
- [Available tools](#available-tools)
- [Adding your own tool](#adding-your-own-tool)
- [Endpoint reference](#endpoint-reference)
- [Security](#security)
- [Troubleshooting](#troubleshooting)

---

## How it works

- A single JSON-RPC 2.0 endpoint at **`POST /mcp`** speaks the MCP *Streamable HTTP* transport
  (`initialize`, `tools/list`, `tools/call`).
- Every request authenticates as a **Magento admin user**; a tool call is only allowed if that
  admin's **role** holds the tool's ACL resource. The AI can therefore never do more than the
  admin role you grant it.
- Two authentication methods are supported and both resolve to a **native Magento admin token**:
  - **Bearer token** — best for CLI clients (e.g. Claude Code).
  - **OAuth 2.1** (Authorization Code + PKCE, with dynamic client registration) — used by the
    Claude and ChatGPT desktop/web apps.

```
AI client ──HTTPS──▶  https://your-store.com/mcp        (JSON-RPC: initialize / tools/list / tools/call)
                       ├─ Bearer: Authorization: Bearer <Magento admin token>
                       └─ OAuth:  /.well-known/*  →  /mcp/oauth/{register,authorize,token}
                                   (admin login + consent) ──▶ mints a Magento admin token
```

---

## Requirements

- Magento **2.4.4+** (uses Magento's JWT user tokens) — PHP 8.1–8.4.
- The store must be reachable over **HTTPS** at a public host. MCP clients reject non-HTTPS
  remote servers (localhost is the only exception).
- `web/secure/base_url` (or unsecure) must be the **public host** clients connect to — the OAuth
  discovery documents and the admin consent redirect are built from it.

> Content-editing tools are provided by **separate companion modules** that register into this
> server. Some target optional platforms (e.g. Hyvä CMS, Snowdog Menu) and activate only when
> those are installed; the MCP server itself requires none of them.

---

## Installation

```bash
# 1. Place the module at app/code/Scandiweb/Mcp (or require via composer)
bin/magento module:enable Scandiweb_Mcp
bin/magento setup:upgrade
# production mode only:
bin/magento setup:di:compile
bin/magento cache:flush
```

Verify it is serving:

```bash
curl -s -X POST https://your-store.com/mcp \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
# → 401 with a WWW-Authenticate header (auth required) = the endpoint is live.
```

---

## Configuration

**Stores → Configuration → Scandiweb → MCP Server**

| Setting | Path | Default | Notes |
|---|---|---|---|
| Enable MCP Server | `scandiweb_mcp/general/enabled` | Yes | Master on/off for `/mcp`. |
| Server Name | `scandiweb_mcp/general/server_name` | Magento MCP Server | Shown to clients in the handshake. |
| Allowed IP Addresses | `scandiweb_mcp/security/allowed_ips` | *(empty)* | One per line; empty = any IP (auth still required). |
| Enable OAuth | `scandiweb_mcp/oauth/enabled` | Yes | |
| Require User Consent | `scandiweb_mcp/oauth/require_consent` | Yes | Show the Approve screen during OAuth. |
| Authorization Code Lifetime | `scandiweb_mcp/oauth/authorization_code_lifetime` | 600 | Seconds a one-time code is valid between consent and token exchange. |
| Enable Request Logging | `scandiweb_mcp/logging/enabled` | No | Log tool calls + auth outcomes to `var/log/scandiweb_mcp.log`. |
| Log Level | `scandiweb_mcp/logging/log_level` | Basic | `Debug` also logs tool arguments. |

> The **issued access token's lifetime** is Magento's own admin-token lifetime
> (*Stores → Configuration → Services → OAuth → Access Token Expiration → Admin Token Lifetime*),
> since both auth methods produce a native Magento admin token.

**Permissions.** The tools appear under **System → User Roles → *(role)* → Role Resources →
MCP Server → MCP Tools**. Grant the tools a role may use. A super-admin role (`All`) has every
tool automatically. Bearer tokens/OAuth act as the admin user they belong to, so they inherit
that user's role permissions.

---

## Authentication

### Bearer token (Magento admin token)

The Bearer token is a **standard Magento admin access token**. Mint one with the built-in
endpoint (no extra setup):

```bash
curl -s -X POST https://your-store.com/rest/V1/integration/admin/token \
  -H "Content-Type: application/json" \
  -d '{"username":"<admin-user>","password":"<admin-password>"}'
# → "eyJ...."  (use this as the Bearer token)
```

Then call the MCP endpoint with `Authorization: Bearer <token>`. Tokens expire per
*Stores → Configuration → Services → OAuth → Access Token Expiration → Admin Token Lifetime*
(default 4h; set 0 to never expire). Revoke from that admin user's account.

### OAuth 2.1

Fully automatic for compatible clients — you only provide the server URL. The client:

1. reads `/.well-known/oauth-protected-resource` and `/.well-known/oauth-authorization-server`,
2. registers itself (dynamic client registration — **no client ID/secret needed**),
3. opens a browser to `/mcp/oauth/authorize`, which requires **Magento admin login** and shows an
   **Authorize** consent screen,
4. exchanges the returned code (with PKCE) at `/mcp/oauth/token` for a Magento admin token.

---

## Connecting AI tools

Replace `https://your-store.com` with your store's public HTTPS URL.

### Claude Code (CLI)

Uses the **Bearer** method (Claude Code can send a static header):

```bash
# mint a token
TOKEN=$(curl -s -X POST https://your-store.com/rest/V1/integration/admin/token \
  -H "Content-Type: application/json" \
  -d '{"username":"<admin-user>","password":"<admin-password>"}' | tr -d '"')

# add the server (scope: user = available in every session; local = current project only)
claude mcp add --transport http --scope user magento \
  https://your-store.com/mcp \
  --header "Authorization: Bearer $TOKEN"

claude mcp list          # → magento ✓ Connected
```

Inside a session, `/mcp` lists the server and its tools. Remove with `claude mcp remove magento`.

### Claude Desktop / claude.ai (app)

Uses **OAuth** (the app has no field for a static header):

1. **Settings → Connectors → Add custom connector**.
2. **URL:** `https://your-store.com/mcp` — leave *OAuth Client ID / Secret* **empty**.
3. Add/Connect → a browser opens → **sign in to Magento admin** → click **Authorize**.
4. The connector shows as connected and its tools become available in chats.

*(Claude Desktop config-file users can instead use the Bearer form:*
`{"mcpServers":{"magento":{"type":"http","url":"https://your-store.com/mcp","headers":{"Authorization":"Bearer <token>"}}}}`*.)*

### ChatGPT

Uses **OAuth** via connectors (requires a plan/workspace with custom connectors / developer mode
enabled):

1. **Settings → Connectors → Create / Add** a custom connector (or add an MCP server in developer
   mode).
2. **MCP Server URL:** `https://your-store.com/mcp`. Choose **OAuth** authentication and leave
   client credentials empty (dynamic registration handles it).
3. Authorize in the browser popup → **sign in to Magento admin** → **Authorize**.
4. Enable the connector in a conversation to use its tools.

---

## Available tools

This module ships one built-in tool plus the framework to add more:

| Tool | Purpose |
|---|---|
| `scandiweb_mcp_whoami` | Return the authenticated admin id/role — a connection smoke test. |

Additional tools come from **separate modules** that register into the ToolPool (see
[Adding your own tool](#adding-your-own-tool)) — e.g. `Scandiweb_McpContent` adds CMS page/block,
category, product, Hyvä liveview and Snowdog menu tools; the full feature overview is in the
[repository root README](../../README.md#features). Every tool's `tools/list` entry carries a full
description and JSON input schema, so connected AI clients discover exactly how to call it.

---

## Adding your own tool

Implement `Scandiweb\Mcp\Api\ToolInterface` (or extend `Scandiweb\Mcp\Model\AbstractTool` for
auth-context, ACL helpers, and `{success}/{error}` envelopes) and register it in the pool:

```php
class MyTool extends \Scandiweb\Mcp\Model\AbstractTool
{
    public function getDescription(): string { return 'What it does and how to call it.'; }
    public function getInputSchema(): array  { return ['type' => 'object', 'properties' => [/* ... */]]; }

    public function execute(array $arguments): array
    {
        if ($deny = $this->requireAnyResource('Magento_Catalog::products')) {
            return $deny; // enforce a native Magento ACL
        }
        // ... do work ...
        return $this->success(['ok' => true]);
    }
}
```

```xml
<!-- etc/di.xml -->
<type name="Scandiweb\Mcp\Model\ToolPool">
    <arguments>
        <argument name="tools" xsi:type="array">
            <item name="my_tool" xsi:type="object">Vendor\Module\Tool\MyTool</item>
        </argument>
    </arguments>
</type>
```

The tool name is derived as `vendor_module_tool` and is auto-injected into the admin-role ACL
tree as `Scandiweb_Mcp::tools_<name>`.

---

## Endpoint reference

| Method & path | Purpose |
|---|---|
| `POST /mcp` | MCP JSON-RPC endpoint (`initialize`, `tools/list`, `tools/call`). |
| `GET /.well-known/oauth-protected-resource` | OAuth resource metadata (RFC 9728). |
| `GET /.well-known/oauth-authorization-server` | OAuth server metadata (RFC 8414). |
| `POST /mcp/oauth/register` | Dynamic client registration (RFC 7591). |
| `GET /mcp/oauth/authorize` | Authorization endpoint → admin login + consent. |
| `POST /mcp/oauth/token` | Token endpoint (authorization_code + PKCE). |
| `POST /rest/V1/integration/admin/token` | *(Magento core)* mint a Bearer admin token. |

---

## Security

- Every action is gated by the **admin role's ACL** — scope the connected admin user's role to
  exactly the tools it should use.
- Prefer a **dedicated admin user** with a **least-privilege role** for AI access rather than a
  super-admin.
- Use the **Allowed IP Addresses** setting where the client's egress IP is known.
- Bearer tokens are full admin credentials — treat them as secrets and revoke when done.
- Keep token lifetimes short in production; OAuth mints a fresh token per authorization.

---

## Troubleshooting

| Symptom | Fix |
|---|---|
| `401` "Missing/invalid token" | Token missing, wrong, expired, or revoked — mint a fresh one. |
| `403` "IP not allowed" | Add the client IP to *Allowed IP Addresses* (or clear the list). |
| OAuth "can't connect" in an app | `base_url` must be the public HTTPS host the client uses; discovery is built from it. |
| OAuth consent shows a 404 / homepage | The **admin area must be reachable on the same host** as `base_url` (Magento serves `/admin` only when the request host matches the base-URL host). |
| Tool missing from `tools/list` | The admin role lacks that tool's ACL — grant it under *User Roles → MCP Server*. |
| Client posts to `/` instead of `/mcp` | Ensure the configured server URL ends with **`/mcp`**. |
