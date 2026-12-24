# Minty MCP Server

> A PrestaShop 8.1+ and 9 module that turns your shop into an MCP server: AI assistants (Claude, ChatGPT, Codex, or any other MCP client) read and update the shop on behalf of a back-office employee, never beyond that employee's PrestaShop permissions.

Minty MCP Server (`mintymcpserver`) is a standalone module for PrestaShop 8.1 to 9.2 (PHP 8.1+), published by Mintfull Agency under the Academic Free License 3.0 (AFL-3.0), like PrestaShop's native modules. Employees connect their AI assistant with their back-office account through OAuth 2.1, or with a personal access key. Every call is checked against three layers of rights, written to an audit log, and most writes are kept in a change history so they can be undone. Other modules can add their own tools, prompts and rights through two hooks, or publish their tools with the `#[McpTool]` / `#[PsMcpTool]` attributes of PrestaShop's official MCP server. They can also add their own files to order exports through a third hook.

**Full documentation** (merchants, administrators, developers, reference of every tool): [`docs/index.html`](docs/index.html), a self-contained page to open in a browser. Extension guide: [`docs/EXTENDING.md`](docs/EXTENDING.md).

<!-- tool-counts:start -->
226 MCP tools declared (201 always offered, 19 with PrettyBlocks, 3 with productcomments, 3 on PrestaShop 8.1 to 9.1 only, so 223 on a PrestaShop 9.2 shop with PrettyBlocks and productcomments), plus 4 compact mode tools and 7 prompts. 101 read, 125 write, 66 accept `dry_run`, 93 record their writes in the history.
<!-- tool-counts:end -->

## Features

- **No other module required**: the MCP endpoint, the OAuth 2.1 authorization server and the back-office screens all ship in this module.
- **Connect without copying keys**: add the shop as a custom connector in your AI assistant, log in with your back-office account, receive a code by e-mail, choose what it may do.
- **Rights you control**: effective right = shop settings ∩ rights granted to the connection ∩ the employee's PrestaShop profile, recomputed on every call. Tools the caller may not use are not even listed.
- **Broad coverage**: products, categories, bulk catalog edits and texts per language, product photos, attributes, features, brands, suppliers, taxes, attachments, cart rules, catalog price rules and specific prices (sales, group and tier prices), stock, customers, addresses and groups, orders, refunds, merchandise returns, order statuses and carriers, product reviews (when the `productcomments` module is active), statistics and sales, CMS pages, PrettyBlocks content (when the `prettyblocks` module is active), SEO and AI visibility, public page checks, modules, main menu, theme and cache.
- **Prompts**: `seo_audit`, `seo_aeo_audit`, `shop_modules_review`, `shop_storefront_menu`, `shop_cache_maintenance`, `translate_prettyblocks`, `catalog_import_features`.
- **Safe writes**: risky or bulk writes accept `dry_run` (on by default for most of them), and can be required to bring back the `confirmation_token` of their dry run; every write goes through PrestaShop's ObjectModels or core commands, so native validation and `actionObject*` hooks run as in the back office.
- **Change history with undo**: `changes_list`, `change_revert` and `changes_revert_batch`, plus a **History** screen in the back office.
- **Order documents in bulk**: `orders_export_documents` zips the PDF invoices, delivery slips and credit slips of up to 50 orders per call (a cursor walks hundreds), with the files other modules add (print files, labels), behind a download link valid one hour.
- **Thank-you and goodwill e-mails**: `customer_message_send` e-mails up to 20 customers from the shop's own mailbox, with the shop's e-mail theme and the cart rule created for each one. The assistant gives data (title, short message, a button to a shop page), never HTML or links; unsubscribe link, daily cap and delay per customer set in Settings, test to your own address before the real sending. Closed by default (`customer_messages.send`).
- **Audit log** of every call, with per-token rate limiting.
- **Compact mode** for clients that struggle with long tool lists.
- **Extensible**: other modules register tools, prompts and rights of their own.

## Requirements

- PrestaShop 8.1 or later (`ps_versions_compliancy` min `8.1.0`), tested on 8.2.9, 9.0.0 and up to 9.2
- PHP 8.1+ (on PrestaShop 8, the 8.1 and 8.2 releases run on PHP 8.1)
- MySQL 8 or MariaDB 10.4+
- HTTPS in production (tokens travel in the `Authorization` header)
- Friendly URLs enabled (needed by the OAuth routes)
- On the client side: an MCP client that speaks Streamable HTTP, for example Claude (custom connector, nothing to install), Claude Code, ChatGPT (custom MCP connector) or Codex (app or CLI). The `mcp-remote` bridge (Node.js) is only needed to use a manual access key in Claude Desktop.

## Installation

### From a zip (back office upload)

```bash
composer build   # runs bin/build-zip.sh: zips the committed HEAD into dist/mintymcpserver-<version>.zip
```

Then, in the back office: **Modules > Module Manager > Upload a module**, and pick the zip. The build script refuses to run on a dirty working tree. Development files (tests, tooling, `docs/`) are left out of the zip through `export-ignore` entries in `.gitattributes`.

### From a clone

```bash
cd /path/to/prestashop/modules
git clone https://github.com/Mintfull-Agency/mintymcpserver.git
php ../bin/console prestashop:module install mintymcpserver
```

`vendor/` is committed (production dependencies only), so the module works without running `composer install` on the shop.

### What the installation does

It creates the module tables, registers its hooks (employee deletion, module routes, history capture, GDPR erasure), declares the three extension hooks, and adds the **Advanced Parameters > MCP server** tab. Defaults on a new installation: server enabled, read-only rights without personal data, OAuth enabled, compact tool list enabled, login page closed, e-mail code required. Uninstalling drops the module tables, its settings, the translation guidelines, the photos waiting to be attached and the order document archives not expired yet.

### PrestaShop 1.7.8 and 8.0

PrestaShop 1.7.8 (PHP 7.4) and PrestaShop 8.0.x (tested on PHP 7.4 and 8.1) use a separate zip built from the same sources, attached to each GitHub release as `mintymcpserver-ps178-<version>.zip` when its build and its smoke tests on 1.7.8.11 and 8.0.5 pass: see [`build/prestashop-1.7.8/README.md`](build/prestashop-1.7.8/README.md). It is best effort, with no named owner: the CI builds and smoke tests it on every pull request (job `prestashop-178`), but a failure there does not block `main`, so a release may come without it.

**PHP 7.4, PrestaShop 1.7.8 and PrestaShop 8.0 no longer get fixes.** This zip lets a shop use the module before migrating; it is not a reason to stay on 1.7.8 or 8.0.

### Upgrade

Upload the new zip (or pull the new code) and let PrestaShop run the scripts in `upgrade/`. Existing connections and rights are kept. A shop that upgrades keeps the full tool list (compact mode stays off until an administrator turns it on), and a shop upgraded from a version older than 1.1.0 keeps its login page always open; new installations start with the login page closed. Upgrading to 1.4.0 renames the tab "MCP for Claude" to "MCP server" in the languages where it still has its default name. Upgrading to 1.5.0 declares the extension hook `actionMintyMcpServerOrderDocuments`; the new rights of 1.5.0 (customer service, merchandise returns, carriers and shipping preferences) stay off until they are ticked in Settings. Upgrading to 2.0.0 creates the table of the `order_create` idempotency keys. From 2.0.0 (a major version for this reason), `product_delete`, `category_delete`, `customer_delete`, `cart_rule_delete`, `address_delete` and `order_cancel` run as a dry run unless they are called with `dry_run=false`: a client that called them without it now gets a preview and must call again. Upgrading to 2.1.0 creates the table of the dry run confirmation tokens and stores **Settings > Advanced options > Confirm risky writes with their simulation** off on every shop, so existing clients and scripts keep writing as before; tick it to require the `confirmation_token` of the dry run (see [Confirmation of risky writes](#confirmation-of-risky-writes)). New installations start with it on. **Breaking change for extension modules in 2.1.0:** the server now adds the `confirmation_token` argument to every tool that declares `dry_run`, so a tool of an extension module that declares its own `confirmation_token` argument is refused at registration (an `InvalidArgumentException` that stops the tool list from loading): remove that argument from the tool, whose handler never receives the token anyway. Upgrading to 2.2.0 creates the tables of the thank-you and goodwill e-mails (`customer_message_send`), of the customers who unsubscribed from them and of the `pb_preview` drafts, and registers the `actionListMailThemes` hook; the new right `customer_messages.send` stays off until it is ticked in Settings. From 2.0.0, the business limits on prices apply as soon as a shop upgrades: with no value stored, "Maximum discount (%)" and "Maximum price change (%)" read as 50, so a client that writes a larger discount or price change gets `conflict` and must call again with `confirm_over_limit: true` (`specific_prices_bulk_create` does not fail: it skips the products above the limit and lists them in `skipped_over_limit`); set another value, or 0 to switch a limit off, in **Settings > Advanced options**. From 2.2.0, the tools that make the shop download a file from an address given by the caller or send the customer an e-mail are announced with `openWorldHint: true`, and so are the `#[McpTool]` tools of other modules that do not set `openWorldHint` (the default of the MCP specification): a client may now ask the user before calling them. Upgrading to 2.3.0 runs no script and adds no right: a connection that has `products.update` gets `catalog_add_products_to_shop` at once, and one that also has `products.delete` gets `catalog_remove_products_from_shop` (multistore only, they refuse on a single shop; both run as a dry run unless they are called with `dry_run=false`). From 2.3.0, a download link of `orders_export_documents` stops working as soon as the connection that made it loses its access (employee disabled, connection revoked or expired, MCP switched off, profile without the MCP page or the shop), as the `pb_preview` links already did, or loses `orders.read` or `personal_data.read`, the rights the tool requires; image legends with `=` are refused on every PrestaShop version, 9.1 and later included; and invoice, delivery slip and credit slip numbers with `/` or `\` are written with `-` in the archive instead of creating a sub-folder.

## Getting started in the back office

Everything happens in **Advanced Parameters > MCP server**:

1. **Settings** (super administrators only): pick a preset ("Look only", "Manage the catalog, content and promotions", "Everything I am allowed to do") or choose rights one by one, select the employee profiles allowed to use an AI assistant and the applications allowed to connect (by default Claude, plus Claude Code, Codex and the other apps installed on the employee's computer; ChatGPT when ticked). Unticking an application cuts its connections within an hour, when their access token expires, and revokes each one at its next refresh attempt: ticking it back does not restore them. This is also where you open the **login page** (for 15 minutes, 1 hour, 24 hours or always), send yourself a test login code, declare trusted reverse proxies, switch the compact tool list and set the **business limits on prices** (see below).
2. **Connections**: the server URL to paste into the AI assistant, a **Check the setup** button, and the list of connections and access keys (revocable).
3. **Photos**: drop photos that the AI assistant can then attach to products.
4. **Translation**: translation guidelines per shop (style, glossary, terms never to translate), which the AI assistant reads before translating.
5. **Audit log**: every call, filterable by result and by tool.
6. **History**: the changes made through MCP, with **See and undo**.

A **Checks** block lists what prevents connecting (server off, no HTTPS, friendly URLs disabled, no right available) and how to fix it, and the state of the third-party modules the tools write into (main menu, PrettyBlocks, product reviews): installed version, tested range, missing tables or columns.

## Connecting an AI assistant

The module speaks the standard MCP protocol (Streamable HTTP, OAuth 2.1 with dynamic client registration): any MCP client can connect, within the applications allowed in **Settings**. The server URL is `https://your-shop.example/module/mintymcpserver/mcp`. Open the login page in **Settings** before the first connection. The login is the same for every client: back-office e-mail and password, code received by e-mail, choice of rights, **Allow**.

To give an existing connection more rights, revoke it in **Connections** and connect again: rights are chosen on the login page, and a token refresh can only keep or reduce them.

The sections below give the steps for the main clients.

### Claude (web, desktop, mobile)

In Claude: **Settings > Connectors > Add custom connector**, paste the server URL, click **Connect**: the shop's login page opens. Nothing to install, no key to copy. On Claude Team or Enterprise plans, an organization owner adds the connector first.

### Claude Code

```bash
claude mcp add --transport http --scope user my-shop https://your-shop.example/module/mintymcpserver/mcp
```

Then type `/mcp` in Claude Code, pick the shop and choose **Authenticate**: the login page opens in your browser.

### ChatGPT

Tick **ChatGPT: custom MCP connectors (chatgpt.com)** in **Settings > Applications allowed to connect** first: it is off by default. Then add the server URL as a custom MCP server in ChatGPT (on the web) and connect: the same login page opens. Only ChatGPT's connector callbacks are accepted (`https://chatgpt.com/connector_platform_oauth_redirect`, used because the module returns `iss` as RFC 9207 asks, and `https://chatgpt.com/connector/oauth/<callback id>`). Do not type `chatgpt.com` in "Another application": the Settings refuse it, and upgrading to 1.2.4 ticks the ChatGPT box for shops that did. Which ChatGPT plans may add custom MCP servers is up to OpenAI.

### Codex

Use the shop from Codex: in the ChatGPT desktop app, select **Codex** in the menu (or use the Codex CLI). A server added in Codex stays in Codex: ChatGPT conversations do not see it (to use the shop there, see [ChatGPT](#chatgpt) above).

Codex logs in like Claude Code, through a loopback redirect: keep **Claude Code, Codex and other apps installed on the employee's computer** ticked in **Settings**.

In the Codex app: **Settings > Plugins > Add > Add MCP server**, any name, type **Streamable HTTP**, paste the server URL, **Save**. Back in **Plugins**, open the **MCPs** tab and click **Authenticate** on the shop's line: the login page opens.

With the CLI (same configuration as the app and the IDE extension: `~/.codex/config.toml`, `%USERPROFILE%\.codex\config.toml` on Windows, or `$CODEX_HOME/config.toml` when `CODEX_HOME` is set):

```bash
codex mcp add my-shop --url https://your-shop.example/module/mintymcpserver/mcp
codex mcp login my-shop   # if the login page did not open by itself
```

Type `/mcp` in a new Codex conversation to check: the shop must show **Enabled** and **Authenticated (OAuth)**.

### Manual access key

For scripts and clients without OAuth, and always available whether OAuth is on or not: **Create an access key** in **Connections** (expiry date, optional allowed IPs). The `mcp_...` key is shown once. Use it as `Authorization: Bearer mcp_...` (for Claude Code: `--header "Authorization: Bearer mcp_..."`), with the `claude_desktop_config.json` snippet the screen provides (`npx mcp-remote` bridge), or with its `~/.codex/config.toml` block for Codex (`http_headers = { "Authorization" = "Bearer mcp_..." }`). That block replaces any `[mcp_servers.<name>]` block of the same name already in the file: Codex refuses the whole file when a name appears twice. The key then sits in clear in that file, as in `claude_desktop_config.json`: keep it out of shared or versioned dotfiles.

## Rights model

The effective right of a call is the intersection of:

1. **Shop settings**: what a super administrator allows on this shop;
2. **Connection rights**: what the employee granted when connecting (or when creating the key);
3. **The employee's PrestaShop profile**: each right is bound to a back-office tab and permission (for example `products.update` to `AdminProducts` edit, `orders.refund` to `AdminOrders` edit plus `orders.delete`, as in the back office).

It is recomputed on every request: removing a permission from a profile, unchecking a right in Settings, disabling or deleting the employee, or revoking the token takes effect on the next call. Removing a profile's read access to the **MCP server** tab turns off all its employees' tokens. `shop_get_context` returns the effective rights and, for every other right, which layer blocks it.

Other rules worth knowing:

- Without `personal_data.read`, names and e-mails are masked and addresses are not returned.
- An employee can only create a token for themselves, with rights they hold and the administrator allows.
- **Business limits on prices** (per shop, Settings > Advanced options): "Maximum discount (%)" (`MINTYMCPSERVER_MAX_DISCOUNT_PERCENT`, 50 by default) for cart rules, specific prices, catalog price rules, order discounts (`order_add_discount`) and unit prices of order lines (`order_add_product`, `order_update_product`), and "Maximum price change (%)" (`MINTYMCPSERVER_MAX_PRICE_CHANGE_PERCENT`, 50 by default) for the price of a product or a combination, up or down; 0 switches a limit off. Above a limit the tool refuses with the value, the limit and the setting name, unless the call passes `confirm_over_limit: true` after the user's confirmation; that override is recorded in the audit log (`pricing.over_limit`). On a shop that asks for a [confirmation token](#confirmation-of-risky-writes), the dry run must carry `confirm_over_limit: true` too. Amounts and fixed prices are compared with the prices they apply to (converted into their currency); a discount with nothing to compare it with needs the same confirmation, and a write for every shop gets the lowest limit of the shops (details in [`docs/index.html#price-limits`](docs/index.html#price-limits)).
- Tokens are bound to one shop (multistore), may be restricted to IPs or CIDR ranges, have a maximum lifetime (365 days by default, also applied to tokens already issued) and a rate limit (60 tool calls per minute by default).
- In multistore, editing an object shared by several shops requires rights on each of them.
- Orders are never deleted (invoice numbering must stay complete): "deleting" an order cancels it. Refunds go through four tools mirroring the four back-office buttons, with a simulation first.
- Installing, uploading or upgrading a module is never possible through MCP; enabling or disabling one is, with an explicit confirmation for payment, carrier and critical modules.

The complete list of rights, with their back-office tab, permission and presets, is in [`docs/index.html#rights`](docs/index.html#rights).

## Compact mode

A long tool list weighs on every request, and some clients cap it. With **Settings > Compact list of tools** (on by default for new installations), `tools/list` only returns `shop_get_context`, `shop_search_tools` (search among the tools allowed for this token, with their schema), `shop_run_read_tool` (refuses any writing tool), `shop_run_write_tool` (annotated as destructive so the client asks for confirmation) and `shop_run_write_batch` (the same write tool on 1 to 30 items with one confirmation: dry run of every item by default, then one run where each item is its own change of the history, undone together with `changes_revert_batch`). Rights, rate limiting and audit are the same as for a direct call, and the audit log records the tool actually run. After switching modes, refresh the tool list in the client's settings.

## Confirmation of risky writes

When the setting below is on, every tool that offers `dry_run` (63 built-in tools, and those of extension modules) follows the same two steps, checked by the server itself, whatever the tool:

1. The call with `dry_run=true` changes nothing and returns, with the preview, a `confirmation_token` (`structuredContent.confirmation_token`, and in the text). A dry run that says the write would be refused (`would_be_refused`, for example above a price limit) returns none.
2. The call with `dry_run=false` must pass that `confirmation_token` with exactly the same arguments (compared as canonical JSON: key order does not matter, `dry_run` and `confirmation_token` are left out). The token works once, for 10 minutes, on the same shop, connection (access key or OAuth grant) and employee. A tool whose `dry_run` defaults to false needs the token too when `dry_run` is left out.

Otherwise the call is refused with the error code `confirmation_required` and the reason in `error.fields.confirmation_token` (`missing`, `unknown`, `expired`, `used`, `other_tool`, `other_arguments`, `other_connection`): run the dry run again. In compact mode, `shop_run_write_tool` goes through the same check. `shop_run_write_batch` needs one token for the whole batch, also when the tool it runs has no `dry_run`: the token of its dry run covers only the items that went through it and would not be refused (`confirmation_covers` gives their positions), to send unchanged and in the same order. When a confirmed batch stops before its end, its answer gives a new token for the items not run. Only the SHA-256 hash of each token is stored, with the hash of its arguments; the token is left out of the audit log. **Settings > Advanced options > Confirm risky writes with their simulation** (per shop) turns the requirement on or off: on for a new installation, off for a shop that upgraded from an older version until an administrator ticks it. When it is off, the token is still returned, but not asked for.

The token is consumed as soon as the write is attempted, before the tool runs: a write that fails, or whose answer is lost, needs a new dry run before it is retried (`used` says so). For `order_create`, run the dry run again with the same `idempotency_key`: when that key already created the order, the dry run says so without building a cart, and the write with its new token returns that order instead of creating a second one.

The token proves that a simulation ran with the same arguments, not that a person approved the change: an AI agent can chain both calls on its own. The approval prompt of the AI client (and the instruction to confirm with the user) remains the human check.

An extension tool whose `dry_run` declares no JSON Schema boolean `default` is left to its own handler while the setting is off (arguments passed as given, as in 2.0.0); when the setting is on, a call to it that leaves `dry_run` out is refused (`invalid_argument`): pass `dry_run` explicitly.

## Change history and undo

Each call of a writing tool is recorded with the values it replaced:

- **What is recorded**: writes made through ObjectModels during the call (captured by the `actionObject*` hooks), configuration values (from PrestaShop 9.1.0, which adds `actionConfigurationUpdateValueBefore`), product links (categories, tags, accessories, features), stock movements, module activation, and carrier settings with their shipping grid (one change per carrier: an undo puts the old settings back on the carrier in use, which may create a new version of it as any edit does). Tools added by extension modules are covered as long as they write through ObjectModels.
- **What is never recorded or undoable**: orders, refunds, payments, order and return statuses, merchandise returns (status, product lines), product review moderation, e-mails, customer service (replies, private notes, thread statuses), cache clearing, and settings that look like credentials. Deletions of heavy objects (product, combination, category, customer, attribute, feature, catalog price rule) are listed but cannot be undone; deletions of light objects (brand, supplier, unused address, cart rule, CMS page, SEO page) are restored with the same id.
- **Retention**: the last 3 versions of each object, 30 days at most, cleaned up on each write (no cron job). A write batch keeps every version it creates, so that it can be undone as a whole, until the next change of the object made outside a batch. Passwords and keys are never stored: neither is any configuration key whose name looks like a credential, a webhook or a licence (`WEBHOOK`, `LICENSE`, `LICENCE`...), so an undo cannot put such a value back. When the tool itself writes one, its change cannot be undone; when another module renews its own credential (a key named after it) while the tool runs (an access token refreshed from a hook, as PrestaShop Account does), the write is left out of the change and the rest can still be undone. Undo previews (`change_revert`, `changes_revert_batch`, the **History** screen) hide the values of configuration keys written during the call by PrestaShop or another module; only the module's own settings (main menu, translation guidelines) and the shipping preferences written by `shipping_preferences_update` are shown. An undo still puts them back.
- **Undo**: `change_revert` (preview first, `dry_run` defaults to true), `changes_revert_batch` for a whole request (up to 50 changes), or the **History** screen. An undo is refused when a value has changed since; nothing is overwritten. Undoing requires the rights of the original tool; an employee sees and undoes their own changes, a super administrator everyone's.
- **GDPR**: when a customer is deleted (through MCP, in the back office, or through the official `psgdpr` module), every stored version holding their data is erased from the history.

## Architecture

- **MCP endpoint**: front controller `controllers/front/mcp.php` (`/module/mintymcpserver/mcp`), stateless Streamable HTTP transport (JSON-RPC over POST, JSON responses, no SSE, no session). Protocol versions `2025-11-25`, `2025-06-18`, `2025-03-26` and `2024-11-05`. Body limited to 1 MB, batches to 50 messages, foreign `Origin` refused. Works in maintenance mode too.
- **OAuth 2.1**: the module is its own authorization server, following the MCP authorization specification: discovery (RFC 9728 and RFC 8414), dynamic client registration (RFC 7591), authorization code with mandatory PKCE S256, resource indicators (RFC 8707), `iss` in responses (RFC 9207), rotating refresh tokens, revocation (RFC 7009). Redirect URIs are limited to Claude's callback, ChatGPT's connector callbacks when allowed, the employee's own machine (`localhost`) and domains added by a super administrator. Controllers in `controllers/front/`, logic in `classes/OAuth/`, login page in `views/templates/front/authorize.tpl` (overridable by the theme).
- **Composition**: `classes/McpServerFactory.php` wires the front side (the Symfony admin container is not available there); the back office uses Symfony DI (`config/admin/services.yml`) and routes (`config/routes.yml`).
- **Code layout** (`classes/`): `Mcp/` (server, registry, definitions, compact mode), `Tool/` (tool providers by domain), `Http/`, `Security/` (rights, tokens, rate limiting, IPs), `OAuth/`, `History/`, `Extension/`, `ModuleGuard/` (third-party module checks), domain folders (`Catalog/`, `Order/`, `Stock/`, `Seo/`...), `Controller/` and `Admin/` (back office), `Entity/`, `Repository/`, `Exception/`, `Log/`, `Support/`.
- **Third-party modules**: the `menu_*` tools (`ps_mainmenu`), the `pb_*` tools (`prettyblocks`) and the `product_comment*` tools (`productcomments`) go through a guard (`classes/ModuleGuard/`). It reads the installed version from the `module` table and the columns of the tables the tools use from `information_schema`, once per request. A write is refused, with nothing written, when the module is missing, disabled on the shop or lacks one of those tables or columns; the error names the module, its installed version and what is missing. A read is refused only when the tables or columns are missing. A version outside the tested range never blocks a tool on its own: the answer carries a `warnings` entry. Tested ranges and tables are declared in `classes/ModuleGuard/ModuleRequirements.php` (main menu 2.3.0 to 2.3.6, PrettyBlocks 3.2.0 to 3.2.1, product reviews 5.0.3 to 9.0.0); to support a new version, check the tools against it and raise the range there.
- **Errors**: every refusal carries a code (`invalid_argument`, `permission_denied`, `not_found`, `conflict`, `rate_limited`, `internal_error`), a clear message and a hint on how to fix it. Unexpected errors get a reference, found in the module's daily log `var/logs/mintymcpserver-YYYY-MM-DD.log` and, for warnings and errors, in **Advanced Parameters > Logs**.

More details: [`docs/index.html#architecture`](docs/index.html#architecture).

## Web server notes

- **Uploaded photos** (`upload/mintymcpserver/`) and **order document archives** (`upload/mintymcpserver-exports/`) are stored with random names and only served through the back office or the module's download link. On Apache, the module writes a `.htaccess` that denies direct access. On nginx, add (no trailing slash: it covers both folders):

  ```nginx
  location ^~ /upload/mintymcpserver { deny all; }
  ```

- **Several web servers** (Kubernetes replicas, load balancing): `upload/` must be shared between them, as for product images, otherwise a download link made on one server is not found on another. Three things stay on the server that answers the call, and are lost when a container is replaced, unless their files are shared too:
  - `robots.txt` and `llms.txt` (`seo_generate_robots_txt`, `seo_generate_llms_txt`), at the root of the shop. Make each one a symbolic link to a file on a shared volume (both are written through the link), or ship them with the deployment and leave the right `seo.update` off.
  - `config/themes/<theme>/shop<id>.json` (`theme_set_page_layout`), as when page layouts are chosen in the back office: share the folder `config/themes/`, or leave the right `theme.update` off.
  - `var/cache/`: `cache_clear` and `module_set_active` clear the cache of the server that answers. Restart the others, or clear their cache, after them.

- **Apache with PHP-FPM**: if the `Authorization` header does not reach PHP, add to the shop's `.htaccess`:

  ```apache
  SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1
  ```

- **Reverse proxies**: the client IP is `REMOTE_ADDR` by default. Behind a Kubernetes ingress, a load balancer or a CDN, declare the proxy IPs or ranges in **Settings > Trusted reverse proxies** (for example `10.0.0.0/8`), otherwise IP restrictions on tokens and login lockouts see the proxy's address. `X-Forwarded-For` is never read when the direct peer is not declared.
- **PrestaShop 9.2+** ships `ps_mcp_server`, which uses `/.well-known/oauth-protected-resource` at the domain root. This module does not take over that path and announces its own metadata URL in the `WWW-Authenticate` header.

## Extending

Another module can add tools, prompts and rights without touching this one, through the `actionMintyMcpServerRegisterRights` and `actionMintyMcpServerRegisterTools` hooks. A module written for `ps_mcp_server` or the MCP PHP SDK (`isMcpCompliant()` and `#[PsMcpTool]` / `#[McpTool]` attributes) is published as is, with two rights of its own (`<module>.tools.read`, `<module>.tools.write`, checked on the Modules page) plus `personal_data.read`: those tools run with the module's own access, so the employee's permissions on Orders, or beyond viewing Customers, do not apply to them. Extension rights stay disabled until a super administrator enables them, and the employee still needs the matching profile permission. See [`docs/EXTENDING.md`](docs/EXTENDING.md) and the complete example module in [`docs/examples/mintymcpexample/`](docs/examples/mintymcpexample/).

## Development

A local PrestaShop 9.2 instance with the module mounted:

```bash
cp .env.example .env          # fill in the passwords and admin e-mail
docker compose up -d          # then open http://localhost:8395/admin-dev
```

To try the module on PrestaShop 8, set `PS_IMAGE_TAG` (for example `PS_IMAGE_TAG=8.2.1-apache` in `.env`) on a fresh database volume.

Tooling:

```bash
composer install       # dev dependencies
composer test          # PHPUnit
composer lint          # PHP CS Fixer (dry run); composer lint:fix to apply
composer phpstan       # PHPStan level 5, needs _PS_ROOT_DIR_ pointing to a PrestaShop 9 install (PrestaShop 8: composer phpstan -- -c phpstan-ps8.neon)
composer build-vendor  # before committing: rebuild the production-only vendor/
composer build         # distributable zip of HEAD
```

PHPStan needs a PrestaShop installation. Running it against the lowest supported versions catches use of newer core APIs (the CI runs 8.1.0 and 8.2.9 on PHP 8.1, and 9.0.0, 9.1.0 and 9.2.0 on PHP 8.1 and 8.4):

```bash
docker run --rm --entrypoint "" -v "$PWD":/module -w /module -e _PS_ROOT_DIR_=/var/www/html \
  prestashop/prestashop-flashlight:9.0.0-8.1-nginx vendor/bin/phpstan analyse --memory-limit=-1
docker run --rm --entrypoint "" -v "$PWD":/module -w /module -e _PS_ROOT_DIR_=/var/www/html \
  prestashop/prestashop-flashlight:8.1.0-8.1-nginx vendor/bin/phpstan analyse -c phpstan-ps8.neon --memory-limit=-1
```

Integration tests run the module on a real PrestaShop 8 or 9 (Docker, a throwaway shop of the official `prestashop/prestashop` image, installed at start with its demo data, and MariaDB; the run stops as soon as the shop container exits during the install): install, back office boot, every read tool, then the riskiest writes checked in the database (order creation, its dry run and `idempotency_key`, dry runs of the other order writes, partial and standard refunds, returns with and without restock, stock quantity and movements, `product_update` changing only the fields passed, order lines up to 9.1), then, once the shop is a multistore with a second shop, the writes through the token of that shop (price and stock of that shop only, orders in that shop and only for its customers, the `all_shops` guard on objects of every shop) and of a shop whose group shares its stock (one stock for the shops of the group, changed only with `all_shops`, taken by orders). They are PHPUnit tests (`tests/Integration/*Test.php`) that run in a container: the host needs Docker only, and the dev dependencies go to a Docker volume, not to the committed `vendor/`. The CI runs them on 8.1.0 (the lowest version supported), 8.2.9, 9.0.0, 9.1.0 and 9.2.0, and on the PrestaShop 1.7.8 build (best effort, see below):

```bash
tests/Integration/run.sh                                                          # PrestaShop 9.2.0
PS_IMAGE=prestashop/prestashop:9.0.0-8.1 tests/Integration/run.sh
KEEP=1 tests/Integration/run.sh                                                   # keep the shop to look at it
KEEP=1 MULTISTORE=0 tests/Integration/run.sh                                      # keep it as a single shop
INSTALL_TIMEOUT=1800 tests/Integration/run.sh                                     # wait longer for the install (default 600 s)
```

### PrestaShop 8 and 9

The module runs on both from one code base. What differs is kept in a few places:

- `classes/Controller/Admin/AbstractAdminController.php` and `Compat/`: the back-office controllers extend `PrestaShopAdminController` (9) or `FrameworkBundleAdminController` (8). Access checks are declared twice on every action: `#[AdminSecurity]` / `#[DemoRestricted]` attributes (read by PrestaShop 9) and `@LegacyAdminSecurity` / `@LegacyDemoRestricted` annotations (read by PrestaShop 8, no-op on 9). Use `$this->trans($id, $parameters, $domain)`, `adminShopContext()`, `contextEmployeeId()` and `arrayInput()` rather than the PrestaShop 9 context services or `ParameterBag::all($key)` (Symfony 4.4 on PrestaShop 8).
- `classes/Support/CoreFeatures.php`: checks for core features that depend on the version (feature value positions from 9.0; merchandise return status e-mail and cancellable return lines from 9.2).
- Core services built by hand (`Catalog/Images/ThumbnailGenerator.php`, `Order/CoreOrderCommands.php`) follow the constructors of both versions; `Order/PsrLoggerBridge.php` fits `psr/log` 1 (8) and 3 (9).

The `vendor/` autoloader is an optimized classmap: after adding, renaming or removing a class, run `composer build-vendor` again.

Generated files:

```bash
python3 bin/build-tool-catalog.py           # regenerate the tool catalog, tables and counts in docs/index.html and this README
python3 bin/build-tool-catalog.py --check   # fail if they are out of date
python3 bin/build-translations.py           # rebuild the fr-FR XLIFF catalogues in translations/ from bin/translations*.fr.json
```

`bin/build-tool-catalog.py` reads the tool and prompt definitions from the PHP sources without running PHP, and fails if a tool has no description in the catalog descriptions file (or if that file describes a tool that no longer exists). After adding, renaming or removing a tool, update that file and run the script again.

Continuous integration (GitHub Actions) runs the syntax check, the `vendor/` freshness check, PHP CS Fixer, PHPUnit and PHPStan.

## Known limitations

- Cart rule restrictions (countries, carriers, groups, product selection) are managed in the back office.
- The product type switches between standard and virtual with `product_update`, and between standard and combinations by generating or deleting all the combinations; packs, and virtual products with combinations, are managed in the back office.
- Combinations: deleting them, or taking them out of a shop (`combinations_set_shops`), cannot be undone. Taking a combination out of one shop deletes its specific prices on every shop, as the back office does. Suppliers are added to a product in the back office; their references per combination are then set with `combination_update`.
- Main menu items cannot be removed through MCP yet.
- PDF documents of orders are only returned as a zip archive behind a download link (`orders_export_documents`), not inside the MCP answer.
- Order line tools (`order_add_product`, `order_update_product`, `order_delete_product`) are only offered on PrestaShop 8.1 to 9.1.
- On PrestaShop 8, predefined feature values have no position: they are listed in the order they were created, and `feature_value_create` / `feature_value_update` refuse a `position`.
- On PrestaShop 8, enabling a module that overrides core classes is left to the back office (`module_set_active` refuses it).
- Configuration changes made by extension modules are only recorded in the history from PrestaShop 9.1.0.
- `merchandise_return_set_status` differs from the legacy Merchandise Returns page on purpose: setting the status a return already has changes nothing and sends no e-mail (the legacy page e-mails on every save), and a deleted customer is never e-mailed.
- A call touching more than 500 objects, or a write affecting several shops at once, is listed in the history but cannot be undone automatically.

## Security

Please report vulnerabilities privately as described in [SECURITY.md](SECURITY.md).

Hardening in place:

- Keys, OAuth tokens, codes and client secrets are stored hashed (SHA-256); the login page cookie is signed with a key derived from `_COOKIE_KEY_`.
- The login page is closed by default (it answers the shop's 404 page), locks an account for 15 minutes after 5 failed attempts (20 per IP), has CSRF protection, anti-framing headers and a second factor by e-mail (6-digit code, 10 minutes, 5 attempts).
- Authorization codes are single-use (5 minutes); replaying a code or an old refresh token revokes the connection.
- Unknown or non-finite arguments are refused before any tool code runs; tools that handle personal data or secrets only log argument names.
- Outgoing HTTP requests (remote media, public page checks) are limited to HTTPS, refuse private addresses and are bounded in size and time.
- HTML written by tools is sanitized, including script URLs.

The extension hooks are not a sandbox: an installed module runs PHP on the shop, so only install modules you trust.

## Contributing

Contributions are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md).

## Acknowledgements

Part of the tools (orders, refunds, statuses and carriers, catalog structure, stock, sales, SEO, modules, menu, theme and cache) were inspired by [novalo-dev/Prestashop-MCP-Server](https://github.com/novalo-dev/Prestashop-MCP-Server) (AFL-3.0), then rewritten for this module's rights model, multistore rules and change history. Thanks to its authors.

## License

Copyright (c) 2026 Mintfull Agency.

Licensed under the Academic Free License version 3.0 (AFL-3.0), see [LICENSE](LICENSE).
