# Extending Minty MCP Server from another module

A PrestaShop module can add its own **rights**, **tools** and **prompts** to Minty MCP Server, through two hooks or, for tools only, with the MCP attributes of `ps_mcp_server` and of the MCP PHP SDK (see [Alternative: declare tools with attributes](#alternative-declare-tools-with-attributes)). They go through the same checks as the built-in tools: administrator settings, token rights, the employee's PrestaShop profile, rate limiting, audit log and compact mode.

A complete, minimal module serves as a template: [`docs/examples/mintymcpexample/`](examples/mintymcpexample/README.md).

## The contract at a glance

| Hook | Parameters received | Purpose |
|---|---|---|
| `actionMintyMcpServerRegisterRights` | `$params['rights']` (`RightRegistrar`), `$params['api_version']` | Declare the module's rights |
| `actionMintyMcpServerRegisterTools` | `$params['registry']` (`ToolRegistry`), `$params['api_version']` | Add tools and prompts |

- The rights hook always runs before the tools hook: a tool can require a right declared just before.
- Both hooks run **module by module**. If your module throws an exception, it is logged (Advanced Parameters > Logs and `var/logs/mintymcpserver-YYYY-MM-DD.log`) with the module name, your module is skipped, and the server and the other modules keep working.
- `$params['api_version']` is `McpServerFactory::EXTENSION_API_VERSION` (currently `'1.3'`: 1.1 added the order documents hook; 1.2 the `openWorld` and `objectRights` arguments of `ToolDefinition`, `ToolDefinition::withHandler()`, the classes of `Mcp\Confirmation` (`WriteConfirmation`, `IssuedConfirmation`, `ConfirmationRefusal`), and the built-in rights `Capability::PRODUCT_COMMENTS_READ`, `PRODUCT_COMMENTS_MODERATE` and `CUSTOMER_MESSAGES_SEND`; 1.3 the `tables` argument of `ToolDefinition` and `History\SqlWrites`, which make direct SQL writes undoable). The minor number increases when the contract grows without breaking anything, the major number only when it breaks. Check the major number before registering, and the minor number before using what it added: on a server older than 1.2, passing `openWorld` or `objectRights` by name, calling `withHandler()`, using a class of `Mcp\Confirmation` or requiring one of these rights throws a PHP `Error` (your module is skipped), and so do `tables` and `SqlWrites` on a server older than 1.3. Passed by position, `openWorld`, `objectRights` and `tables` are silently ignored there instead. Check `version_compare($params['api_version'] ?? '0', '1.3', '>=')` (or `'1.2'` for what 1.2 added) first; to pass an argument only when it is supported, unpack it before the named arguments: `new ToolDefinition(...($supported ? ['openWorld' => true] : []), name: ..., ...)`. Your handlers, which run later, can test `class_exists(\Mintfull\MintyMcpServer\History\SqlWrites::class)` before calling it.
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

- **Name**: prefix it with your domain or module (`mymodule_...`). A name already used by a built-in tool is refused, even for a built-in tool that is absent on this shop (PrettyBlocks tools without PrettyBlocks). The names `shop_search_tools`, `shop_run_read_tool`, `shop_run_write_tool` and `shop_run_write_batch` are reserved for compact mode.
- **Right**: every tool requires a right. A tool that requires a module right not declared in the rights hook is refused, as is a `readOnly: false` tool that requires no write right (`create`, `update` or `delete`). `addProvider()` is all or nothing: when one tool or prompt of the provider is refused, none of them is registered.
- **Arguments**: the schema is closed (`additionalProperties: false`), so an unknown argument is refused before your code runs. `properties` maps each argument name to its JSON schema and `required` only lists those names; otherwise the tool is refused at registration (an invalid schema would make the client reject the whole list). Read them with `Args` (`requireInt`, `string`, `bool`, `enum`, `date`...), which throws `InvalidArgumentsException` with a clear message.
- **Annotations**: `readOnly: false` for any write, `destructive: true` for a deletion, `idempotent: false` if two calls do not have the same effect. In compact mode, they decide which runner must be used.
- **Dry run**: on a bulk, destructive or hard-to-undo write, add `dry_run` (true by default) and describe precisely what would be done. Declare its default as a JSON Schema boolean `default` (`'dry_run' => ['type' => 'boolean', 'description' => '...', 'default' => true]`), matching what your handler does when the argument is left out: the server reads only that `default`, decides whether the call is a dry run, and passes `dry_run` explicitly to your handler. Without a boolean `default`, the server cannot know what a call without `dry_run` does: it logs a warning when such a call leaves `dry_run` out (once per tool and request), passes the arguments as given while "Confirm risky writes with their simulation" is off, and refuses a call that leaves `dry_run` out (`invalid_argument`) while it is on. The server also adds a `confirmation_token` argument to the tool (do not declare it): a dry run that succeeds returns one (unless its answer has `would_be_refused` set to `true`: return it when the same arguments would be refused with `dry_run=false`), and, when the shop requires it, the call with `dry_run=false` is refused unless it brings it back with the same arguments. Your handler never sees the token and needs no code for it. The token is consumed before your handler runs, whatever happens next: if the handler fails with a transient `internal_error` (a lock wait timeout, a lost connection), the retry needs a new dry run and its new token. The token proves that a dry run with the same arguments ran, not that a person approved it: keep asking for the user's confirmation in your tool description.
- **Personal data**: set `logArguments: false` as soon as an argument may contain some (the log then only keeps the argument names). Mask it in the response when `$context->canReadPersonalData()` is false.
- **Multistore**: work on `$context->idShop`, the token's shop.
- **Errors**: throw `InvalidArgumentsException`, `NotFoundException`, `ForbiddenException` or `ConflictException` with a hint that tells the MCP client what to do. Any other exception becomes an internal error with a reference, without technical details.
- **Images**: return a `ToolOutput` (`ToolOutput::data([...])->withImage('Photo', $bytes, 'image/jpeg')`) so that the MCP client sees the image.
- **Writes**: go through PrestaShop ObjectModels and core methods so that the `actionObject*` hooks fire. This is also what makes your writes undoable: the history (`changes_list`, `change_revert`) captures every ObjectModel write made during the call, and writes through `Configuration::updateValue()` from PrestaShop 9.1.0 (the `actionConfigurationUpdateValueBefore` hook does not exist before). A direct SQL write only shows up there when your tool reports it (see SQL writes below). The undo previews (`change_revert`, `changes_revert_batch`, the back-office **History**) hide the value of any configuration key the Minty MCP Server module does not own, including the ones your tool writes on purpose: the key is listed and an undo puts its previous value back, but its value reads `(hidden)`. A key whose name looks like a credential (`TOKEN`, `SECRET`, `API_KEY`...) is never kept: when your tool writes one itself, the call is listed but cannot be undone. Only a credential named after the module that renews it from one of its hooks while the tool runs (`PS_ACCOUNTS_ACCESS_TOKEN` refreshed by `ps_accounts`) is left out without blocking the undo.
- **History**: a writing tool is recorded by default, unless it requires a right of the orders group (`orders.*`, `order_statuses.*`, `carriers.*`, `shipping.update`, `carts.read`) or `cache.clear` (rule in `History\UndoPolicy`); `undoable: true` forces recording (the carrier and shipping tools use it). Pass `undoable: false` to `ToolDefinition` when rolling back would make no sense or would be dangerous (e-mail sent, call to an external service, money movement); the call stays in the audit log.
- **SQL writes** (since 1.3): `Db::getInstance()->insert()`, `update()`, `delete()` or `execute()` run no hook, so the history sees them only when your tool reports them through `History\SqlWrites`:
  - **A row of a table of your module**: declare the table on the tool, `tables: ['mymodule_report_line']` (without the prefix, in lower case, as PrestaShop names its own), then report each row: `SqlWrites::rowWillChange($table, $key)` before an `UPDATE` or a `DELETE` of it, `SqlWrites::rowInserted($table, $key)` after an `INSERT`, with the key it got. The key is the full primary key of the table, `[column => value]` (every column of a composite key). A write by a `WHERE` clause on other columns reports each row it touches, before it runs. An `UPDATE` that changes the primary key reports both keys with `rowWillChange()` before it runs: the row is then recorded as deleted under its old key and inserted under its new one, and the undo puts it back. The undo puts back the columns the call changed (an update), deletes the row (an insertion) or inserts it again with the same key (a deletion). Only the columns the call changed are compared before an undo: when one of them changed since, the undo is refused and names it, while a date (`date_add`, `date_upd`, `created_at`, `updated_at`, any column the database sets itself with `ON UPDATE`) or another column edited since does not block it. Generated columns are neither compared nor written. A value of a unique index taken since by another row is reported as a conflict before the undo, rather than making it fail half way. Columns that look like credentials (`token`, `secure_key`, `api_key`, `password`...) are neither kept nor put back, and a deleted row holding one cannot be inserted again: the call is then listed but not undoable. The history keeps text only: a row holding a binary value (`BLOB`, `BINARY`, `VARBINARY`) makes the call not undoable, and a table whose primary key has a column named like a credential is refused when reported. A table of PrestaShop or of this module, a table another module declared, and `tables` on a tool the history does not record are refused at registration. Undoing a row needs the rights of the tool only, and the employee must manage the shop of the row (its `id_shop` column), and the shop it goes back to when the call moved it, or every shop when it has none. The history shows the values of these rows, and their key unless it holds numbers only, only to connections with `personal_data.read` (the server cannot tell what your columns hold), and the history of a row with an `id_customer` column is erased with that customer.
  - **The tables of an ObjectModel** (its main, `_lang` and `_shop` tables, of your module or of the core): `SqlWrites::objectWillChange(MyReport::class, $id)` before the write. The object is recorded as if your tool had saved it, and undone through the ObjectModel. Use it rather than `rowWillChange()` on these tables.

  ```php
  use Mintfull\MintyMcpServer\History\SqlWrites;

  // new ToolDefinition('mymodule_lines_reorder', ..., tables: ['mymodule_report_line'])
  foreach ($positions as $idLine => $position) {
      SqlWrites::rowWillChange('mymodule_report_line', ['id_line' => $idLine]);
      $db->update('mymodule_report_line', ['position' => (int) $position], 'id_line = ' . (int) $idLine);
  }
  $db->insert('mymodule_report_log', ['id_report' => $idReport, 'action' => 'reorder']);
  SqlWrites::rowInserted('mymodule_report_log', ['id_log' => (int) $db->Insert_ID()]);
  ```

  Objects and rows are undone from the last written to the first: a row written by `ObjectModel::update()` and then by SQL in the same call comes back as it was. A report the history cannot take (a table the tool did not declare, a key that is not the primary key, a table that does not exist, an object the history does not follow) never stops the write: it is logged, and the call is listed but cannot be undone, since it would be undone partially. A report made by a hook of your module while another tool runs (your `hookActionProductUpdate` during a `product_update` call) is ignored when one of your tools declared the table: as every write of a hook of another module, the undo of that call leaves it in place. Outside a recorded call (a tool declared `undoable: false`, another code path of your module), these methods do nothing. A SQL write you do not report is still not captured: a call that only writes through SQL leaves nothing in the history, and one that also writes through ObjectModels or `Configuration::updateValue()` is listed, its undo leaving the SQL changes in place. Report every SQL write of a recorded tool, or pass `undoable: false`. Tools published through attributes (below) cannot declare tables: they can only use `objectWillChange()`.
- **Writes the history cannot fully undo**: two kinds of writes need a decision, the others are undone as usual (updates of your module's ObjectModels included):
  - **Creation of an ObjectModel of your module**: undoing it deletes the object, so the server checks the right to delete it. It knows that right for core classes (`History\ObjectRights`); for the classes of your module, declare it on the tool that creates them: `objectRights: [MyReport::class => ['delete' => $deleteRight]]`, with the class as `get_class()` gives it and a write right of your module (`create`, `update` or `delete`), usually the one of your delete tool. The undo then needs that right on top of those of the tool, as if the caller ran your delete tool. The tool must itself require a right of your module, and the class must be an ObjectModel defined in your module's directory, as must every class between it and `ObjectModel`: a core class (`Employee`, `Order`...), a subclass of one (`MyProduct extends Product` is still a product), a class of another module, a core right such as `Capability::PRODUCTS_DELETE` and a right no module declared are refused at registration, as are a customer account (`Customer` or a subclass of it, which an undo never removes) and the classes the server already covers. The declaration covers every object of that class the call creates, whichever code creates it (a hook run during the call included). Without `objectRights`, the change set is hidden from `changes_list` through MCP and refused by `change_revert` and `changes_revert_batch`, even for a super administrator, and the refusal covers the whole call, core objects included; only a super administrator can still undo it, from the back-office **History**. In that case, keep the default recording if that undo is useful, or pass `undoable: false` if it makes no sense, knowing that the call then loses every undo, including the one of its other writes.
  - A **deletion** of an ObjectModel of your module is recorded but never undoable (only the core classes of `History\DeletionPolicy::RESTORABLE` can be created again), and neither is the rest of the call: the history already says so, `undoable: false` is not needed for it.

  With `undoable: false`, the call stays in the audit log. Extension tools have no way yet to make deletions of their ObjectModels undoable ([issue #10](https://github.com/Mintfull-Agency/mintymcpserver/issues/10)).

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

## Alternative: declare tools with attributes

A module written for PrestaShop's official MCP server (`ps_mcp_server`) or for the MCP PHP SDK is published as is, without the hooks. The server reads:

| Attribute | Libraries | Where |
|---|---|---|
| `#[PsMcpTool]`, `#[McpTool]` | ps_mcp_server, MCP PHP SDK (`Mcp\...`), php-mcp/server (`PhpMcp\...`) | public method, or class with `__invoke()` |
| `#[PsMcpSchema]`, `#[Schema]` | same | method (`properties`, `required` or `definition`) or parameter |
| `annotations: new PsMcpToolAnnotations(...)` / `ToolAnnotations` | same | inside the tool attribute |

None of these libraries needs to be installed: the attributes are read, never built.

```php
// modules/mymodule/mymodule.php
public function isMcpCompliant(): bool
{
    return true;
}

// modules/mymodule/src/Mcp/ReportTools.php
final class ReportTools
{
    /**
     * @param string $month Month as YYYY-MM.
     */
    #[PsMcpTool(
        name: 'report_get',
        description: 'Returns the sales report of one month.',
        annotations: new PsMcpToolAnnotations(readOnlyHint: true),
    )]
    public function reportGet(string $month, AuthContext $context): array
    {
        // ...
    }
}
```

How the server publishes them:

- **Discovery**: enabled modules whose `isMcpCompliant()` returns `true`, on the shop of the token. The method must be written in the module's main file (`mymodule.php`): only those modules are built to call it, a method inherited from a parent class or a trait is not seen. Only the module's `src/` directory is searched, as ps_mcp_server does (a tool under `classes/` or `controllers/` is served by neither), except `index.php`, files over 500 KB and the `vendor`, `node_modules`, `tests`, `test`, `translations`, `mails`, `views` and `upgrade` directories. The module's `vendor/autoload.php` is loaded when it exists. Only the classes declared in a file that contains "McpTool" are read: a tool declared in a trait, or inherited from a parent class whose file does not mention it, is not found (declare it in the class itself). The result is cached per module and version in the PrestaShop cache, a module that could not be read included: after adding a tool without changing the version, clear the cache (Advanced Parameters > Performance).
- **Hook first**: a module hooked on `actionMintyMcpServerRegisterTools` is read through the hook only, its attributes are ignored.
- **Name**: `<module>_<name>` in snake case (`mymodule_report_get`), the method name when the attribute has none. The prefix is not repeated when the name already starts with it.
- **Rights**: each module gets `<module>.tools.read` for its read-only tools and `<module>.tools.write` for the others, on the Modules page (view to read, edit to change). As every module right, they are disabled until a super administrator enables them in Settings. The tools that use them also require `personal_data.read`: the server cannot tell what they return, so a connection without personal data never gets them. A tool can require another right with `meta: ['minty/right' => 'orders.read']`: a built-in right or one its module declares in `actionMintyMcpServerRegisterRights` (no `personal_data.read` added then).
- **Module access**: these tools run with the module's own access, not the employee's. The employee profile is only checked on the Modules page (or on the tab of the `minty/right` right): a module that reads customers or orders through its own code or an internal webservice key reaches them whatever the employee's permissions on Orders, or beyond viewing Customers (which `personal_data.read` requires). Enable those rights only for employees who may see that data, or give the tools a `minty/right` that matches what they touch. With `minty/right`, nothing masks personal data: the tool must check `$context->canReadPersonalData()` itself before returning e-mails, addresses or phones.
- **Annotations**: without `readOnlyHint: true`, a tool is a write tool, destructive unless `destructiveHint: false`, and it is announced as reaching outside the shop unless `openWorldHint: false` (defaults of the MCP specification). In compact mode, it goes through `shop_run_write_tool` (or `shop_run_write_batch` for several items). The `openWorldHint` default applies to read-only tools too: declare `openWorldHint: false` on a tool that stays inside the shop, or a client may ask the user before each call (in compact mode, before any call of `shop_run_read_tool`).
- **Arguments**: the schema is inferred from the parameter types (`int`, `float`, `string`, `bool`, `array`, backed enums), defaults and `@param` descriptions, then completed by the schema attributes. Parameters without a default are required; a required nullable one (`?string $note`) is published with the `null` type. Values are converted as leniently as `Args` (`"12"` for an `int`, `"true"` for a `bool`; a value that already has one of the types of a union keeps it). They are then checked against the schema, as the MCP SDK does: `enum`, `const`, `pattern`, `minLength` / `maxLength`, `minimum` / `maximum` (and the exclusive bounds), `multipleOf`, `minItems` / `maxItems`, `uniqueItems`, the JSON type (an object sent for a list is refused), and the `items` and object `properties` / `required` / `additionalProperties` inside. `pattern` is matched as the SDK does (`$` does not accept a final line break). An array documented as a shape (`@param array{firstname: string} $data`) is published as an object, as the SDK does. An array without `items` gets the type of its `@param` (`list<int>`, `string[]`) or any value, since OpenAI clients refuse an array schema without it. A parameter typed `AuthContext` receives the caller. Variadic parameters and parameters typed with another class are refused.
- **Instance**: a static method is called as is; otherwise the class is built with `new` and no argument. A constructor with required arguments is refused: ps_mcp_server builds class-typed constructor parameters itself (the SDK's container), this server does not, so such a tool only works there. Fetch the services inside the method, or make the parameters optional.
- **Answer**: an array or an object is returned as JSON (`json_encode()`, as the SDK does: a DTO with public properties included), a list or a scalar as `{"result": ...}`, a `ToolOutput` as is. A `CallToolResult` answers with its structured content; with `isError: true`, its text is returned to the client as a refusal. An exception whose class ends with `ToolCallException` (`PsMcpToolCallException`...) is returned to the client with its message; any other becomes an internal error with a reference.
- **Audit log**: only the argument names are logged, since they may hold personal data (an e-mail to search for). `meta: ['minty/log_arguments' => true]` logs the values.
- **History**: `meta: ['minty/undoable' => false]` keeps a write out of the history, `true` forces it in (see History above). Set it to `false` for a tool that mixes direct SQL writes with ObjectModel or configuration writes, unless they all go to the tables of ObjectModels it reports through `SqlWrites::objectWillChange()` (a tool published through attributes cannot declare `tables`); for a tool that creates an ObjectModel of its module, see the trade-off under Writes the history cannot fully undo above.
- **Errors**: a tool that cannot be published is logged with the module name and skipped, the others stay available. Each error is logged once per module version (again after an upgrade or a cache clear).

## Add files to an order export (optional, since 1.1)

`orders_export_documents` builds a zip archive with a folder per order (PDF invoice, delivery slip, credit slips). For each order, it runs `actionMintyMcpServerOrderDocuments` module by module, so that your module adds its own files: print files of a product customizer, certificates, shipping labels...

| Parameter | Content |
|---|---|
| `$params['order']` | The `\Order` |
| `$params['documents']` | `Export\OrderDocuments`, the folder of this order in the archive |
| `$params['id_shop']` | Shop of the connection |
| `$params['api_version']` | `'1.1'` or later |

```php
public function hookActionMintyMcpServerOrderDocuments(array $params): void
{
    if (version_compare($params['api_version'] ?? '0', '1.1', '<')) {
        return;
    }
    $order = $params['order'];
    $documents = $params['documents'];
    foreach ($this->printFilesOf((int) $order->id) as $line => $file) {
        if (null === $file) {
            $documents->addMissing('Print files of line ' . $line, 'Not generated yet by the customizer.');
            continue;
        }
        $documents->addFile('line-' . $line . '/print.zip', $file);
    }
}
```

- `addFile($name, $contents)`: the file goes into the folder of the order (sub-folders allowed, unsafe characters replaced, a name already used gets a suffix). It is written to disk at once, not kept in memory. Limits: 64 MB per file, 256 MB and 1,000 files per archive; past them the file is listed as missing with the reason, and `addFile` returns `false`.
- `addFileFromPath($name, $path)`: same, from a file on disk, copied without being loaded in memory. Prefer it for large files (print files, videos). An unreadable file is listed as missing.
- `addLink($label, $url)`: an http(s) link instead of a file, for a document kept elsewhere or too heavy to copy. It is listed in the answer and in `manifest.json`; it must open without the back-office session.
- `addMissing($document, $reason)`: a document this order should have but that is not available yet. The assistant reports it to the user.
- Everything is credited to your module (`source`) in the answer. If your module throws, the error is logged with its message, the order gets a missing entry "Documents of <module>" with a generic reason (the message may hold paths or SQL, it is not sent to the assistant) and the export goes on.
- The hook runs inside an MCP call, once per order (up to 50 orders per call): keep it fast, and fetch remote files with a short timeout. A call stops taking new orders once it has used half of `max_execution_time` (40 seconds at most) and answers a cursor to continue, but it cannot interrupt your hook.
- Your files hold customer data: the tool already requires `orders.read` and `personal_data.read`, so the connection is allowed to see them.

## What the server guarantees

- Effective rights = administrator settings ∩ token rights ∩ employee profile, recomputed on every call, for your rights as for the built-in ones.
- A tool hidden from a token appears neither in `tools/list` nor in the compact mode search, and cannot be run.
- Every call is rate-limited (calls per minute and per token) and logged under the name of the tool actually run, compact mode included.
- The safeguards (module prefix, reserved names, built-in rights that cannot be redefined) prevent conflicts between modules. This is not a sandbox: an installed module runs PHP on the shop, so only install modules you trust.

## Compact mode

With the "Compact list of tools" setting (on by default for a new installation, off for a shop that upgrades the module), the MCP client only receives `shop_get_context`, `shop_search_tools`, `shop_run_read_tool`, `shop_run_write_tool` and `shop_run_write_batch`. Each item of `shop_run_write_batch` is a call of your tool of its own: same rights, its own audit row and its own change of the history; with the batch dry run, a tool without a `dry_run` argument does not run at all. The confirmation of risky writes is checked once for the whole batch (one `confirmation_token`, on the batch, not on the items). Your tools are found by the search, which matches the words of the query (English or French, with a few synonyms) against the name, the title and the description. A title and a description that clearly state the action and the object are enough to rank well.

## Public API (`@api`)

| Element | Use |
|---|---|
| `McpServerFactory::HOOK_REGISTER_RIGHTS`, `HOOK_REGISTER_TOOLS`, `HOOK_ORDER_DOCUMENTS`, `EXTENSION_API_VERSION` | Hook names and contract version |
| `Export\OrderDocuments::addFile()`, `addLink()`, `addMissing()`, `idOrder()`, `reference()` | Files of an order export |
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
