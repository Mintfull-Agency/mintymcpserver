<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\PromptDefinition;
use Mintfull\MintyMcpServer\Mcp\PromptProviderInterface;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\ShopAdmin\CacheClearer;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleFiles;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleImpact;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleRepository;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleSwitcher;
use Mintfull\MintyMcpServer\ShopAdmin\ShopDirectory;
use Mintfull\MintyMcpServer\Support\Args;

/**
 * Installed modules: list and read them, enable or disable one on the shop.
 *
 * Installing, uploading and upgrading are left out on purpose: they run code sent by the AI.
 * Nothing is fetched from the network (no update check on the marketplace).
 */
final class ModuleTools implements ToolProviderInterface, PromptProviderInterface
{
    private const STATUSES = ['all', 'enabled', 'disabled'];
    private const NAME_PATTERN = '/^[a-zA-Z0-9_-]{1,64}$/';

    public function __construct(
        private readonly ModuleRepository $modules,
        private readonly ModuleFiles $files,
        private readonly ModuleSwitcher $switcher,
        private readonly ShopDirectory $shops,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $modules = new ModuleRepository($db);

        return new self($modules, new ModuleFiles($logger), new ModuleSwitcher(new CacheClearer($logger), $logger, $modules), new ShopDirectory($db), $logger);
    }

    public function getPrompts(): array
    {
        return [
            new PromptDefinition(
                'shop_modules_review',
                'Modules: review the installed modules',
                'See which modules the shop runs, their version and state, and enable or disable one when asked.',
                [['name' => 'module', 'description' => 'Technical or display name of a module to look at', 'required' => false]],
                [Capability::MODULES_READ],
                static fn (array $arguments, AuthContext $ctx): string => "Review the modules of the shop.\n\n"
                    . ('' !== trim($arguments['module'] ?? '') ? sprintf("Start with the module \"%s\" (find it with modules_list, query).\n", trim($arguments['module'] ?? '')) : '')
                    . "RULES\n"
                    . "- Read before acting: modules_list, then module_get for the module concerned.\n"
                    . "- Say what a module does and what the storefront loses (impact_if_disabled) before enabling or disabling it.\n"
                    . "- One module per call. module_set_active always runs first with dry_run true; wait for my go before calling it with dry_run false.\n"
                    . "- A payment or carrier module switched off stops orders or deliveries: say so plainly.\n"
                    . "- Installing, upgrading or uninstalling modules is not offered: point me to the back office.\n"
            ),
        ];
    }

    public function getTools(): array
    {
        $name = Schema::string('Technical name of the module, its folder (e.g. "ps_mainmenu"), as modules_list returns it.');

        return [
            new ToolDefinition(
                'modules_list',
                'Modules: list installed modules',
                'Installed modules of this shop as Modules > Module Manager shows them: technical name, display name, installed version and version '
                . 'of the files (needs_upgrade when the files are newer), enabled on this shop or not, author and Module Manager tab. '
                . 'Modules only present on disk, or that the employee profile may not view, are not listed, and no update is looked up online.',
                [
                    'status' => Schema::enum(self::STATUSES, 'enabled or disabled on this shop; all by default.'),
                    'query' => Schema::string('Part of the technical or display name, any case.'),
                ] + Schema::pagination(50, 200),
                [],
                Capability::MODULES_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listModules($args, $ctx)
            ),
            new ToolDefinition(
                'module_get',
                'Modules: read a module',
                'One installed module: the fields of modules_list, the hooks it is attached to on this shop (Design > Positions), '
                . 'whether it has a configuration page, the shops it runs on, and what the storefront loses if it is disabled.',
                ['name' => $name],
                ['name'],
                Capability::MODULES_READ,
                fn (Args $args, AuthContext $ctx): array => $this->getModule($args, $ctx)
            ),
            new ToolDefinition(
                'module_set_active',
                'Modules: enable or disable a module',
                'Enable or disable one installed module on this shop (or, with all_shops, on every shop your account manages), as the Enable / Disable '
                . 'actions of Modules > Module Manager. Always run it first with dry_run true (the default), show the user what changes and what the '
                . 'storefront loses, and wait for their go. Disabling a payment, carrier or other critical module also needs acknowledge_impact true. '
                . 'It clears every cache of the shop, which slows it down while it rebuilds. This MCP module itself cannot be disabled; a module that '
                . 'overrides core classes can only be enabled from the back office, and disabled only on every shop that runs it. '
                . 'Not replayable: on a lost answer, read module_get first.',
                [
                    'name' => $name,
                    'active' => Schema::boolean('true to enable, false to disable.'),
                    'all_shops' => Schema::boolean('Change it on every shop your account manages, not only this one (default false).'),
                    'acknowledge_impact' => Schema::boolean('Required (true) to disable a payment, carrier or critical module, once the user agreed.'),
                    'dry_run' => Schema::boolean('true (default): report only, nothing changes.', true),
                ],
                ['name', 'active'],
                Capability::MODULES_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->setActive($args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listModules(Args $args, AuthContext $ctx): array
    {
        $status = (string) $args->enum('status', self::STATUSES, 'all');
        $query = mb_strtolower(trim((string) $args->string('query', '', 100)));
        $limit = $args->limit(50, 200);
        $offset = $args->offset();

        // Modules the profile may not view are left out before counting, as the Module Manager does.
        $viewable = $ctx->employee->isSuperAdmin() ? null : $this->modules->namesViewableByProfile((int) $ctx->employee->id_profile);
        $modules = array_values(array_filter(
            $this->modules->installed($ctx->idShop),
            static fn (array $module): bool => (null === $viewable || isset($viewable[strtoupper($module['name'])]))
                && ('all' === $status || ('enabled' === $status) === $module['active'])
        ));
        if ('' === $query) {
            // Only the files of the page are read: parsing every module would cost a lot for nothing.
            return [
                'total' => count($modules),
                'offset' => $offset,
                'modules' => array_map([$this, 'describe'], array_slice($modules, $offset, $limit)),
            ];
        }
        $rows = [];
        foreach ($modules as $module) {
            $row = $this->describe($module);
            if (str_contains(mb_strtolower($row['name'] . ' ' . $row['display_name']), $query)) {
                $rows[] = $row;
            }
        }

        return [
            'total' => count($rows),
            'offset' => $offset,
            'modules' => array_slice($rows, $offset, $limit),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getModule(Args $args, AuthContext $ctx): array
    {
        $module = $this->find($args, $ctx);
        $shops = $this->shops->names();
        $impact = ModuleImpact::ofDisabling($module['name'], $this->modules->paymentModules(), $this->modules->carrierModules());

        return $this->describe($module) + [
            'configurable' => $this->files->isConfigurable($module['name']),
            'hooks' => $module['active'] ? $this->modules->hooks($module['id'], $ctx->idShop) : [],
            'enabled_on_shops' => self::shopList($this->modules->shopsWhereEnabled($module['id']), $shops),
            'impact_if_disabled' => $impact,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function setActive(Args $args, AuthContext $ctx): array
    {
        $active = $args->bool('active');
        if (null === $active) {
            throw new InvalidArgumentsException('Argument "active" is required.', 'true to enable, false to disable.');
        }
        $allShops = (bool) $args->bool('all_shops', false);
        $acknowledged = (bool) $args->bool('acknowledge_impact', false);
        $dryRun = (bool) $args->bool('dry_run', true);
        $module = $this->find($args, $ctx);
        $name = $module['name'];

        if (!$active && ModuleImpact::SELF === $name) {
            throw new ForbiddenException(
                'This MCP module cannot disable itself: the answer would never come back and every MCP connection would stop.',
                'Disable it from the back office (Modules > Module Manager) if the user really wants to.'
            );
        }
        $shops = $this->shops->names();
        $targets = $this->targetShops($allShops, $ctx, array_keys($shops));
        ShopAuthority::assertManagesAll($targets, $ctx->employee, 'module');
        $enabledOn = $this->modules->shopsWhereEnabled($module['id']);
        $changing = array_values(array_filter(
            $targets,
            static fn (int $idShop): bool => $active !== in_array($idShop, $enabledOn, true)
        ));
        $report = [
            'module' => $name,
            'active' => $active,
            'enabled_on_shops_before' => self::shopList($enabledOn, $shops),
        ];
        if ([] === $changing) {
            return $report + [
                'changed' => false,
                'reason' => sprintf('The module is already %s on %s.', $active ? 'enabled' : 'disabled', $allShops ? 'every shop your account manages' : 'this shop'),
            ];
        }
        if (!$this->switcher->mayConfigure($module['id'], $ctx->employee)) {
            throw new ForbiddenException(
                sprintf('Your employee profile is not allowed to configure the module %s.', $name),
                'Ask an administrator to grant your profile the "Configure" right on this module (Advanced Parameters > Team > Permissions > Modules).'
            );
        }
        $effects = [
            $active ? 'Its hooks run again on these shops and its back-office pages come back.' : 'Its hooks stop running on these shops; its back-office pages are hidden once no shop runs it. Its settings and data are kept.',
        ];
        $overrides = $this->switcher->overrides($name);
        if ([] !== $overrides) {
            $effects[] = $this->overridesEffect($name, $active, $overrides, array_values(array_diff($enabledOn, $changing)), $shops);
        }
        $effects[] = 'Every cache of the shop is cleared (as the Module Manager does): pages are slower until it rebuilds.';
        $impact = $active ? [] : ModuleImpact::ofDisabling($name, $this->modules->paymentModules(), $this->modules->carrierModules());
        $report += [
            'shops_changed' => self::shopList($changing, $shops),
            'impact' => $impact,
            'effects' => $effects,
            'dry_run' => $dryRun,
        ];
        if ($dryRun) {
            return $report;
        }
        if ([] !== $impact && !$acknowledged) {
            throw new ConflictException(
                sprintf('Disabling %s affects the storefront: %s', $name, implode(' ', $impact)),
                'Tell the user what the shop loses and wait for their go, then call again with acknowledge_impact true.'
            );
        }

        $this->switcher->switch($name, $active, $changing);
        $this->logger->info(sprintf('Module %s %s on shops %s', $name, $active ? 'enabled' : 'disabled', implode(',', $changing)), [
            'id_shop' => $ctx->idShop,
            'id_employee' => (int) $ctx->employee->id,
            'module' => $name,
        ]);

        return ['changed' => true] + $report + ['enabled_on_shops_after' => self::shopList($this->modules->shopsWhereEnabled($module['id']), $shops)];
    }

    /**
     * What happens to the overrides of a module, or why the switch is refused.
     *
     * Enabling installs them, which only the back office can check (see ModuleSwitcher). Disabling
     * removes them for the whole installation (Module::disable() rewrites the override folder and the
     * class index), so it is refused while other shops still run the module.
     *
     * @param list<string> $overrides
     * @param list<int> $stillEnabled shops that keep running the module
     * @param array<int, string> $shops
     */
    private function overridesEffect(string $name, bool $active, array $overrides, array $stillEnabled, array $shops): string
    {
        if ($active) {
            throw new ConflictException(
                sprintf('The module %s overrides core classes (%s): its overrides can only be checked and installed from the back office.', $name, implode(', ', $overrides)),
                'Ask the user to enable it in Modules > Module Manager.'
            );
        }
        if ([] !== $stillEnabled) {
            throw new ConflictException(
                sprintf(
                    'The module %s overrides core classes (%s): disabling it removes its overrides for every shop, while %s still run it.',
                    $name,
                    implode(', ', $overrides),
                    implode(', ', array_map(static fn (int $id): string => $shops[$id] ?? '#' . $id, $stillEnabled))
                ),
                'Disable it on every shop at once (all_shops true, if the user agrees) or from the back office.'
            );
        }

        return sprintf('Its overrides of core classes (%s) are removed: PrestaShop rewrites the files of the override folder and the class index.', implode(', ', $overrides));
    }

    /**
     * The shop of the token, or every shop the employee manages.
     *
     * @param list<int> $shopIds every shop of the installation
     *
     * @return list<int>
     */
    private function targetShops(bool $allShops, AuthContext $ctx, array $shopIds): array
    {
        if (!$allShops) {
            return [$ctx->idShop];
        }
        $employee = $ctx->employee;

        return array_values(array_filter(
            $shopIds,
            static fn (int $idShop): bool => $employee->isSuperAdmin() || \Shop::getTotalShops(false) <= 1 || $employee->hasAuthOnShop($idShop)
        ));
    }

    /**
     * @return array{id: int, name: string, version: string, active: bool}
     */
    private function find(Args $args, AuthContext $ctx): array
    {
        $name = trim($args->requireString('name', 64));
        if (1 !== preg_match(self::NAME_PATTERN, $name)) {
            throw new InvalidArgumentsException('Argument "name" must be a module technical name (letters, digits, "_" and "-").', 'Take it from modules_list.');
        }
        $module = $this->modules->find($name, $ctx->idShop);
        // A module the profile may not view is answered as not installed, as the Module Manager hides it.
        if (null === $module || !$this->switcher->mayView($module['id'], $ctx->employee)) {
            throw new NotFoundException(
                sprintf('No module named "%s" is installed on this shop.', $name),
                'Find its technical name with modules_list. Installing a module is not offered: it is done in the back office.'
            );
        }

        return $module;
    }

    /**
     * @param array{id: int, name: string, version: string, active: bool} $module
     *
     * @return array{name: string, display_name: string, version_installed: string, version_files: string|null, needs_upgrade: bool, active: bool, author: string, tab: string, description: string, files_missing?: bool}
     */
    private function describe(array $module): array
    {
        $files = $this->files->describe($module['name']);
        $row = [
            'name' => $module['name'],
            'display_name' => $files['display_name'] ?? $module['name'],
            'version_installed' => $module['version'],
            'version_files' => null === $files || '' === $files['version'] ? null : $files['version'],
            'needs_upgrade' => null !== $files && '' !== $files['version'] && version_compare($files['version'], $module['version'], '>'),
            'active' => $module['active'],
            'author' => $files['author'] ?? '',
            'tab' => $files['tab'] ?? '',
            'description' => $files['description'] ?? '',
        ];
        if (null === $files) {
            $row['files_missing'] = true;
        }

        return $row;
    }

    /**
     * @param list<int> $ids
     * @param array<int, string> $names
     *
     * @return list<array{id_shop: int, name: string}>
     */
    private static function shopList(array $ids, array $names): array
    {
        return array_map(static fn (int $id): array => ['id_shop' => $id, 'name' => $names[$id] ?? '#' . $id], $ids);
    }
}
