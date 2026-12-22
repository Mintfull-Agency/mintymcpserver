# PrestaShop 1.7.8 build

The module is written for PHP 8.1 and PrestaShop 8.1+ / 9. PrestaShop 1.7.8 runs on PHP 7.1 to 7.4,
Symfony 3.4 and Twig 1, so it cannot load that code. This directory builds a separate PHP 7.4 variant
from the same sources, so there is still one code base to maintain.

**This build is also the one for PrestaShop 8.0.x.** The main zip needs 8.1.0, and this one installs
on 1.7.8.0 and later: an 8.0.x shop installs `mintymcpserver-ps178-<version>.zip`. It is tested on
8.0.5 with PHP 7.4 and PHP 8.1 (see [CI and releases](#ci-and-releases)).

> PHP 7.4, PrestaShop 1.7.8 and PrestaShop 8.0 no longer get fixes. This build lets a shop use the
> module before (or without) migrating; it is not a reason to stay on 1.7.8 or 8.0.

```bash
RECTOR=/path/to/vendor/bin/rector build/prestashop-1.7.8/build.sh /tmp/mintymcpserver-178
```

1. `convert.py` rewrites what Rector cannot downgrade, or what differs in the 1.7.8 core. Every
   rewrite checks that it found what it rewrites: a change of form on `main` stops the build with the
   file and the pattern, instead of leaving the code as it was.
   - every enum (5 in 1.5.0: `Capability`, `ChangeOperation`, `DenialReason`, `TestMailResult`,
     `ThreadStatus`; found by `^enum`, so a new one is converted too) becomes a class with one shared
     instance per case (`Capability::PRODUCTS_READ` -> `Capability::PRODUCTS_READ()`), keeping
     `->value`, `->name` (read-only: private, read through `__get()`, `__set()` throws), `cases()`,
     `from()`, `tryFrom()`, `===` and `json_encode()`;
   - class constants that use an enum case become static methods; only arrays are expected (the
     build stops on any other value, which would need a different return type);
   - two `?? throw` expressions;
   - `config/admin/services.yml`: explicit `class:` keys (without them Symfony 3.4 breaks the whole
     back office, not only the module pages);
   - `ProductAttribute` is still named `Attribute` (a runtime alias: the name is also used in
     strings); `array_is_list()` polyfill; no `GdImage` types, and the image checks accept a GD
     resource;
   - order commands: `OrderProductRemover` constructor, `AddPaymentCommand` without employee;
   - `Configuration::getIdByNameFromGivenContext()` and `deleteFromGivenContext()`, added in
     PrestaShop 8, call a generated `Support\LegacyConfiguration` (Rector 2 cannot move a static
     call to another class);
   - `ps_versions_compliancy` min `1.7.8.0`; `composer.json` of the build says PHP 7.4.
2. Rector (`rector.php`):
   - `DowngradeLevelSetList::DOWN_TO_PHP_74` downgrades the syntax (readonly, promoted properties,
     match, union types, mixed, nullsafe, named arguments...): about 290 files;
   - the plain renames of `renames.php`, on the syntax tree: classes
     (`PrestaShop\Autoload\PrestashopAutoload` -> `PrestaShopAutoload`, the Symfony Contracts
     translator -> the Symfony 3.4 one), constants (`_PS_PRODUCT_IMG_DIR_` -> `_PS_PROD_IMG_DIR_`)
     and methods (`Order::getShippingNumber()` -> `getWsShippingNumber()`). A new rename of this
     kind goes there, not in `convert.py`.
3. `leftovers.php` checks that none of the old names of `renames.php` is left (Rector says nothing
   when a rule matches nothing, for instance when it cannot infer a type), and removes the imports
   Rector leaves behind once the uses are renamed.
4. Autoloader dumped for PHP 7.4 without the platform check.

## CI and releases

The `prestashop-178` job of `.github/workflows/ci.yml` runs on every push and pull request:
`build.sh`, then `ci/smoke.sh`, on three throwaway shops: PrestaShop 1.7.8.11 on PHP 7.4, and
PrestaShop 8.0.5 on PHP 7.4 and on PHP 8.1 (official `prestashop/prestashop` images installed with
their demo data, + MariaDB, in Docker). The build installs on 1.7.8.0 and later, and the main zip
needs 8.1.0: 8.0.x shops can only use this build, on a core that differs from 1.7.8 (Symfony 4.4,
PHP up to 8.1, where the code downgraded by Rector could raise deprecations). Each run:

- checks that every PHP file of the build parses on the PHP of the shop;
- installs the module;
- checks that every core class and static method the build calls exists on this PrestaShop
  (`ci/core-api.php`; the ones the sources check before use are listed there);
- checks that the back office still boots (a services.yml that Symfony 3.4 rejects takes the whole
  back office down);
- issues an access key and runs the integration tests of the main sources (`tests/Integration`,
  through `phpunit.sh`; PHPUnit runs in a PHP 8.1 container, the official 9.2 image by default):
  the tools of `docs/tool-catalog.json` are listed (all but PrettyBlocks, not installed there, and
  the compact-mode ones), every read tool is called with generated arguments, a photo preview (GD),
  then the writes checked in the database as on PrestaShop 8 and 9 (order creation, its dry run and
  `idempotency_key`, refunds, returns, stock, `product_update`, order lines), the smoke writes no
  other test covers (cancel products, feature and attribute values), and last the multistore tests
  on a second shop and on a group of shops sharing their stock (`multistore.sh`). Any internal error
  fails the job: error code `internal_error`, or a `(reference ...)` in the message.

The job is **best effort, with no named owner** (`continue-on-error`): a red run does not block a
pull request, and the build may lag behind `main` until someone repairs this directory. Contributors
to `main` do not have to keep it green.

When a GitHub release is published, `.github/workflows/release-ps178.yml` builds the zip of its tag,
smoke tests it on the same three shops as the CI (1.7.8.11 while building, then the zip itself on
8.0.5 with PHP 7.4 and 8.1, in parallel) and attaches it to the release as
`mintymcpserver-ps178-<version>.zip` once all three pass. The `build` and `smoke-80` jobs, which run
third-party code (Rector, PHPStan, Docker images), have a read-only token that is not kept in the
checkout; `attach`, which only runs `gh release upload`, is the only job that can write. Each job
stops after 20 minutes. If any of them fails, that release has no 1.7.8 zip (the main zip is not
affected). A flaky leg can be retried with "Re-run failed jobs"; `workflow_dispatch` with the tag
only picks up a repair to the workflow file itself, since every job checks out the tag: a repair
under `build/` or `tests/` needs a new patch release. Every CI run also keeps the zip as
the `mintymcpserver-ps178` artifact, for testing.

Locally, with Docker and Rector:

```bash
RECTOR=/path/to/vendor/bin/rector build/prestashop-1.7.8/build.sh /tmp/mintymcpserver-178
build/prestashop-1.7.8/ci/smoke.sh /tmp/mintymcpserver-178
PS_IMAGE=prestashop/prestashop:8.0.5-7.4 build/prestashop-1.7.8/ci/smoke.sh /tmp/mintymcpserver-178
PS_IMAGE=prestashop/prestashop:8.0.5-8.1 build/prestashop-1.7.8/ci/smoke.sh /tmp/mintymcpserver-178
```

`KEEP=1` keeps the shop running after a successful run (its URL and login are printed), as a
multistore unless `MULTISTORE=0` skips the multistore tests. `INSTALL_TIMEOUT` (seconds, default
600) bounds the wait for the shop install (`tests/Integration/wait-shop.sh`, shared with the
PrestaShop 8 and 9 tests), which stops at once if the shop container exits. Runs use
their own container names and a free port, so several can run at once.

## What was checked (PrestaShop 1.7.8.11, PHP 7.4.33, Flashlight image)

- every PHP file of the build parses on PHP 7.4;
- install, the 7 back-office screens, settings (profiles), translation guidelines, photo upload;
- MCP endpoint, by hand when this build was written: 170 tools, every read tool (79) and write
  tool (91) called with generated arguments: no failure specific to 1.7.8 left. The tools added
  since (198 on 1.5.0) are covered by the CI smoke test only: listed, read tools called;
- every order tool that builds core command handlers (carrier, addresses, payment, discounts,
  invoice, line add/update/delete, partial/standard refunds, returns, cancel products);
- on 1.5.0: photo upload in the back office, then attach through MCP with its thumbnails;
- multistore on 1.5.0 (two shop groups, a shop in each): settings and the login page saved in a
  shop context go to that shop only (all-shops values unchanged); translation guidelines saved for
  "All shops" go to the global value, those of a shop to its own, and "use All shops" removes them;
- full OAuth flow (registration, login, consent, PKCE token, refresh, revocation), when this build
  was written.

Not checked: PHP 7.1-7.3 (the target is 7.4), PrettyBlocks, undo from the history screen, PHPStan
against the 1.7.8 core.

## What was checked (PrestaShop 8.0.5, PHP 7.4.33 and 8.1.34, official images)

- the CI smoke test above, on both PHP versions: syntax, install, core API check, back office boot,
  then the integration tests (16 tests) and the multistore tests (7 tests), nothing skipped (the
  order line tools are offered on 8.0, as on 1.7.8).

Not checked on 8.0: the back-office screens beyond the boot check, OAuth, PHP 7.2-7.3 and 8.0,
8.0.0 to 8.0.4.

## Limits

- `convert.py` works on source patterns (regular expressions with assertions): a change of form on
  `main` can stop the build; the job above shows it, and someone has to adapt the pattern. What
  Rector can express (renames) is in `renames.php` instead, which does not depend on the form of
  the code; `convert.py` keeps what Rector has no rule for (enums, constructor arguments,
  services.yml, the version fields).
- `ci/core-api.php` checks static calls and imported classes (in `classes/`, `controllers/`,
  `upgrade/` and the main file), not instance methods: a method added
  to a core object in PrestaShop 8 (as `Order::getShippingNumber()` was) is only caught when the
  smoke test reaches it.
- Tools of modules written for `ps_mcp_server` (`#[PsMcpTool]` / `#[McpTool]` attributes) are not
  published: PHP 7.4 has no attributes (Rector guards `getAttributes()`, so nothing fails, the tools
  are just absent). Modules that declare their tools through the `actionMintyMcpServerRegisterTools`
  hook are not affected.
- `combinations_set_shops` only adds combinations to shops: taking one out of some shops is refused
  (`CoreFeatures::combinationLeavesShopsAlone()`). Before PrestaShop 8.1, `Combination::delete()`
  with a partial shop list also deletes the supplier references and cart lines of the combination
  on every shop, and the stock of the context shop. `combinations_delete` is not affected: it
  deletes a combination from all its shops or none.
- The smoke test does not cover the back-office screens beyond the boot check (they were checked by
  hand), nor OAuth.
- PHP 7.4, PrestaShop 1.7.8 and PrestaShop 8.0 no longer get fixes.
