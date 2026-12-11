# Scandiweb Magento Privacy Notice

Last updated: 10 December 2026

This notice explains how data is handled when you use **Scandiweb Magento**, the ChatGPT/Codex integration for a Magento store running the **Scandiweb Magento MCP** modules. It covers the standard connection to a merchant-hosted MCP server and information you choose to send to us for support.

The publisher is **Commerce Growth 360 Inc.**, operating under the Scandiweb brand ("Scandiweb", "we", "us"). For privacy questions or requests, contact **[info@scandiweb.com](mailto:info@scandiweb.com)**.

Project: [scandiweb/scandiweb-magento2-mcp](https://github.com/scandiweb/scandiweb-magento2-mcp)

## 1. How the connection works

The merchant installs and operates the MCP server inside its own Magento environment. An authorized user connects an AI client, such as ChatGPT or Codex, to that store's HTTPS MCP endpoint and authorizes access through Magento.

The AI client sends tool requests to the store. The module checks the connected Magento administrator's permissions, performs the requested operation, and returns its result to the client. Depending on the tools and permissions enabled, operations can read, create, update, or delete store content.

In this standard configuration, the connection does not use a Scandiweb-hosted relay, and the distributed modules do not include a built-in telemetry exporter to Scandiweb. Installing the modules or connecting a store does not, by itself, give Scandiweb access to that store, its credentials, or its tool traffic.

If you separately engage Scandiweb for hosting, implementation, maintenance, or access to your environment, those activities are subject to the applicable service agreement and privacy information. Modified deployments and additional tools may handle data differently and need their own disclosures.

## 2. Who handles which data

- **The merchant or store operator** controls the Magento environment, administrator accounts, tool permissions, business records, infrastructure providers, and store-side retention settings. It is responsible for determining whether and how personal data may be processed through its connection.
- **The AI-client provider** receives the requests and tool results necessary to provide its service. Its handling of that information depends on the provider, account, plan, settings, and applicable agreement.
- **Scandiweb** handles information you send directly to us for support, privacy requests, or security reports. For that information, Commerce Growth 360 Inc. is the responsible organization.
- **GitHub** hosts the repository and public issue tracker and processes information submitted to those services under its own terms and privacy statement.

Distributing the software alone does not make Scandiweb the operator of a merchant's store or give us the ability to inspect or delete data in that store or in an AI-provider account.

## 3. Data involved

The data involved depends on the installed modules, enabled tools, connected role, and requests you make.

| Category | Examples | Purpose and usual location |
| --- | --- | --- |
| Store and connection information | Store endpoint, MCP server information, tool names, and supported capabilities | Identify and operate the connection; handled by the merchant's server and the connected client |
| Administrator and permission information | Administrator identifier, role identifier, and permission status | Authenticate requests and apply Magento access controls; the identity tool can return this information to the connected client |
| Authorization information | OAuth client identifier and name, registered redirect addresses, requested scopes, short-lived authorization codes, and access tokens | Establish and authenticate the connection; handled by the merchant's Magento environment and the connected client |
| Tool inputs and results | Product data, prices, stock information, category structure, CMS content, images, navigation data, and edit instructions | Carry out requested store operations; sent between the client and the merchant's store |
| Operational records | Request times, tool names, authentication outcomes, administrator identifiers, IP addresses, and error details | Diagnose problems and protect the store; stored where enabled by the merchant or its infrastructure providers |
| Support information | Your email address, correspondence, software versions, reproduction steps, and any diagnostic material you provide | Investigate support, privacy, or security requests; handled by Scandiweb and the communication service used |

Store content and diagnostic material may contain personal data if you or another user have included it. The standard content modules focus on catalog, CMS, media, and navigation operations; they do not provide dedicated customer-account, order, or payment-processing tools. Additional tools can change this scope.

Sign in on the merchant's Magento authorization page. Do not put passwords, access tokens, authentication codes, or other secrets in chat messages, CMS content, public issues, or support attachments. Authorization tokens are credentials used by the connection, not content to be included in ordinary tool requests.

## 4. Store-side logging and cookies

The module's MCP audit log is **enabled by default** and can be switched off by the merchant.

While enabled, basic logging records tool names and actions, identifiers of the records a tool call touched, authentication outcomes, administrator identifiers, OAuth client identifiers and names, registered redirect addresses, IP addresses, timestamps, and errors. Debug logging can additionally record tool arguments, including content or images included in those arguments. Records are written to the merchant's Magento log files. Details of unexpected server-side errors are logged even when the audit log is switched off.

The merchant controls whether this logging is enabled and who may access it. Disabling the MCP audit log does not disable Magento, web-server, hosting, CDN, backup, or security logs. Those systems may record separate operational information under the operator's own configuration and policies.

Magento's browser-based sign-in and consent flow may use Magento session cookies. The standard MCP modules do not add advertising cookies or Scandiweb analytics tracking. The merchant's site, AI client, GitHub, and any separately visited Scandiweb website can have their own cookie and privacy practices.

## 5. Use and disclosure of information

The merchant-side integration processes data to authenticate authorized users, enforce permissions, discover tools, execute requested operations, return results, and, where enabled, diagnose or investigate errors and security events.

Scandiweb uses information sent directly to us to respond to the relevant support, privacy, or security request, communicate about that request, maintain necessary case records, and meet applicable legal obligations. We do not require production customer records or authentication secrets for ordinary support requests; use anonymized examples and sanitized diagnostics wherever possible.

Relevant recipients can include:

- The connected AI-client provider, which receives tool inputs and results.
- The merchant's authorized personnel and hosting, infrastructure, backup, and security providers.
- Authorized Scandiweb personnel and communication or support-system providers handling a request sent to us.
- GitHub and people who can view information you publish in a public issue or contribution.
- Advisers or public authorities where disclosure is necessary to establish or protect legal rights or comply with applicable law.

The standard module does not send store tool traffic to Scandiweb for advertising, profiling, or model training. The AI-provider's use and retention of information are governed by its own applicable terms, privacy information, and account settings; this notice does not promise a particular training or retention setting for that provider.

Where applicable law requires a legal basis for processing, Scandiweb handles information submitted directly to us as necessary to respond to requested services, pursue legitimate interests in support and security with appropriate regard for individual rights, comply with legal obligations, or obtain consent where required. The merchant is responsible for identifying the legal basis for personal data processed through its store connection and giving any required notices.

## 6. Retention and deletion

The standard module does not impose one retention period across all merchants or client accounts. The following describes the relevant lifecycles and who controls them:

| Information | Retention or expiry |
| --- | --- |
| Magento business records and uploaded media | Remain in the merchant's environment until changed or deleted under its normal content, backup, and retention procedures; disconnecting the plugin does not delete them |
| OAuth authorization codes | Stored only as a hash. Valid for 600 seconds by default, configurable by the merchant, and removed from the module's code table when consumed; unused or expired records are deleted by the module's hourly scheduled task, which depends on Magento cron running |
| OAuth client registrations | Registrations that no administrator has authorized are deleted by the scheduled task after 7 days by default (configurable), or earlier when the configured maximum is exceeded. Authorized registrations remain in the merchant's database until an administrator deletes them |
| MCP access tokens | Stored only as a hash, together with the administrator and client identifiers and the time of last use. Valid for 4 hours by default, configurable by the merchant, and revocable by an administrator at any time; expired records are deleted by the scheduled task 30 days after expiry |
| Magento access tokens (only where the merchant has enabled their use with the MCP server) | Follow Magento's configured token lifetime and validation or revocation rules; token expiry and deletion of related historical records are separate matters |
| MCP audit logs and infrastructure logs | Remain until rotated, deleted, or otherwise removed under the merchant's operational procedures; the MCP module does not provide an automatic age-based log-purge schedule |
| Private support, privacy, and security correspondence received by Scandiweb | Kept while the request is active. At closure, continued retention is reviewed and limited to what is still needed for follow-up, resolving a related defect or dispute, security investigation, or legal obligations; records are deleted or de-identified when those purposes no longer require them |
| Public GitHub issues and contributions | Remain public under the repository's and GitHub's retention and removal processes; closing an issue does not itself remove its contents or copies made by others |
| Data held by the AI-client provider | Follows the provider's applicable account settings, policies, and agreements; disconnecting this integration does not itself erase prior chats or tool results |

The merchant should establish and communicate a store-side retention schedule, including backups and any debug logs. A record's expiry as an authorization credential does not mean every stored copy has been deleted.

## 7. Your choices and requests

You or an authorized store administrator can:

- Choose whether to connect the store and which tools the Magento role permits.
- Disconnect the integration in the AI client and use the merchant's Magento controls to revoke access, disable the connected administrator, remove permissions, or disable the MCP server.
- Revoke individual MCP access tokens and delete registered clients in the Magento admin.
- Enable or disable the MCP audit log and arrange deletion or rotation of store-side logs and authorization records.
- Use the AI provider's controls for information held in that account.

Revoking access stops future authorized use through that credential or role; it does not reverse completed store changes or erase existing records in other systems.

Depending on applicable law, you may have rights to request access, correction, deletion, restriction, portability, or objection to processing, to withdraw consent where processing relies on it, and to complain to an appropriate supervisory authority. Contact the store operator for store-held data, the relevant provider for its account-held data, and Scandiweb for information we hold directly. We will respond to requests concerning our processing as required by applicable law and may seek proportionate information to verify the request.

Send Scandiweb requests to **[info@scandiweb.com](mailto:info@scandiweb.com)** with the subject **Scandiweb Magento - Privacy request**. Identify the relevant request or record without including passwords, access tokens, or unnecessary customer data. Do not publish privacy requests in the public issue tracker.

## 8. Processing locations and other services

Store data is processed in the locations selected by the merchant and its infrastructure providers, and in the locations used by the connected AI service. GitHub and support communication providers may operate internationally. This module does not impose a single processing country or change the applicable providers' contractual transfer safeguards.

For provider-specific information, see:

- [OpenAI's published privacy information](https://openai.com/policies/privacy-policy/) and the agreements and settings applicable to your ChatGPT or Codex account.
- [GitHub's General Privacy Statement](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement).
- The merchant's privacy notice and any notice applicable to separate Scandiweb services you use.

## 9. Changes and contact

We may update this notice to reflect changes in the integration or data practices. The current notice and its revision history are available in this repository. The date above identifies this version. Material changes requiring additional notice will be communicated as required by applicable law.

**Publisher:** Commerce Growth 360 Inc., operating under the Scandiweb brand  
**Privacy and confidential contact:** [info@scandiweb.com](mailto:info@scandiweb.com)  
**Support:** [SUPPORT.md](./SUPPORT.md)  
**Terms:** [TERMS.md](./TERMS.md)
