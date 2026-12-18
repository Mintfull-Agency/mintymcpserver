# Contributing

Issues and pull requests are welcome.

## Before you start

For anything bigger than a small fix, open an issue first to discuss the change.

## Local setup

```bash
cp .env.example .env   # fill in the passwords
docker compose up -d   # PrestaShop 9.2 + MariaDB, module mounted from this folder
composer install
```

The shop runs on http://localhost:8395 (back office under `/admin-dev`).

## Checks

Every pull request must pass:

```bash
composer lint      # PHP CS Fixer (PSR-12, strict types)
composer test      # PHPUnit
composer phpstan   # needs _PS_ROOT_DIR_=<path to a PrestaShop 9 install>; on PrestaShop 8: composer phpstan -- -c phpstan-ps8.neon
python3 bin/build-tool-catalog.py --check
python3 bin/check-release.py
tests/Integration/run.sh   # Docker only: PHPUnit integration tests on a real PrestaShop 9.2 (the CI also runs 8.1, 8.2, 9.0, 9.1 and the 1.7.8 build)
```

- `declare(strict_types=1);` in every PHP file, typed properties, parameters and return types.
- Writes go through PrestaShop ObjectModels so validation and `actionObject*` hooks run as in the back office.
- Every new tool declares its rights and is described in `docs/tool-catalog.json`; then run `python3 bin/build-tool-catalog.py` to regenerate the documentation.
- `vendor/` is committed with production dependencies only: after adding, renaming or removing a class, run `composer build-vendor`.
- Add or update unit tests for any behaviour change.
- A change that needs an upgrade script adds `upgrade/upgrade-x.y.z.php` for the next version, bumps `$this->version` in `mintymcpserver.php` in the same pull request, and documents the script in the upgrade table of `docs/index.html`. `bin/check-release.py` fails otherwise.

## Releasing

1. Pull request `(Chore) Release x.y.z`: `$this->version` in `mintymcpserver.php`, then `python3 bin/build-tool-catalog.py` (catalog version) and the other places `python3 bin/check-release.py` lists (JSON-LD, key facts and zip name of `docs/index.html`, bug report template). README Upgrade section if the upgrade does something visible.
2. Minor for new tools, rights or hooks; patch for fixes only; major when a tool, a right or the extension contract changes in a way that breaks a client or an extension module.
3. After merge: `bin/build-zip.sh` on the merged `main`, tag `vx.y.z`, and a GitHub Release `Minty MCP Server x.y.z` with the zip, the supported versions, what the upgrade does, the changes and the thanks. Publishing the release starts `.github/workflows/release-ps178.yml`, which attaches the PrestaShop 1.7.8 zip (`mintymcpserver-ps178-x.y.z.zip`) when its build and its smoke tests on 1.7.8.11 and 8.0.5 pass; a failure there does not hold the release back (see `build/prestashop-1.7.8/README.md`).

## License

By contributing, you agree that your contributions are licensed under the Academic Free License version 3.0 (AFL-3.0), the license of this project.
