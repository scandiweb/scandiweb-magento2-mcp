# Scandiweb Magento Support

Last updated: 13 October 2026

This page explains how to get help with **Scandiweb Magento** and the **Scandiweb Magento MCP** modules. The project is published by **Commerce Growth 360 Inc.**, operating under the Scandiweb brand.

## General questions, bugs, and feature requests

Use the [GitHub issue tracker](https://github.com/scandiweb/scandiweb-magento2-mcp/issues) for non-confidential installation questions, reproducible bugs, documentation corrections, and feature requests. Search existing issues before opening a new report.

GitHub issues are public. Do not include passwords, access tokens, authorization codes, administrator session cookies, customer records, private keys, database dumps, or other confidential information.

A useful report includes:

- A short description of the problem and its effect.
- Magento, PHP, and Scandiweb module versions.
- The connected client and the relevant optional extensions, if any.
- Steps to reproduce the issue, preferably using sample or anonymized data.
- The expected result and the actual result.
- A sanitized error message, screenshot, or short log excerpt.

Replace sensitive values with descriptive labels before sharing diagnostics. Debug logs can contain full tool inputs, including store content and images; inspect them carefully rather than attaching entire log files.

## Private support and confidential security reports

Email **[info@scandiweb.com](mailto:info@scandiweb.com)** when a report contains confidential information or concerns a possible security vulnerability.

Use a clear subject:

- **Scandiweb Magento - Support** for a private technical question.
- **Scandiweb Magento - Security report** for a suspected vulnerability or unauthorized access.
- **Scandiweb Magento - Privacy request** for a request about personal data held by Scandiweb.

For security reports, describe the affected component, versions, potential impact, and a minimal reproduction using test data. Do not send live credentials, exploit an unrelated store, or publicly disclose confidential vulnerability details through an issue. If a secure transfer method is needed, request one before sending sensitive evidence.

If you suspect active misuse of your store connection, ask the store administrator to disable the MCP server or the affected account and revoke the relevant credentials while investigating. Scandiweb cannot disable an independently hosted merchant server on your behalf without separately authorized access.

## Basic connection checks

Before opening a connection issue, check that:

1. The modules are installed and enabled in Magento, with required setup steps completed.
2. The MCP server is enabled in Magento configuration.
3. The endpoint is publicly reachable over HTTPS and points to the store's `/mcp` path.
4. The Magento base URL and OAuth discovery URLs match the public store address.
5. The connected administrator is active and has the required MCP-tool and Magento permissions.
6. Any IP restrictions allow the connecting client, and any required optional module is installed.

An HTTP 401 response to an unauthenticated MCP request normally means that authentication is required. It does not, by itself, indicate a broken endpoint. An error from an authenticated request needs separate investigation.

See the [installation guide](https://github.com/scandiweb/scandiweb-magento2-mcp#installation) and the [MCP server documentation](https://github.com/scandiweb/scandiweb-magento2-mcp/blob/master/Scandiweb/Mcp/README.md).

If a particular ChatGPT/Codex connection flow or plugin-directory feature is unavailable in your account, its availability is controlled by the platform provider. Report module failures here, and contact the provider for account or platform-access questions.

## Requests about data

The standard server runs in the merchant's Magento environment. Contact the store operator about store records, administrator access, store-side logs, and server configuration. Use your AI-provider account's controls for its stored chats and tool results.

For information you have sent directly to Scandiweb, contact **[info@scandiweb.com](mailto:info@scandiweb.com)**. Do not post personal-data requests or identifying documents in public issues. See [PRIVACY.md](./PRIVACY.md) for details.

## Support scope

Public project support does not provide a guaranteed response or resolution time, a service-level agreement, merchant hosting, or data restoration. Any separately agreed support or maintenance contract defines the commitments for that engagement.

**Publisher:** Commerce Growth 360 Inc., operating under the Scandiweb brand  
**Private contact:** [info@scandiweb.com](mailto:info@scandiweb.com)  
**Terms:** [TERMS.md](./TERMS.md)  
**Privacy:** [PRIVACY.md](./PRIVACY.md)
