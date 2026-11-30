<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ShopAdmin;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleFiles;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleRepository;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleSwitcher;
use Mintfull\MintyMcpServer\ShopAdmin\ShopDirectory;
use Mintfull\MintyMcpServer\Tool\ModuleTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class ModuleToolsTest extends ShopAdminTestCase
{
    private ModuleRepository&MockObject $modules;
    private ModuleFiles&MockObject $files;
    private ModuleSwitcher&MockObject $switcher;
    private ShopDirectory&MockObject $shops;

    /** @var list<string> modules the profile may not view: technical names for modules_list, "id<N>" for mayView */
    private array $hidden = [];

    protected function setUp(): void
    {
        $this->modules = $this->createMock(ModuleRepository::class);
        $this->files = $this->createMock(ModuleFiles::class);
        $this->switcher = $this->createMock(ModuleSwitcher::class);
        $this->shops = $this->createMock(ShopDirectory::class);
        $this->shops->method('names')->willReturn([1 => 'Main', 2 => 'Outlet']);
        $this->files->method('describe')->willReturnCallback(static fn (string $name): array => [
            'display_name' => ucfirst($name),
            'version' => 'ps_old' === $name ? '2.0.0' : '1.0.0',
            'author' => 'PrestaShop',
            'tab' => 'front_office_features',
            'description' => '',
        ]);
        $this->modules->method('paymentModules')->willReturn(['ps_wirepayment']);
        $this->modules->method('carrierModules')->willReturn([]);
        $this->switcher->method('mayConfigure')->willReturn(true);
        $this->switcher->method('mayView')->willReturnCallback(fn (int $id): bool => !in_array('id' . $id, $this->hidden, true));
        // Every module of these tests may be viewed, except the ones named in $hidden.
        $this->modules->method('namesViewableByProfile')->willReturnCallback(fn (int $idProfile): array => array_diff_key(
            array_fill_keys(array_merge(['PS_OLD', 'PS_BANNER', 'PS_MAINMENU', 'PS_WIREPAYMENT', 'SECRET_ERP'], array_map(static fn (int $i): string => 'MOD' . $i, range(1, 30))), true),
            array_fill_keys(array_map('strtoupper', $this->hidden), true)
        ));
    }

    protected function provider(): ToolProviderInterface
    {
        return new ModuleTools($this->modules, $this->files, $this->switcher, $this->shops, $this->createStub(ModuleLogger::class));
    }

    /**
     * @param array{0: Capability, 1: bool, 2: bool, 3: bool} $expected
     */
    #[DataProvider('expectedTools')]
    public function testGetTools_EachTool_HasItsCapabilityAndAnnotations(string $name, array $expected): void
    {
        $this->assertAnnotations($name, $expected);
    }

    /**
     * @return array<string, array{string, array{Capability, bool, bool, bool}}>
     */
    public static function expectedTools(): array
    {
        return [
            'modules_list' => ['modules_list', [Capability::MODULES_READ, true, false, true]],
            'module_get' => ['module_get', [Capability::MODULES_READ, true, false, true]],
            'module_set_active' => ['module_set_active', [Capability::MODULES_UPDATE, false, true, false]],
        ];
    }

    public function testListModules_StatusAndQuery_FilterAndFlagUpgrades(): void
    {
        $this->modules->method('installed')->willReturn([
            ['id' => 1, 'name' => 'ps_old', 'version' => '1.0.0', 'active' => true],
            ['id' => 2, 'name' => 'ps_banner', 'version' => '1.0.0', 'active' => false],
            ['id' => 3, 'name' => 'ps_mainmenu', 'version' => '1.0.0', 'active' => true],
        ]);

        $result = $this->call('modules_list', ['status' => 'enabled', 'query' => 'OLD']);

        self::assertSame(1, $result['total']);
        self::assertSame('ps_old', $result['modules'][0]['name']);
        self::assertSame('2.0.0', $result['modules'][0]['version_files']);
        self::assertTrue($result['modules'][0]['needs_upgrade']);
    }

    /**
     * @param array<string, mixed> $arguments
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('invalidNames')]
    public function testGetModule_BadOrUnknownName_IsRefused(array $arguments, string $exception): void
    {
        $this->modules->method('find')->willReturn(null);

        $this->expectException($exception);

        $this->call('module_get', $arguments);
    }

    /**
     * @return array<string, array{array<string, mixed>, class-string<\Throwable>}>
     */
    public static function invalidNames(): array
    {
        return [
            'missing' => [[], InvalidArgumentsException::class],
            'path' => [['name' => '../config'], InvalidArgumentsException::class],
            'not installed' => [['name' => 'ps_unknown'], NotFoundException::class],
        ];
    }

    public function testGetModule_PaymentModule_ListsHooksShopsAndImpact(): void
    {
        $this->modules->method('find')->willReturn(['id' => 7, 'name' => 'ps_wirepayment', 'version' => '1.0.0', 'active' => true]);
        $this->modules->method('hooks')->willReturn([['hook' => 'paymentOptions', 'position' => 1]]);
        $this->modules->method('shopsWhereEnabled')->willReturn([1, 2]);
        $this->files->method('isConfigurable')->willReturn(true);

        $result = $this->call('module_get', ['name' => 'ps_wirepayment']);

        self::assertTrue($result['configurable']);
        self::assertSame([['hook' => 'paymentOptions', 'position' => 1]], $result['hooks']);
        self::assertSame([['id_shop' => 1, 'name' => 'Main'], ['id_shop' => 2, 'name' => 'Outlet']], $result['enabled_on_shops']);
        self::assertStringContainsString('payment module', $result['impact_if_disabled'][0]);
    }

    public function testSetActive_DisableItself_IsForbidden(): void
    {
        $this->modules->method('find')->willReturn(['id' => 9, 'name' => 'mintymcpserver', 'version' => '1.0.0', 'active' => true]);
        $this->switcher->expects(self::never())->method('switch');

        $this->expectException(ForbiddenException::class);

        $this->call('module_set_active', ['name' => 'mintymcpserver', 'active' => false, 'dry_run' => false]);
    }

    public function testSetActive_ActiveMissing_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);

        $this->call('module_set_active', ['name' => 'ps_banner']);
    }

    public function testSetActive_DefaultDryRun_ReportsImpactWithoutSwitching(): void
    {
        $this->modules->method('find')->willReturn(['id' => 7, 'name' => 'ps_wirepayment', 'version' => '1.0.0', 'active' => true]);
        $this->modules->method('shopsWhereEnabled')->willReturn([1]);
        $this->switcher->expects(self::never())->method('switch');

        $result = $this->call('module_set_active', ['name' => 'ps_wirepayment', 'active' => false]);

        self::assertTrue($result['dry_run']);
        self::assertSame([['id_shop' => 1, 'name' => 'Main']], $result['shops_changed']);
        self::assertNotEmpty($result['impact']);
    }

    public function testSetActive_CriticalModuleWithoutAcknowledge_IsRefused(): void
    {
        $this->modules->method('find')->willReturn(['id' => 7, 'name' => 'ps_wirepayment', 'version' => '1.0.0', 'active' => true]);
        $this->modules->method('shopsWhereEnabled')->willReturn([1]);
        $this->switcher->expects(self::never())->method('switch');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('payment module');

        $this->call('module_set_active', ['name' => 'ps_wirepayment', 'active' => false, 'dry_run' => false]);
    }

    public function testSetActive_CriticalModuleAcknowledged_SwitchesThisShop(): void
    {
        $this->modules->method('find')->willReturn(['id' => 7, 'name' => 'ps_wirepayment', 'version' => '1.0.0', 'active' => true]);
        $this->modules->method('shopsWhereEnabled')->willReturnOnConsecutiveCalls([1, 2], [2]);
        $this->switcher->expects(self::once())->method('switch')->with('ps_wirepayment', false, [1]);

        $result = $this->call('module_set_active', ['name' => 'ps_wirepayment', 'active' => false, 'dry_run' => false, 'acknowledge_impact' => true]);

        self::assertTrue($result['changed']);
        self::assertSame([['id_shop' => 2, 'name' => 'Outlet']], $result['enabled_on_shops_after']);
    }

    public function testSetActive_AlreadyInState_ChangesNothing(): void
    {
        $this->modules->method('find')->willReturn(['id' => 3, 'name' => 'ps_banner', 'version' => '1.0.0', 'active' => true]);
        $this->modules->method('shopsWhereEnabled')->willReturn([1]);
        $this->switcher->expects(self::never())->method('switch');

        $result = $this->call('module_set_active', ['name' => 'ps_banner', 'active' => true, 'dry_run' => false]);

        self::assertFalse($result['changed']);
    }

    public function testSetActive_AllShopsMultistore_OnlyTouchesShopsTheEmployeeManages(): void
    {
        \Shop::$multistore = true;
        $this->modules->method('find')->willReturn(['id' => 3, 'name' => 'ps_banner', 'version' => '1.0.0', 'active' => false]);
        $this->modules->method('shopsWhereEnabled')->willReturn([]);
        $this->switcher->expects(self::once())->method('switch')->with('ps_banner', true, [1]);

        $this->call('module_set_active', ['name' => 'ps_banner', 'active' => true, 'all_shops' => true, 'dry_run' => false]);
    }

    public function testListModules_NoQuery_ReadsTheFilesOfThePageOnly(): void
    {
        $this->modules->method('installed')->willReturn(array_map(
            static fn (int $id): array => ['id' => $id, 'name' => 'mod' . $id, 'version' => '1.0.0', 'active' => true],
            range(1, 30)
        ));
        $files = $this->createMock(ModuleFiles::class);
        $files->expects(self::exactly(5))->method('describe')->willReturn(null);
        $this->files = $files;

        $result = $this->call('modules_list', ['limit' => 5, 'offset' => 10]);

        self::assertSame(30, $result['total']);
        self::assertSame(['mod11', 'mod12', 'mod13', 'mod14', 'mod15'], array_column($result['modules'], 'name'));
    }

    public function testSetActive_EnableModuleWithOverrides_DryRunAlreadyRefusesIt(): void
    {
        $switcher = $this->switcherWithOverrides(['Cart']);
        $switcher->expects(self::never())->method('switch');
        $this->modules->method('find')->willReturn(['id' => 3, 'name' => 'ps_banner', 'version' => '1.0.0', 'active' => false]);
        $this->modules->method('shopsWhereEnabled')->willReturn([]);

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('overrides core classes (Cart)');

        $this->call('module_set_active', ['name' => 'ps_banner', 'active' => true]);
    }

    public function testSetActive_DisableModuleWithOverridesStillRunOnAnotherShop_IsAConflict(): void
    {
        \Shop::$multistore = true;
        $switcher = $this->switcherWithOverrides(['Cart']);
        $switcher->expects(self::never())->method('switch');
        $this->modules->method('find')->willReturn(['id' => 3, 'name' => 'ps_banner', 'version' => '1.0.0', 'active' => true]);
        $this->modules->method('shopsWhereEnabled')->willReturn([1, 2]);

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('Outlet still run it');

        $this->call('module_set_active', ['name' => 'ps_banner', 'active' => false]);
    }

    public function testSetActive_DisableModuleWithOverridesOnEveryShop_DryRunSaysOverridesAreRemoved(): void
    {
        $switcher = $this->switcherWithOverrides(['Cart', 'Product']);
        $switcher->expects(self::never())->method('switch');
        $this->modules->method('find')->willReturn(['id' => 3, 'name' => 'ps_banner', 'version' => '1.0.0', 'active' => true]);
        $this->modules->method('shopsWhereEnabled')->willReturn([1]);

        $result = $this->call('module_set_active', ['name' => 'ps_banner', 'active' => false]);

        self::assertTrue($result['dry_run']);
        self::assertStringContainsString('overrides of core classes (Cart, Product) are removed', implode(' ', $result['effects']));
    }

    public function testSetActive_ProfileCannotConfigureModule_IsForbidden(): void
    {
        $switcher = $this->createMock(ModuleSwitcher::class);
        $switcher->method('mayConfigure')->willReturn(false);
        $switcher->method('mayView')->willReturn(true);
        $switcher->expects(self::never())->method('switch');
        $this->switcher = $switcher;
        $this->modules->method('find')->willReturn(['id' => 3, 'name' => 'ps_banner', 'version' => '1.0.0', 'active' => false]);
        $this->modules->method('shopsWhereEnabled')->willReturn([]);

        $this->expectException(ForbiddenException::class);

        $this->call('module_set_active', ['name' => 'ps_banner', 'active' => true, 'dry_run' => false]);
    }

    public function testListModules_ModuleTheProfileMayNotView_IsLeftOutBeforeCountingAndPaging(): void
    {
        $this->hidden = ['secret_erp', 'id9'];
        $this->modules->method('installed')->willReturn([
            ['id' => 2, 'name' => 'ps_banner', 'version' => '1.0.0', 'active' => true],
            ['id' => 9, 'name' => 'secret_erp', 'version' => '3.0.7', 'active' => true],
            ['id' => 3, 'name' => 'ps_mainmenu', 'version' => '1.0.0', 'active' => true],
        ]);

        $page = $this->call('modules_list', ['limit' => 1, 'offset' => 1]);
        $search = $this->call('modules_list', ['query' => 'secret']);

        self::assertSame(2, $page['total']);
        self::assertSame(['ps_mainmenu'], array_column($page['modules'], 'name'));
        self::assertSame(0, $search['total']);
    }

    public function testListModules_SuperAdmin_SeesEveryModuleWithoutReadingRoles(): void
    {
        $modules = $this->createMock(ModuleRepository::class);
        $modules->method('installed')->willReturn([
            ['id' => 2, 'name' => 'ps_banner', 'version' => '1.0.0', 'active' => true],
            ['id' => 9, 'name' => 'secret_erp', 'version' => '3.0.7', 'active' => true],
        ]);
        $modules->expects(self::never())->method('namesViewableByProfile');
        $this->modules = $modules;
        $admin = new \Employee();
        $admin->superAdmin = true;

        self::assertSame(2, $this->call('modules_list', [], $admin)['total']);
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function toolsReadingOneModule(): array
    {
        return [
            'module_get' => ['module_get', ['name' => 'secret_erp']],
            'module_set_active' => ['module_set_active', ['name' => 'secret_erp', 'active' => false]],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('toolsReadingOneModule')]
    public function testFind_ModuleTheProfileMayNotView_IsAnsweredAsNotInstalled(string $toolName, array $arguments): void
    {
        $this->hidden = ['id9'];
        $this->modules->method('find')->willReturn(['id' => 9, 'name' => 'secret_erp', 'version' => '3.0.7', 'active' => true]);
        $this->modules->expects(self::never())->method('hooks');
        $this->switcher->expects(self::never())->method('switch');

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('No module named "secret_erp" is installed');

        $this->call($toolName, $arguments);
    }

    /**
     * @param list<string> $overrides
     */
    private function switcherWithOverrides(array $overrides): ModuleSwitcher&MockObject
    {
        $switcher = $this->createMock(ModuleSwitcher::class);
        $switcher->method('mayConfigure')->willReturn(true);
        $switcher->method('mayView')->willReturn(true);
        $switcher->method('overrides')->willReturn($overrides);
        $this->switcher = $switcher;

        return $switcher;
    }
}
