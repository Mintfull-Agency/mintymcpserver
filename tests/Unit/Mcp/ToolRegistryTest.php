<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Mcp;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Mcp\Compact\CompactToolList;
use Mintfull\MintyMcpServer\Mcp\PromptDefinition;
use Mintfull\MintyMcpServer\Mcp\PromptProviderInterface;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ExtensionRight;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use Mintfull\MintyMcpServer\Security\RightInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixtures/modules/mymodule/MyModuleReport.php';
require_once __DIR__ . '/Fixtures/modules/othermodule/OtherModuleThing.php';
require_once __DIR__ . '/Fixtures/modules/mymodule/MyModuleSubclasses.php';
require_once __DIR__ . '/Fixtures/modules/MixedCase/MixedCaseItem.php';
require_once __DIR__ . '/Fixtures/linked-src/LinkedThing.php';

final class ToolRegistryTest extends TestCase
{
    public const MODULES_DIR = __DIR__ . '/Fixtures/modules';

    public function testAdd_ToolBoundToACapabilityCase_StillWorks(): void
    {
        $registry = new ToolRegistry($this->catalog());
        $registry->add(self::tool('reports_read', Capability::STATS_READ, [Capability::PERSONAL_DATA_READ]));

        self::assertSame([Capability::STATS_READ, Capability::PERSONAL_DATA_READ], $registry->get('reports_read')?->requiredCapabilities());
        self::assertSame([], $registry->visibleFor(self::context([Capability::STATS_READ])));
        self::assertCount(1, $registry->visibleFor(self::context([Capability::STATS_READ, Capability::PERSONAL_DATA_READ])));
    }

    public function testAdd_ToolBoundToADeclaredExtensionRight_IsVisibleOnlyWithThatRight(): void
    {
        $registry = new ToolRegistry($this->catalog());
        // The module passes its own instance: rights are compared by identifier.
        $registry->add(self::tool('reports_update', self::right()));

        self::assertSame([], $registry->visibleFor(self::context([Capability::STATS_READ])));
        self::assertSame(['reports_update'], array_map(
            static fn (ToolDefinition $tool): string => $tool->name,
            $registry->visibleFor(self::context([self::right()]))
        ));
    }

    public function testAdd_ToolBoundToAnUndeclaredExtensionRight_IsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('mymodule.undeclared');

        (new ToolRegistry($this->catalog()))->add(self::tool('reports_update', new ExtensionRight('mymodule.undeclared', 'AdminMyModule', 'update', 'Undeclared')));
    }

    public function testAddPrompt_BoundToAnUndeclaredExtensionRight_IsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ToolRegistry($this->catalog()))->addPrompt(new PromptDefinition(
            'reports_prompt',
            'Reports',
            'Reports',
            [],
            [new ExtensionRight('mymodule.undeclared', 'AdminMyModule', 'read', 'Undeclared')],
            static fn (): string => 'text'
        ));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reservedNameProvider(): iterable
    {
        foreach (CompactToolList::META_TOOLS as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('reservedNameProvider')]
    public function testAdd_CompactModeName_IsRefused(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ToolRegistry())->add(self::tool($name, Capability::PRODUCTS_READ));
    }

    public function testAdd_NameOfABuiltInTool_IsRefused(): void
    {
        $registry = new ToolRegistry();
        $registry->add(self::tool('products_search', Capability::PRODUCTS_READ));

        $this->expectException(\InvalidArgumentException::class);
        $registry->add(self::tool('products_search', Capability::PRODUCTS_READ));
    }

    public function testReserveNamesOf_ProviderNotRegistered_KeepsItsToolAndPromptNames(): void
    {
        $registry = new ToolRegistry();
        $registry->reserveNamesOf(new class () implements ToolProviderInterface, PromptProviderInterface {
            public function getTools(): array
            {
                return [new ToolDefinition('pb_get_zone', 'Zone', 'Zone', [], [], Capability::CONTENT_READ, static fn (): array => [])];
            }

            public function getPrompts(): array
            {
                return [new PromptDefinition('pb_compose', 'Compose', 'Compose', [], [Capability::CONTENT_READ], static fn (): string => '')];
            }
        });

        self::assertNull($registry->get('pb_get_zone'));
        try {
            $registry->add(self::tool('pb_get_zone', Capability::CONTENT_READ));
            self::fail('A reserved tool name was accepted.');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $registry->addPrompt(new PromptDefinition('pb_compose', 'Compose', 'Compose', [], [Capability::CONTENT_READ], static fn (): string => ''));
    }

    /**
     * @return iterable<string, array{RightInterface}>
     */
    public static function readRightProvider(): iterable
    {
        yield 'built-in read right' => [Capability::PRODUCTS_READ];
        yield 'module read right' => [new ExtensionRight('mymodule.reports.read', 'AdminMyModuleReports', 'read', 'Read the reports')];
    }

    #[DataProvider('readRightProvider')]
    public function testAdd_WriteToolBoundToAReadRightOnly_IsRefused(RightInterface $right): void
    {
        $catalog = $this->catalog();
        $catalog->register(new ExtensionRight('mymodule.reports.read', 'AdminMyModuleReports', 'read', 'Read the reports'), 'mymodule');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('requires no write right');

        (new ToolRegistry($catalog))->add(new ToolDefinition('reports_purge', 'Purge', 'Purge', [], [], $right, static fn (): array => [], readOnly: false, destructive: true));
    }

    public function testAdd_WriteToolBoundToAModuleWriteRight_IsAccepted(): void
    {
        $registry = new ToolRegistry($this->catalog());
        $registry->add(new ToolDefinition('reports_update', 'Update', 'Update', [], [], Capability::STATS_READ, static fn (): array => [], readOnly: false, alsoRequires: [self::right()]));

        self::assertNotNull($registry->get('reports_update'));
    }

    /**
     * @return iterable<string, array{array<mixed>, array<mixed>}>
     */
    public static function malformedSchemaProvider(): iterable
    {
        yield 'properties as a list' => [['month'], []];
        yield 'schema not an array' => [['month' => 'string'], []];
        yield 'required not in properties' => [['month' => ['type' => 'string']], ['year']];
        yield 'required not a list' => [['month' => ['type' => 'string']], ['a' => 'month']];
    }

    /**
     * @param array<mixed> $properties
     * @param array<mixed> $required
     */
    #[DataProvider('malformedSchemaProvider')]
    public function testAdd_MalformedInputSchema_IsRefused(array $properties, array $required): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ToolRegistry())->add(new ToolDefinition('reports_get', 'Get', 'Get', $properties, $required, Capability::STATS_READ, static fn (): array => []));
    }

    public function testAddPrompt_MalformedArgument_IsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ToolRegistry())->addPrompt(new PromptDefinition('reports_prompt', 'Reports', 'Reports', [['name' => 'month']], [Capability::STATS_READ], static fn (): string => 'text'));
    }

    public function testIsVisibleFor_ToolNotInTheRegistry_IsFalse(): void
    {
        $registry = new ToolRegistry();
        $registry->add(self::tool('products_search', Capability::PRODUCTS_READ));
        $context = self::context([Capability::PRODUCTS_READ]);

        self::assertTrue($registry->isVisibleFor($registry->get('products_search') ?? self::fail(), $context));
        self::assertFalse($registry->isVisibleFor(self::tool('products_search', Capability::PRODUCTS_READ), $context));
    }

    public function testAdd_HistoryTools_NeedNoRightOfTheirOwn(): void
    {
        $registry = new ToolRegistry($this->catalog());
        $registry->add(new ToolDefinition('changes_list', 'T', 'D', [], [], null, static fn (): array => []));
        $registry->add(new ToolDefinition('change_revert', 'T', 'D', [], [], null, static fn (): array => [], readOnly: false));
        $registry->add(new ToolDefinition('changes_revert_batch', 'T', 'D', [], [], null, static fn (): array => [], readOnly: false));

        self::assertCount(3, $registry->visibleFor(self::context([])));
    }

    public function testAdd_OtherWriteToolWithoutRight_IsStillRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ToolRegistry($this->catalog()))->add(new ToolDefinition('mass_revert', 'T', 'D', [], [], null, static fn (): array => [], readOnly: false));
    }

    public function testAddProvider_OneToolRefused_RegistersNoneOfItsToolsAndPrompts(): void
    {
        $registry = new ToolRegistry($this->catalog());
        $registry->add(self::tool('reports_list', self::right()));
        $provider = new class () implements ToolProviderInterface, PromptProviderInterface {
            public function getTools(): array
            {
                return [
                    new ToolDefinition('reports_export', 'T', 'D', [], [], Capability::STATS_READ, static fn (): array => []),
                    new ToolDefinition('reports_purge', 'T', 'D', [], [], null, static fn (): array => [], readOnly: false),
                ];
            }

            public function getPrompts(): array
            {
                return [new PromptDefinition('reports_brief', 'Brief', 'Brief', [], [Capability::STATS_READ], static fn (): string => '')];
            }
        };

        try {
            $registry->addProvider($provider);
            self::fail('A tool without a right was accepted.');
        } catch (\InvalidArgumentException) {
        }

        self::assertNull($registry->get('reports_export'), 'The valid tool before the refused one is not left behind.');
        self::assertNull($registry->prompt('reports_brief'));
        self::assertNotNull($registry->get('reports_list'), 'Tools registered before the provider stay.');
        // Nothing of the provider holds its names: once fixed, it registers.
        $registry->add(self::tool('reports_export', Capability::STATS_READ));
    }

    public function testAdd_ObjectRightsForAModuleClass_AreKept(): void
    {
        $registry = new ToolRegistry($this->catalog(), self::MODULES_DIR);
        $registry->add(self::writeTool(['MyModuleReport' => ['delete' => self::right()]]));

        self::assertSame('mymodule.reports.update', $registry->get('reports_create')?->objectRights['MyModuleReport']['delete']->id());
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function invalidObjectRightsProvider(): iterable
    {
        yield 'core class with a right of its own' => [['Product' => ['delete' => Capability::PRODUCTS_UPDATE]], 'Product'];
        yield 'customer account, never removed by an undo' => [['Customer' => ['delete' => Capability::CUSTOMERS_UPDATE]], 'Customer'];
        yield 'namespaced customer account' => [['MyModule\\Customer' => ['delete' => Capability::CUSTOMERS_UPDATE]], 'Customer'];
        yield 'leading backslash, never what get_class() gives' => [['\\MyModuleReport' => ['delete' => Capability::STATS_READ]], 'MyModuleReport'];
        yield 'read right' => [['MyModuleReport' => ['delete' => Capability::STATS_READ]], 'MyModuleReport'];
        yield 'no delete key' => [['MyModuleReport' => ['create' => Capability::PRODUCTS_CREATE]], 'MyModuleReport'];
        yield 'not a right' => [['MyModuleReport' => ['delete' => 'mymodule.reports.update']], 'MyModuleReport'];
        yield 'right no module declared' => [['MyModuleReport' => ['delete' => new ExtensionRight('mymodule.undeclared', 'AdminMyModule', 'delete', 'Undeclared')]], 'mymodule.undeclared'];
        // A core class the maps do not cover: an undo would delete an employee account with a module right.
        yield 'core class outside the maps' => [['Employee' => ['delete' => self::right()]], 'Employee'];
        yield 'class of another module' => [['OtherModuleThing' => ['delete' => self::right()]], 'OtherModuleThing'];
        yield 'class of the module that is not an ObjectModel' => [['MyModuleReportFormatter' => ['delete' => self::right()]], 'MyModuleReportFormatter'];
        yield 'class that does not exist' => [['MyModuleMissing' => ['delete' => self::right()]], 'MyModuleMissing'];
        yield 'core right instead of a right of the module' => [['MyModuleReport' => ['delete' => Capability::PRODUCTS_DELETE]], 'MyModuleReport'];
        yield 'right of another module' => [['MyModuleReport' => ['delete' => self::otherModuleRight()]], 'MyModuleReport'];
        // Defined in the module, but an undo would delete a real product with the module's right.
        yield 'subclass of a core class' => [['MyModuleShopProduct' => ['delete' => self::right()]], 'MyModuleShopProduct'];
        yield 'subclass of the customer account' => [['MyModuleCustomer' => ['delete' => self::right()]], 'MyModuleCustomer'];
    }

    public function testAdd_ObjectRightsOnASubclassOfAnotherClassOfTheModule_AreKept(): void
    {
        $registry = new ToolRegistry($this->catalog(), self::MODULES_DIR);
        $registry->add(self::writeTool(['MyModuleArchivedReport' => ['delete' => self::right()]]));

        self::assertNotNull($registry->get('reports_create'));
    }

    public function testAdd_ObjectRightsOfAModuleInstalledThroughASymbolicLink_AreKept(): void
    {
        $modulesDir = sys_get_temp_dir() . '/minty-modules-' . bin2hex(random_bytes(4));
        mkdir($modulesDir);
        try {
            if (!@symlink(__DIR__ . '/Fixtures/linked-src', $modulesDir . '/linked')) {
                self::markTestSkipped('Symbolic links cannot be created here.');
            }
            $right = new ExtensionRight('linked.things.delete', 'AdminLinkedThings', 'delete', 'Delete the things');
            $catalog = new RightCatalog();
            $catalog->register($right, 'linked');
            $registry = new ToolRegistry($catalog, $modulesDir);
            $registry->add(new ToolDefinition('things_create', 'T', 'D', [], [], $right, static fn (): array => [], readOnly: false, objectRights: ['LinkedThing' => ['delete' => $right]]));

            self::assertNotNull($registry->get('things_create'));
        } finally {
            @unlink($modulesDir . '/linked');
            rmdir($modulesDir);
        }
    }

    public function testAdd_ObjectRightsOfAModuleWhoseFolderHasCapitals_AreKept(): void
    {
        // Rights are named in lower case (mixedcase.*), the folder keeps the case of the module (MixedCase).
        $right = new ExtensionRight('mixedcase.items.delete', 'AdminMixedCaseItems', 'delete', 'Delete the items');
        $catalog = new RightCatalog();
        $catalog->register($right, 'MixedCase');
        $registry = new ToolRegistry($catalog, self::MODULES_DIR);
        $registry->add(new ToolDefinition('items_create', 'T', 'D', [], [], $right, static fn (): array => [], readOnly: false, objectRights: ['MixedCaseItem' => ['delete' => $right]]));

        self::assertNotNull($registry->get('items_create'));
    }

    /**
     * @param array<mixed> $objectRights
     */
    #[DataProvider('invalidObjectRightsProvider')]
    public function testAdd_InvalidObjectRights_AreRefused(array $objectRights, string $named): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($named);

        (new ToolRegistry($this->catalog(), self::MODULES_DIR))->add(self::writeTool($objectRights));
    }

    public function testAdd_ObjectRightsOnAToolBoundToACoreRight_AreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('MyModuleReport');

        (new ToolRegistry($this->catalog(), self::MODULES_DIR))->add(new ToolDefinition('reports_create', 'T', 'D', [], [], Capability::PRODUCTS_CREATE, static fn (): array => [], readOnly: false, objectRights: ['MyModuleReport' => ['delete' => self::right()]]));
    }

    public function testAdd_TablesOfTheModule_AreKept(): void
    {
        $registry = new ToolRegistry($this->catalog(), self::MODULES_DIR);
        $registry->add(self::tableTool('reports_create', ['mymodule_report', 'mymodule_report_line']));
        // Another tool of the same module may write the same table.
        $registry->add(self::tableTool('reports_update', ['mymodule_report']));

        self::assertSame(['mymodule_report', 'mymodule_report_line'], $registry->get('reports_create')?->tables);
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function invalidTablesProvider(): iterable
    {
        yield 'core table' => [['product'], '"product"'];
        yield 'core language table' => [['product_lang'], '"product_lang"'];
        yield 'table of this module' => [['mintymcpserver_change'], '"mintymcpserver_change"'];
        yield 'upper case' => [['MyModule_Report'], '"MyModule_Report"'];
        yield 'not a table name' => [['mymodule-report'], '"mymodule-report"'];
        yield 'not a list' => [['report' => 'mymodule_report'], 'tables must list'];
        yield 'not a string' => [[12], '"12"'];
    }

    /**
     * @param array<mixed> $tables
     */
    #[DataProvider('invalidTablesProvider')]
    public function testAdd_InvalidTables_AreRefused(array $tables, string $named): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($named);

        (new ToolRegistry($this->catalog(), self::MODULES_DIR))->add(self::tableTool('reports_create', $tables));
    }

    public function testAdd_TablesOnAToolBoundToACoreRight_AreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('right of a module');

        (new ToolRegistry($this->catalog()))->add(new ToolDefinition('reports_create', 'T', 'D', [], [], Capability::PRODUCTS_CREATE, static fn (): array => [], readOnly: false, tables: ['mymodule_report']));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unrecordedToolProvider(): iterable
    {
        yield 'read-only tool' => [['readOnly' => true]];
        yield 'undoable: false' => [['undoable' => false]];
    }

    /**
     * @param array<string, mixed> $flags
     */
    #[DataProvider('unrecordedToolProvider')]
    public function testAdd_TablesOnAToolTheHistoryDoesNotRecord_AreRefused(array $flags): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('history records');

        (new ToolRegistry($this->catalog()))->add(new ToolDefinition('reports_create', 'T', 'D', [], [], self::right(), static fn (): array => [], ...($flags + ['readOnly' => false, 'tables' => ['mymodule_report']])));
    }

    public function testAdd_TableDeclaredByAnotherModule_IsRefused(): void
    {
        $registry = new ToolRegistry($this->catalog());
        $registry->add(self::tableTool('reports_create', ['shared_report']));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('already declared by module mymodule');

        $registry->add(new ToolDefinition('things_create', 'T', 'D', [], [], self::otherModuleRight(), static fn (): array => [], readOnly: false, tables: ['shared_report']));
    }

    public function testAddProvider_Refused_FreesTheTablesOfItsTools(): void
    {
        $registry = new ToolRegistry($this->catalog());
        $provider = new class () implements ToolProviderInterface {
            public function getTools(): array
            {
                return [
                    new ToolDefinition('reports_create', 'T', 'D', [], [], new ExtensionRight('mymodule.reports.update', 'AdminMyModuleReports', 'update', 'Update the reports'), static fn (): array => [], readOnly: false, tables: ['shared_report']),
                    new ToolDefinition('reports_purge', 'T', 'D', [], [], null, static fn (): array => [], readOnly: false),
                ];
            }
        };
        try {
            $registry->addProvider($provider);
            self::fail('A tool without a right was accepted.');
        } catch (\InvalidArgumentException) {
        }

        $registry->add(new ToolDefinition('things_create', 'T', 'D', [], [], self::otherModuleRight(), static fn (): array => [], readOnly: false, tables: ['shared_report']));

        self::assertNotNull($registry->get('things_create'));
    }

    /**
     * @param array<mixed> $tables
     */
    private static function tableTool(string $name, array $tables): ToolDefinition
    {
        return new ToolDefinition($name, 'T', 'D', [], [], self::right(), static fn (): array => [], readOnly: false, tables: $tables);
    }

    /**
     * @param array<mixed> $objectRights
     */
    private static function writeTool(array $objectRights): ToolDefinition
    {
        return new ToolDefinition('reports_create', 'T', 'D', [], [], self::right(), static fn (): array => [], readOnly: false, objectRights: $objectRights);
    }

    private function catalog(): RightCatalog
    {
        $catalog = new RightCatalog();
        $catalog->register(self::right(), 'mymodule');
        $catalog->register(self::otherModuleRight(), 'othermodule');

        return $catalog;
    }

    private static function right(): ExtensionRight
    {
        return new ExtensionRight('mymodule.reports.update', 'AdminMyModuleReports', 'update', 'Update the reports');
    }

    private static function otherModuleRight(): ExtensionRight
    {
        return new ExtensionRight('othermodule.things.delete', 'AdminOtherModuleThings', 'delete', 'Delete the things');
    }

    /**
     * @param list<RightInterface> $alsoRequires
     */
    private static function tool(string $name, RightInterface $right, array $alsoRequires = []): ToolDefinition
    {
        return new ToolDefinition($name, 'Title', 'Description', [], [], $right, static fn (): array => [], alsoRequires: $alsoRequires);
    }

    /**
     * @param list<RightInterface> $effective
     */
    private static function context(array $effective): AuthContext
    {
        return new AuthContext(
            new Token(1, 1, 1, 'test', 'mcp_test', $effective, [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(),
            1,
            1,
            new AccessReport($effective, []),
            '127.0.0.1'
        );
    }
}
