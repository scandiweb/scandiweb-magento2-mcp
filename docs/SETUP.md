# Set up the Scandiweb AI Connector for Magento

Connect Claude (or another MCP client) to your Magento store in about 10 minutes.

**You need:**
- Magento Open Source or Adobe Commerce 2.4.4 or newer (tested 2.4.4 – 2.4.9), PHP 8.1 or newer. Magento 2.4.4 and 2.4.5 also run on PHP 7.4; the connector does not, so switch such a store to PHP 8.1 first.
- The store on a public **https** address. Claude connects from the internet.
- A Magento admin user who may change configuration and user roles.

---

## 1. Install the module

```bash
composer config repositories.scandiweb-mcp vcs https://github.com/scandiweb/scandiweb-magento2-mcp
composer require scandiweb/module-mcp:^2.4
bin/magento module:enable Scandiweb_Mcp
bin/magento setup:upgrade
bin/magento setup:di:compile        # production mode only
bin/magento cache:flush
```

When it is installed, the connector is **on**. The AI can propose changes, but **nothing changes** until a person approves it in the admin. Nobody connects without an admin login, the *Use the AI connector* permission and clicking **Allow**.

## 2. Check the settings (optional)

Everything needed is on after install. In **Stores → Configuration → Scandiweb → Scandiweb AI Connector for Magento** you can change it:

- **Connector endpoint → Accept AI connections**: Yes by default. No switches the connector off.
- **Customer data → Keep customer data away from the AI**: Yes by default. The AI gets no customer names, emails, phones, addresses or order comments, whatever the admin's role.
- **Let the AI propose store changes**: Yes by default. Every change waits for a person to approve it in the admin. No gives read-only access.
- **Security → Allow AI clients that sign in with a metadata URL**: Yes by default, so Claude and ChatGPT connect without step 4.
- **Security → Allow AI apps to register themselves (DCR)**: Yes by default, so Microsoft Copilot Studio sets itself up from the MCP address.

The easiest way through all of this is **Scandiweb → Scandiweb AI Connector for Magento → Connect AI** in the admin menu: opening it sets everything up; copy the MCP address and paste it into your AI app.

## 3. Give your admin role access

**System → Permissions → User Roles →** your role **→ Role Resources → Scandiweb AI Connector for Magento**:

| Tick | When |
|---|---|
| **Use the AI connector** | Always: without it the role cannot connect |
| **Review and approve AI-proposed changes** | If this role approves the AI's changes |
| **See unmasked customer data through AI** | Works only when *Customer data → Keep customer data away from the AI* is set to No (it is Yes by default and then wins over every role). Tick it only if the AI may see real customer names, emails and phones. Otherwise they are masked |
| **Manage AI clients and tokens** | For the person who does step 4 |

The AI can only do what the role can already do in Magento. For example, it sees orders only if the role has *Sales → Orders*.

## 4. Register Claude as a client (only if metadata-URL sign-in is off)

**Scandiweb → Scandiweb AI Connector for Magento → Connect AI → Connections and clients → Add a client:**

- **Name:** `Claude`
- **Redirect URIs:** `https://claude.ai/api/mcp/auth_callback`
- **May request:** *read*. Tick *write* as well if you switched on proposals in step 2.

Save. Copy the **Client ID** and the **MCP address** shown at the top of the page. The MCP address looks like `https://your-store.com/rest/V1/mcp`.

Or from the command line:

```bash
bin/magento scandiweb:mcp:client:create --name=Claude --redirect-uri=https://claude.ai/api/mcp/auth_callback --scope=mcp:read
```

## 5. Connect from Claude

1. In Claude: **Customize → Connectors → Add custom connector**. On Team and Enterprise plans only an Owner can do this.
2. **URL:** `https://your-store.com/rest/V1/mcp`.
3. **Sign-in:** leave Claude's default. Only if you registered a client in step 4: OAuth, *your own OAuth client*, and paste the **Client ID**.
4. Claude opens your Magento admin login. Log in, check that the page names the AI service you expect, and click **Allow**.

Done. Ask Claude, for example: *"Give me today's store summary"* or *"Which orders need attention?"*

---

## Connect from Microsoft Copilot (Copilot Studio)

1. In Copilot Studio open your agent → **Tools → Add a tool → New tool → Model Context Protocol**.
2. **Server URL:** `https://your-store.com/rest/V1/mcp`.
3. **Authentication:** OAuth 2.0 → **Dynamic discovery**. Copilot registers itself; the client appears in *AI clients and tokens* as "… (self-registered)".
   If self-registration is off, choose **Manual** and create a client in *AI clients and tokens* with **issue a client secret** ticked; enter its client ID and secret, and add the redirect URL Copilot Studio shows to that client.
4. Create, then connect: log in to the Magento admin and click **Allow**.

## Approving changes

When the AI proposes a change (a price, a category text, an order action), nothing happens yet. Open **Scandiweb → Scandiweb AI Connector for Magento → Connect AI → AI proposed changes**, check the before and after, and click **Approve and apply** or **Reject**. Every approved change shows a **Revert** button, except a few one-way actions such as deleting a product or creating an invoice.

## If something does not work

| Problem | Fix |
|---|---|
| Not sure what blocks the connection | On the **Connect AI** page click **Check connection**. The store calls its own addresses like an AI app and names a password page, firewall, bot check or redirect in the way. It runs from the store's server, so a rule that blocks only outside visitors does not show |
| Claude opens a page that asks for a hosting password, or cannot sign in on a staging store | The hosting protects the store with a password, and AI apps cannot type it. Ask the hosting to open `/scandiweb_mcp/`, `/.well-known/` and `/rest/V1/mcp` without it. On ReadyMage: Portal → the instance → Access → Password Protection → **Public paths** (Password Protection is on for every non-production instance). The Magento admin login still protects the connector |
| Claude says "couldn't finish connecting" after you click Allow | A CDN or firewall rule (Fastly, Cloudflare, a geo-redirect to a country store) changes the AI app's own requests. Exclude `/.well-known/`, `/scandiweb_mcp/` and `/rest/V1/mcp` from redirects, bot challenges and caching. See the README, section *CDN, firewall and geo-redirects* |
| Claude says it cannot reach the server | Open `https://your-store.com/.well-known/oauth-protected-resource` in a browser. It must show JSON. If it shows a 404 page, your web server serves `/.well-known/` as plain files: add the nginx rule from the README, section *Web server: `/.well-known`* |
| "Your admin role is not allowed to use the AI connector" | Step 3: tick **Use the AI connector** |
| The AI says a tool is "not supported in this store" | The tool needs a module your store does not have (for example Hyvä CMS or Snowdog Menu). The message names it |
| The AI cannot change anything | Step 2: **Let the AI propose store changes = Yes**, and in step 4 tick *write* for the client |
| Disconnect someone | **Scandiweb → Scandiweb AI Connector for Magento → Connect AI → Connections and clients → Active connections → Revoke** |

Other settings (approval in chat, REST bridge, usage reporting, throttle, audit log) are in the same configuration section and are explained in the [README](../README.md).
