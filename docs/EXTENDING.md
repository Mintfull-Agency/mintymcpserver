# Extending Minty MCP Server from another module

A PrestaShop module can add its own **rights**, **tools** and **prompts** to Minty MCP Server. They go through the same checks as the built-in tools: administrator settings, token rights, the employee's PrestaShop profile, rate limiting, audit log and compact mode.

A complete, minimal module serves as a template: [`docs/examples/mintymcpexample/`](examples/mintymcpexample/README.md).

## The contract at a glance

| Hook | Parameters received | Purpose |
|---|---|---|
| `actionMintyMcpServerRegisterRights` | `$params['rights']` (`RightRegistrar`), `$params['api_version']` | Declare the module's rights |
| `actionMintyMcpServerRegisterTools` | `$params['registry']` (`ToolRegistry`), `$params['api_version']` | Add tools and prompts |

- The rights hook always runs before the tools hook: a tool can require a right declared just before.
- Both hooks run **module by module**. If your module throws an exception, it is logged (Advanced Parameters > Logs and `var/logs/mintymcpserver-YYYY-MM-DD.log`) with the module name, your module is skipped, and the server and the other modules keep working.
- `$params['api_version']` is `McpServerFactory::EXTENSION_API_VERSION` (currently `'1.0'`). The minor number increases when the contract grows without breaking anything, the major number only when it breaks. Check the major number before registering.
- Classes and methods marked `@api` in the code are the public contract. Everything else may change without notice.

## Step 1: register the module on the hooks

```php
public function install(): bool
{
    return parent::install()
        && $this->registerHook('actionMintyMcpServerRegisterRights')
        && $this->registerHook('actionMintyMcpServerRegisterTools');
}
```

The mintymcpserver classes are loaded when it calls your hooks. Only load a file that implements its interfaces (`ToolProviderInterface`...) inside the hook, with `require_once`, so that your module also works without it.

## Step 2: declare a right (optional)

A tool can require a built-in right (`Capability::ORDERS_READ`...) or a right of its own module. A module right is an `ExtensionRight`:

```php
use Mintfull\MintyMcpServer\Security\ExtensionRight;

public static function reportsReadRight(): ExtensionRight
{
    return new ExtensionRight(
        'mymodule.reports.read',   // identifier = OAuth scope, prefixed with the module's technical name
        'AdminMyModuleReports',    // back-office tab (yours or a native one, e.g. AdminOrders)
        'read',                    // permission: read, create, update or delete
        'Read the sales reports',  // label, displayed as is
        'My module',               // group title on the rights pages (optional, defaults to the module name)
        false                      // true for a read right that reveals personal data
    );
}

public function hookActionMintyMcpServerRegisterRights(array $params): void
{
    if (strtok($params['api_version'] ?? '', '.') !== '1') {
        return;
    }
    $params['rights']->register(self::reportsReadRight());
}
```

Rules enforced by the server:

- The identifier starts with **your module's** technical name followed by a dot, in lower case (letters, digits, `_`), 100 characters at most. It is stored on tokens: do not change it once published.
- A module cannot redefine a built-in right (`products.read`...), declare a right in another module's name, declare the same right twice, or declare more than 50 rights.
- The label and the group are plain text (no `<` or `>`), 128 characters at most. They are displayed as is: pass them already translated if needed. The label also appears in error messages sent to the MCP client.
- The employee must hold the requested permission on the tab in their profile (Advanced Parameters > Team > Permissions). If the tab does not exist, only super administrators pass.
- A right declared by a module is **disabled by default**: a super administrator enables it in Advanced Parameters > MCP server > Settings, in the "Rights added by other modules" block (one group per module). The "Look only" and "Manage the catalog, content and promotions" presets never include it; "Everything I am allowed to do" includes it on the login and access creation pages once it is enabled.
- Once enabled, it appears on the access creation page and on the OAuth consent screen. `scopes_supported` in the OAuth metadata lists every known right, enabled or not.
- If the module is uninstalled, its rights disappear from the catalog: tokens that carried them keep working with their other rights, and get them back if the module returns.

## Step 3: add a tool

A tool is a `ToolDefinition`, returned by a provider (`ToolProviderInterface`):

```php
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;

final class ReportTools implements ToolProviderInterface
{
    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'mymodule_report_get',                    // snake_case, 64 characters at most, unique
                'Sales report',                           // short title
                'Returns the sales report of one month.', // in English: when to use it, what it returns
                ['month' => ['type' => 'string', 'description' => 'Month as YYYY-MM.']],
                ['month'],                                // required arguments
                \MyModule::reportsReadRight(),            // or Capability::STATS_READ
                fn (Args $args, AuthContext $context): array => $this->service->report($context->idShop, $args->requireString('month', 7)),
                alsoRequires: [Capability::PERSONAL_DATA_READ] // additional rights, optional
            ),
        ];
    }
}

public function hookActionMintyMcpServerRegisterTools(array $params): void
{
    if (strtok($params['api_version'] ?? '', '.') !== '1') {
        return;
    }
    require_once __DIR__ . '/classes/ReportTools.php';
    $params['registry']->addProvider(new ReportTools(/* your services */));
}
```

Good practices:

- **Name**: prefix it with your domain or module (`mymodule_...`). A name already used by a built-in tool is refused, even for a built-in tool that is absent on this shop (PrettyBlocks tools without PrettyBlocks). The names `shop_search_tools`, `shop_run_read_tool` and `shop_run_write_tool` are reserved for compact mode.
- **Right**: every tool requires a right. A tool that requires a module right not declared in the rights hook is refused, as is a `readOnly: false` tool that requires no write right (`create`, `update` or `delete`).
- **Arguments**: the schema is closed (`additionalProperties: false`), so an unknown argument is refused before your code runs. `properties` maps each argument name to its JSON schema and `required` only lists those names; otherwise the tool is refused at registration (an invalid schema would make the client reject the whole list). Read them with `Args` (`requireInt`, `string`, `bool`, `enum`, `date`...), which throws `InvalidArgumentsException` with a clear message.
- **Annotations**: `readOnly: false` for any write, `destructive: true` for a deletion, `idempotent: false` if two calls do not have the same effect. In compact mode, they decide which runner must be used.
- **Dry run**: on a bulk, destructive or hard-to-undo write, add `dry_run` (true by default) and describe precisely what would be done.
- **Personal data**: set `logArguments: false` as soon as an argument may contain some (the log then only keeps the argument names). Mask it in the response when `$context->canReadPersonalData()` is false.
- **Multistore**: work on `$context->idShop`, the token's shop.
- **Errors**: throw `InvalidArgumentsException`, `NotFoundException`, `ForbiddenException` or `ConflictException` with a hint that tells the MCP client what to do. Any other exception becomes an internal error with a reference, without technical details.
- **Images**: return a `ToolOutput` (`ToolOutput::data([...])->withImage('Photo', $bytes, 'image/jpeg')`) so that the MCP client sees the image.
- **Writes**: go through PrestaShop ObjectModels and core methods so that the `actionObject*` hooks fire. This is also what makes your writes undoable: the history (`changes_list`, `change_revert`) captures every ObjectModel write made during the call, and writes through `Configuration::updateValue()` from PrestaShop 9.1.0 (the `actionConfigurationUpdateValueBefore` hook does not exist before). A direct SQL write does not show up there. The undo previews (`change_revert`, `changes_revert_batch`, the back-office **History**) hide the value of any configuration key the Minty MCP Server module does not own, including the ones your tool writes on purpose: the key is listed and an undo puts its previous value back, but its value reads `(hidden)`. A key whose name looks like a credential (`TOKEN`, `SECRET`, `API_KEY`...) is never kept: when your tool writes one itself, the call is listed but cannot be undone. Only a credential named after the module that renews it from one of its hooks while the tool runs (`PS_ACCOUNTS_ACCESS_TOKEN` refreshed by `ps_accounts`) is left out without blocking the undo.
- **History**: a writing tool is recorded by default, unless it requires a right of the orders group (`orders.*`, `order_statuses.*`, `carriers.*`, `shipping.update`, `carts.read`) or `cache.clear` (rule in `History\UndoPolicy`); `undoable: true` forces recording (the carrier and shipping tools use it). Pass `undoable: false` to `ToolDefinition` when rolling back would make no sense or would be dangerous (e-mail sent, call to an external service, money movement); the call stays in the audit log.

## Step 4: add a prompt

A prompt is a ready-made instruction the user picks in the MCP client. The provider also implements `PromptProviderInterface`:

```php
use Mintfull\MintyMcpServer\Mcp\PromptDefinition;

public function getPrompts(): array
{
    return [
        new PromptDefinition(
            'mymodule_monthly_review',               // 56 characters at most
            'Monthly review',
            'Review the sales report of a month.',
            [['name' => 'month', 'description' => 'Month as YYYY-MM.', 'required' => true]],
            [\MyModule::reportsReadRight()],          // at least one right, all required to see the prompt
            static fn (array $arguments, AuthContext $context): string => sprintf(
                'Call mymodule_report_get for %s, then list the three biggest changes.',
                $arguments['month']
            )
        ),
    ];
}
```

Refer to your tools by their exact name: in compact mode, the server spots these names and adds, at the top of the prompt, the instruction to search for them and run them with the right runner.

## What the server guarantees

- Effective rights = administrator settings ∩ token rights ∩ employee profile, recomputed on every call, for your rights as for the built-in ones.
- A tool hidden from a token appears neither in `tools/list` nor in the compact mode search, and cannot be run.
- Every call is rate-limited (calls per minute and per token) and logged under the name of the tool actually run, compact mode included.
- The safeguards (module prefix, reserved names, built-in rights that cannot be redefined) prevent conflicts between modules. This is not a sandbox: an installed module runs PHP on the shop, so only install modules you trust.

## Compact mode

With the "Compact list of tools" setting (on by default for a new installation, off for a shop that upgrades the module), the MCP client only receives `shop_get_context`, `shop_search_tools`, `shop_run_read_tool` and `shop_run_write_tool`. Your tools are found by the search, which matches the words of the query (English or French, with a few synonyms) against the name, the title and the description. A title and a description that clearly state the action and the object are enough to rank well.

## Public API (`@api`)

| Element | Use |
|---|---|
| `McpServerFactory::HOOK_REGISTER_RIGHTS`, `HOOK_REGISTER_TOOLS`, `EXTENSION_API_VERSION` | Hook names and contract version |
| `Security\RightRegistrar::register(ExtensionRight)` | Declare a right |
| `Security\ExtensionRight`, `Security\RightInterface`, `Security\Capability` | Module rights, common interface, built-in rights |
| `Mcp\ToolRegistry::addProvider()`, `add()`, `addPrompt()` | Add tools and prompts |
| `Mcp\ToolProviderInterface`, `Mcp\PromptProviderInterface` | Providers |
| `Mcp\ToolDefinition`, `Mcp\PromptDefinition`, `Mcp\ToolOutput` | Definitions and responses with images |
| `Support\Args`, `Security\AuthContext` | Validated arguments, caller (employee, shop, language, `can()`) |
| `Exception\InvalidArgumentsException`, `NotFoundException`, `ForbiddenException`, `ConflictException`, `ToolException` | Errors returned to the MCP client |

## Testing

1. Install your module on a test shop where mintymcpserver is installed.
2. Enable your rights in Settings, then create an access key (or connect an MCP client) with these rights.
3. Call `shop_get_context`: your rights appear in `effective_capabilities` or, when blocked, in `denied_capabilities` with the reason.
4. Check `tools/list` (or `shop_search_tools` in compact mode) and the audit log of the MCP server tab.
5. If your tools are missing, search for your module name in Advanced Parameters > Logs.
