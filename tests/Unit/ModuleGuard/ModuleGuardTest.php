<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ModuleGuard;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\ModuleGuard\GuardResult;
use Mintfull\MintyMcpServer\ModuleGuard\ModuleGuard;
use Mintfull\MintyMcpServer\ModuleGuard\ModuleRequirement;
use Mintfull\MintyMcpServer\ModuleGuard\ModuleRequirements;
use Mintfull\MintyMcpServer\ModuleGuard\TableColumnsRepository;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ModuleGuardTest extends TestCase
{
    private const FULL_STRUCTURE = [
        'demo_item' => ['id_demo_item', 'id_shop', 'label'],
        'demo_item_lang' => ['id_demo_item', 'id_lang', 'title'],
    ];

    /**
     * @param array{id: int, name: string, version: string, active: bool}|null $module
     * @param array<string, list<string>> $columns
     * @param array<string, list<string>> $missing
     */
    #[DataProvider('provideShops')]
    public function testCheck_Shop_GivesTheExpectedStatus(?array $module, array $columns, string $status, array $missing, bool $writes, bool $reads, bool $warns): void
    {
        $guard = $this->guard($module, $columns);

        $result = $guard->check(self::requirement(), 1);

        self::assertSame($status, $result->status);
        self::assertSame($missing, $result->missing);
        self::assertSame($writes, $result->allowsWrite());
        self::assertSame($reads, $result->allowsRead());
        self::assertSame($warns, null !== $result->warning());
    }

    /**
     * @return array<string, array{?array{id: int, name: string, version: string, active: bool}, array<string, list<string>>, string, array<string, list<string>>, bool, bool, bool}>
     */
    public static function provideShops(): array
    {
        return [
            'module absent' => [null, [], GuardResult::NOT_INSTALLED, [], false, true, false],
            'module inactive' => [self::module('1.2.0', false), self::FULL_STRUCTURE, GuardResult::INACTIVE, [], false, true, false],
            'column missing' => [
                self::module('1.2.0'),
                ['demo_item' => ['id_demo_item', 'id_shop'], 'demo_item_lang' => self::FULL_STRUCTURE['demo_item_lang']],
                GuardResult::STRUCTURE_MISSING,
                ['demo_item' => ['label']],
                false,
                false,
                false,
            ],
            'table missing' => [
                self::module('1.2.0'),
                ['demo_item' => self::FULL_STRUCTURE['demo_item']],
                GuardResult::STRUCTURE_MISSING,
                ['demo_item_lang' => []],
                false,
                false,
                false,
            ],
            'version above the tested range, structure complete' => [self::module('2.0.0'), self::FULL_STRUCTURE, GuardResult::UNTESTED_VERSION, [], true, true, true],
            'version below the tested range, structure complete' => [self::module('0.9.0'), self::FULL_STRUCTURE, GuardResult::UNTESTED_VERSION, [], true, true, true],
            'version in range' => [self::module('1.2.0'), self::FULL_STRUCTURE, GuardResult::OK, [], true, true, false],
            'lowest tested version' => [self::module('1.0.0'), self::FULL_STRUCTURE, GuardResult::OK, [], true, true, false],
            'highest tested version' => [self::module('1.5.0'), self::FULL_STRUCTURE, GuardResult::OK, [], true, true, false],
            'version in range, column missing: structure wins' => [
                self::module('1.2.0'),
                ['demo_item' => ['id_demo_item', 'id_shop', 'label'], 'demo_item_lang' => ['id_demo_item', 'id_lang']],
                GuardResult::STRUCTURE_MISSING,
                ['demo_item_lang' => ['title']],
                false,
                false,
                false,
            ],
        ];
    }

    /**
     * @param array{id: int, name: string, version: string, active: bool}|null $module
     * @param array<string, list<string>> $columns
     */
    #[DataProvider('provideRefusedWrites')]
    public function testBeforeWrite_ModuleNotReady_RefusesNamingModuleVersionAndWhatIsMissing(?array $module, array $columns, string $expected): void
    {
        $guard = $this->guard($module, $columns);

        try {
            $guard->beforeWrite(self::requirement(), 1, 'demo_write');
            self::fail('The write should be refused.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('demo_write refused', $e->getMessage());
            self::assertStringContainsString($expected, $e->getMessage());
            self::assertStringContainsString('Nothing was', $e->getMessage());
            self::assertStringContainsString('demomodule', (string) $e->hint());
            // A reset drops the tables of the module, with the menu links or the blocks of the shop.
            self::assertStringNotContainsString('or reset', (string) $e->hint());
        }
    }

    /**
     * @return array<string, array{?array{id: int, name: string, version: string, active: bool}, array<string, list<string>>, string}>
     */
    public static function provideRefusedWrites(): array
    {
        return [
            'module absent' => [null, [], 'demomodule is not installed'],
            'module inactive' => [self::module('1.2.0', false), self::FULL_STRUCTURE, 'demomodule 1.2.0 is installed but not enabled'],
            'column missing' => [
                self::module('1.2.0'),
                ['demo_item' => ['id_demo_item', 'id_shop'], 'demo_item_lang' => self::FULL_STRUCTURE['demo_item_lang']],
                'demomodule 1.2.0 lacks what the tool uses (ps_demo_item.label missing)',
            ],
            'table missing' => [self::module('1.2.0'), ['demo_item' => self::FULL_STRUCTURE['demo_item']], '(table ps_demo_item_lang missing)'],
        ];
    }

    public function testBeforeWrite_VersionAboveRangeWithStructure_AllowsWithAWarning(): void
    {
        $warnings = $this->guard(self::module('2.0.0'), self::FULL_STRUCTURE)->beforeWrite(self::requirement(), 1, 'demo_write');

        self::assertCount(1, $warnings);
        self::assertStringContainsString('demomodule 2.0.0 is installed', $warnings[0]);
        self::assertStringContainsString('tested with demomodule 1.0.0 to 1.5.0', $warnings[0]);
    }

    public function testBeforeWrite_VersionInRange_AllowsWithoutWarning(): void
    {
        self::assertSame([], $this->guard(self::module('1.2.0'), self::FULL_STRUCTURE)->beforeWrite(self::requirement(), 1, 'demo_write'));
    }

    /**
     * @param array{id: int, name: string, version: string, active: bool}|null $module
     * @param array<string, list<string>> $columns
     */
    #[DataProvider('provideAllowedReads')]
    public function testBeforeRead_StructureNotMissing_Allows(?array $module, array $columns, int $warnings): void
    {
        self::assertCount($warnings, $this->guard($module, $columns)->beforeRead(self::requirement(), 1, 'demo_read'));
    }

    /**
     * @return array<string, array{?array{id: int, name: string, version: string, active: bool}, array<string, list<string>>, int}>
     */
    public static function provideAllowedReads(): array
    {
        return [
            'module absent: left to the tool' => [null, [], 0],
            'module inactive: left to the tool' => [self::module('1.2.0', false), [], 0],
            'version above the tested range' => [self::module('2.0.0'), self::FULL_STRUCTURE, 1],
            'version in range' => [self::module('1.2.0'), self::FULL_STRUCTURE, 0],
        ];
    }

    public function testBeforeRead_ColumnMissing_Refuses(): void
    {
        $guard = $this->guard(self::module('2.0.0'), ['demo_item' => ['id_demo_item'], 'demo_item_lang' => self::FULL_STRUCTURE['demo_item_lang']]);

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('ps_demo_item.id_shop, ps_demo_item.label missing');

        $guard->beforeRead(self::requirement(), 1, 'demo_read');
    }

    public function testCheck_InformationSchemaUnreadable_RefusesWritesAllowsReadsWithWarningAndLogs(): void
    {
        $modules = $this->createMock(ModuleRepository::class);
        $modules->method('find')->willReturn(self::module('1.2.0'));
        $columns = $this->createMock(TableColumnsRepository::class);
        $columns->method('columns')->willThrowException(new \RuntimeException('access denied'));
        $logger = $this->createMock(ModuleLogger::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('access denied'));
        $guard = new ModuleGuard($modules, $columns, $logger);

        self::assertSame(GuardResult::UNCHECKED, $guard->check(self::requirement(), 1)->status);
        self::assertCount(1, $guard->beforeRead(self::requirement(), 1, 'demo_read'));
        $this->expectException(ConflictException::class);
        $guard->beforeWrite(self::requirement(), 1, 'demo_write');
    }

    public function testCheck_ModuleTableUnreadable_UncheckedLoggedWithTheModuleNameAndWritesRefused(): void
    {
        $modules = $this->createMock(ModuleRepository::class);
        $modules->method('find')->willThrowException(new \RuntimeException('table ps_module is locked'));
        $columns = $this->createMock(TableColumnsRepository::class);
        $columns->expects(self::never())->method('columns');
        $logger = $this->createMock(ModuleLogger::class);
        $logger->expects(self::once())->method('error')->with(self::logicalAnd(self::stringContains('demomodule'), self::stringContains('table ps_module is locked')));
        $guard = new ModuleGuard($modules, $columns, $logger);

        $result = $guard->check(self::requirement(), 1);

        self::assertSame(GuardResult::UNCHECKED, $result->status);
        self::assertNull($result->installedVersion);
        self::assertFalse($result->allowsWrite());
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('demo_write refused: the tables of the module demomodule could not be checked');
        $guard->beforeWrite(self::requirement(), 1, 'demo_write');
    }

    public function testCheck_ModuleQueryFailsWithoutException_IsUncheckedNotMissing(): void
    {
        $db = new \Db();
        $db->errorNumber = 1205;
        $guard = new ModuleGuard(new ModuleRepository($db), $this->createStub(TableColumnsRepository::class), $this->createStub(ModuleLogger::class));

        self::assertSame(GuardResult::UNCHECKED, $guard->check(self::requirement(), 1)->status);

        $db->errorNumber = 0;
        self::assertSame(GuardResult::NOT_INSTALLED, $guard->check(self::requirement(), 2)->status);
    }

    public function testCheck_SameRequest_ReadsTheDatabaseOncePerModuleAndShop(): void
    {
        $modules = $this->createMock(ModuleRepository::class);
        $modules->expects(self::exactly(2))->method('find')->willReturn(self::module('1.2.0'));
        $columns = $this->createMock(TableColumnsRepository::class);
        $columns->expects(self::exactly(2))->method('columns')->with(['demo_item', 'demo_item_lang'])->willReturn(self::FULL_STRUCTURE);
        $guard = new ModuleGuard($modules, $columns, $this->createStub(ModuleLogger::class));

        $guard->beforeWrite(self::requirement(), 1, 'demo_write');
        $guard->beforeRead(self::requirement(), 1, 'demo_read');
        $guard->check(self::requirement(), 1);
        $guard->check(self::requirement(), 2);
    }

    public function testCheck_ColumnNamesInAnotherCase_AreFound(): void
    {
        $requirement = new ModuleRequirement('demomodule', 'Demo', '1.0.0', '1.5.0', ['demo_item' => ['ID_Demo_Item']], 'demo_*');

        $result = $this->guard(self::module('1.2.0'), ['demo_item' => ['id_demo_item']])->check($requirement, 1);

        self::assertSame(GuardResult::OK, $result->status);
    }

    public function testRequirements_DeclaredModules_CoverTheColumnsTheToolsUse(): void
    {
        $menu = ModuleRequirements::mainMenu();
        $blocks = ModuleRequirements::prettyBlocks();
        $reviews = ModuleRequirements::productComments();

        self::assertSame(['ps_mainmenu', 'prettyblocks', 'productcomments'], array_map(static fn (ModuleRequirement $r): string => $r->module, ModuleRequirements::all()));
        self::assertSame(['linksmenutop', 'linksmenutop_lang'], array_keys($menu->tables));
        self::assertContains('new_window', $menu->tables['linksmenutop']);
        self::assertContains('link', $menu->tables['linksmenutop_lang']);
        self::assertSame(['prettyblocks'], array_keys($blocks->tables));
        foreach (['id_prettyblocks', 'instance_id', 'config', 'state', 'zone_name', 'position', 'id_shop', 'id_lang', 'date_upd'] as $column) {
            self::assertContains($column, $blocks->tables['prettyblocks']);
        }
        self::assertSame(
            ['product_comment', 'product_comment_grade', 'product_comment_report', 'product_comment_usefulness', 'product_comment_criterion_lang'],
            array_keys($reviews->tables)
        );
        self::assertSame([], $reviews->exemptTools);
        foreach (ModuleRequirements::all() as $requirement) {
            self::assertTrue(version_compare($requirement->minTestedVersion, $requirement->maxTestedVersion, '<='), $requirement->module);
        }
        // pb_search_link_target only reads core tables; pb_list_revisions reads ps_prettyblocks (the block's type) and stays guarded.
        self::assertSame(['pb_search_link_target'], $blocks->exemptTools);
        self::assertSame([], $menu->exemptTools);
    }

    /**
     * @param array{id: int, name: string, version: string, active: bool}|null $module
     * @param array<string, list<string>> $columns
     */
    private function guard(?array $module, array $columns): ModuleGuard
    {
        $modules = $this->createMock(ModuleRepository::class);
        $modules->method('find')->with('demomodule', self::anything())->willReturn($module);
        $repository = $this->createMock(TableColumnsRepository::class);
        $repository->method('columns')->willReturn($columns);

        return new ModuleGuard($modules, $repository, $this->createStub(ModuleLogger::class));
    }

    private static function requirement(): ModuleRequirement
    {
        return new ModuleRequirement('demomodule', 'Demo module', '1.0.0', '1.5.0', self::FULL_STRUCTURE, 'demo_*');
    }

    /**
     * @return array{id: int, name: string, version: string, active: bool}
     */
    private static function module(string $version, bool $active = true): array
    {
        return ['id' => 7, 'name' => 'demomodule', 'version' => $version, 'active' => $active];
    }
}
