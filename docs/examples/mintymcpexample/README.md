# Minty MCP example

> Example module that extends Minty MCP Server: one right of its own, two tools and a prompt.

It goes with [`docs/EXTENDING.md`](../../EXTENDING.md). Minty MCP Server does not load it and it is not shipped in the module zip: copy the folder into the `modules/` directory of a test shop to try it.

## Requirements
- PrestaShop 9.0+
- PHP 8.1+
- Minty MCP Server installed (without it, the module installs but adds nothing to the MCP client)

## What it adds

| Item | Name | Required right |
|---|---|---|
| Right | `mintymcpexample.banner.update` | tab `AdminMintyMcpExample`, "update" permission |
| Tool (read) | `example_orders_today` | `orders.read` (built-in right) |
| Tool (write) | `example_set_banner` | `mintymcpexample.banner.update` (the module's right) |
| Prompt | `example_morning_brief` | `orders.read` |

The module also creates the **Advanced Parameters > Shop banner** page, where the message can be edited without MCP. That is the tab the right is bound to.

## Installation
```bash
cp -R docs/examples/mintymcpexample /path/to/prestashop/modules/
# Then install "Minty MCP example" in Modules > Module Manager
```

Then, in **Advanced Parameters > MCP server > Settings**, check "Change the shop banner message" in the "Rights added by other modules" block. The right stays disabled until you do.

## Files

| File | Role |
|---|---|
| `mintymcpexample.php` | Module class, installation, the two hooks |
| `classes/ExampleTools.php` | Tools and prompt (provider for Minty MCP Server) |
| `classes/OrderCounter.php` | Reads the orders of the day (escaped SQL query) |
| `classes/BannerSettings.php` | Reads and writes the message, per shop |
| `controllers/admin/AdminMintyMcpExampleController.php` | "Shop banner" back-office page |
