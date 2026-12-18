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

final class ToolRegistryTest extends TestCase
{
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

    public function testAddProvider_LastToolInvalid_RegistersNoneOfItsToolsAndPrompts(): void
    {
        $registry = new ToolRegistry($this->catalog());

        try {
            $registry->addProvider(self::provider(
                [self::tool('reports_read', Capability::STATS_READ), self::tool('Invalid name', Capability::STATS_READ)],
                [new PromptDefinition('reports_prompt', 'Reports', 'Reports', [], [Capability::STATS_READ], static fn (): string => '')]
            ));
            self::fail('A provider with an invalid tool was accepted.');
        } catch (\InvalidArgumentException) {
        }

        self::assertNull($registry->get('reports_read'));
        self::assertNull($registry->prompt('reports_prompt'));
        self::assertSame([], $registry->all());
    }

    public function testAddProvider_InvalidPrompt_RegistersNoneOfItsTools(): void
    {
        $registry = new ToolRegistry($this->catalog());

        try {
            $registry->addProvider(self::provider(
                [self::tool('reports_read', Capability::STATS_READ)],
                [new PromptDefinition('reports_prompt', 'Reports', 'Reports', [], [], static fn (): string => '')]
            ));
            self::fail('A provider with an invalid prompt was accepted.');
        } catch (\InvalidArgumentException) {
        }

        self::assertNull($registry->get('reports_read'));
    }

    public function testAddProvider_SameNameTwice_IsRefusedWhole(): void
    {
        $registry = new ToolRegistry($this->catalog());

        try {
            $registry->addProvider(self::provider([self::tool('reports_read', Capability::STATS_READ), self::tool('reports_read', Capability::STATS_READ)]));
            self::fail('A provider that names a tool twice was accepted.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('reports_read', $e->getMessage());
        }

        self::assertNull($registry->get('reports_read'));
    }

    public function testAddProvider_ValidTools_AreAllRegistered(): void
    {
        $registry = new ToolRegistry($this->catalog());
        $registry->addProvider(self::provider(
            [self::tool('reports_read', Capability::STATS_READ), self::tool('reports_list', Capability::STATS_READ)],
            [new PromptDefinition('reports_prompt', 'Reports', 'Reports', [], [Capability::STATS_READ], static fn (): string => '')]
        ));

        self::assertSame(['reports_read', 'reports_list'], array_map(static fn (ToolDefinition $tool): string => $tool->name, $registry->all()));
        self::assertNotNull($registry->prompt('reports_prompt'));
    }

    public function testAdd_ObjectRightsOfAModuleClass_AreKeptThroughTheDryRunContract(): void
    {
        $registry = new ToolRegistry($this->catalog());
        $objectRights = ['MyModule\\Entity\\Report' => ['delete' => self::right()], 'MyModuleLegacyReport' => ['delete' => Capability::PRODUCTS_DELETE]];
        $registry->add(new ToolDefinition(
            'reports_create',
            'Create',
            'Create',
            ['dry_run' => ['type' => 'boolean']],
            [],
            self::right(),
            static fn (): array => [],
            readOnly: false,
            objectRights: $objectRights,
        ));

        $tool = $registry->get('reports_create');
        self::assertNotNull($tool);
        self::assertArrayHasKey('confirmation_token', $tool->properties, 'The tool went through DryRunContract.');
        self::assertSame($objectRights, $tool->objectRights);
        self::assertSame($objectRights, $tool->withHandler(static fn (): array => [])->objectRights);
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function invalidObjectRightsProvider(): iterable
    {
        $delete = ['delete' => Capability::PRODUCTS_DELETE];
        yield 'core class of the maps' => [['Product' => $delete], 'Product'];
        yield 'core class an undo never removes' => [['Customer' => $delete], 'Customer'];
        yield 'legacy core class out of the maps' => [['TaxRulesGroup' => $delete], 'TaxRulesGroup'];
        yield 'namespaced core class' => [['PrestaShop\\PrestaShop\\Core\\Thing' => $delete], 'PrestaShop'];
        yield 'leading backslash' => [['\\MyModule\\Report' => $delete], 'no leading backslash'];
        yield 'list instead of a map' => [[$delete], 'class names'];
        yield 'create right' => [['MyModule\\Report' => ['create' => Capability::PRODUCTS_CREATE]], 'never undoable'];
        yield 'create next to delete' => [['MyModule\\Report' => $delete + ['create' => Capability::PRODUCTS_CREATE]], 'one key'];
        yield 'right as a string' => [['MyModule\\Report' => ['delete' => 'products.delete']], 'write right'];
        yield 'read right' => [['MyModule\\Report' => ['delete' => Capability::PRODUCTS_READ]], 'write right'];
        yield 'undeclared module right' => [['MyModule\\Report' => ['delete' => new ExtensionRight('mymodule.undeclared', 'AdminMyModule', 'delete', 'Undeclared')]], 'mymodule.undeclared'];
    }

    /**
     * @param array<mixed> $objectRights
     */
    #[DataProvider('invalidObjectRightsProvider')]
    public function testAdd_InvalidObjectRights_AreRefused(array $objectRights, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        (new ToolRegistry($this->catalog()))->add(new ToolDefinition('reports_create', 'Create', 'Create', [], [], self::right(), static fn (): array => [], readOnly: false, objectRights: $objectRights));
    }

    public function testAdd_ObjectRightsOnAReadOnlyTool_AreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('readOnly: false');

        (new ToolRegistry($this->catalog()))->add(new ToolDefinition('reports_read', 'Read', 'Read', [], [], Capability::STATS_READ, static fn (): array => [], objectRights: ['MyModule\\Report' => ['delete' => Capability::PRODUCTS_DELETE]]));
    }

    /**
     * @param list<ToolDefinition> $tools
     * @param list<PromptDefinition> $prompts
     */
    private static function provider(array $tools, array $prompts = []): ToolProviderInterface
    {
        return new class ($tools, $prompts) implements ToolProviderInterface, PromptProviderInterface {
            /**
             * @param list<ToolDefinition> $tools
             * @param list<PromptDefinition> $prompts
             */
            public function __construct(private readonly array $tools, private readonly array $prompts)
            {
            }

            public function getTools(): array
            {
                return $this->tools;
            }

            public function getPrompts(): array
            {
                return $this->prompts;
            }
        };
    }

    private function catalog(): RightCatalog
    {
        $catalog = new RightCatalog();
        $catalog->register(self::right(), 'mymodule');

        return $catalog;
    }

    private static function right(): ExtensionRight
    {
        return new ExtensionRight('mymodule.reports.update', 'AdminMyModuleReports', 'update', 'Update the reports');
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
