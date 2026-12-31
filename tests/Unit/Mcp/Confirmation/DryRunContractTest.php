<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Mcp\Confirmation;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Mcp\Confirmation\DryRunContract;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\DryRun;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DryRunContractTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, bool|null}>
     */
    public static function schemas(): iterable
    {
        yield 'default true' => [['type' => 'boolean', 'default' => true], true];
        yield 'default false' => [['type' => 'boolean', 'default' => false], false];
        yield 'the description is not read' => [['type' => 'boolean', 'description' => DryRun::SCHEMA_DEFAULT_FALSE], null];
        yield 'no default (extension tool): unknown' => [['type' => 'boolean'], null];
        yield 'default that is not a boolean: unknown' => [['type' => 'boolean', 'default' => 'false'], null];
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[DataProvider('schemas')]
    public function testDeclaredDefault_ReadsOnlyTheBooleanDefault(array $schema, ?bool $expected): void
    {
        self::assertSame($expected, DryRunContract::declaredDefault(self::tool(['dry_run' => $schema])));
    }

    public function testRegistry_WriteWithDryRun_GetsTheConfirmationArgument(): void
    {
        $registry = new ToolRegistry();
        $registry->add(self::tool(['dry_run' => ['type' => 'boolean']]));

        $tool = $registry->get('thing_delete');
        self::assertNotNull($tool);
        self::assertSame(['dry_run', 'confirmation_token'], array_keys($tool->properties));
        self::assertSame('string', $tool->properties['confirmation_token']['type']);
        self::assertStringContainsString('confirmation_token', $tool->description);
        self::assertTrue($registry->isVisibleFor($tool, self::anyContext()));
    }

    public function testWithConfirmationArgument_KeepsEveryPropertyButTheSchemaAndTheDescription(): void
    {
        // Every property differs from its default, so a property the copy drops shows.
        $tool = new ToolDefinition(
            'thing_delete',
            'Delete',
            'Delete',
            ['dry_run' => ['type' => 'boolean']],
            ['dry_run'],
            Capability::PRODUCTS_DELETE,
            static fn (): array => [],
            readOnly: false,
            destructive: true,
            idempotent: false,
            logArguments: false,
            alsoRequires: [Capability::PERSONAL_DATA_READ],
            undoable: true,
            openWorld: true,
            objectRights: ['MyModuleItem' => ['delete' => Capability::PRODUCTS_DELETE]],
            tables: ['mymodule_item'],
        );

        $copy = DryRunContract::withConfirmationArgument($tool);

        self::assertNotSame($tool, $copy);
        foreach ((new \ReflectionClass(ToolDefinition::class))->getProperties() as $property) {
            if (!in_array($property->getName(), ['properties', 'description'], true)) {
                self::assertSame($property->getValue($tool), $property->getValue($copy), $property->getName());
            }
        }
    }

    public function testWithConfirmationArgument_OpenWorldTool_StaysOpenWorld(): void
    {
        $tool = self::tool(['dry_run' => ['type' => 'boolean']]);
        $openWorld = new ToolDefinition($tool->name, $tool->title, $tool->description, $tool->properties, $tool->required, $tool->capability, $tool->handler, readOnly: false, destructive: true, idempotent: false, openWorld: true);

        self::assertTrue(DryRunContract::withConfirmationArgument($openWorld)->openWorld);
    }

    public function testRegistry_ReadOnlyOrWithoutDryRun_IsUnchanged(): void
    {
        $registry = new ToolRegistry();
        $write = self::tool(['id' => ['type' => 'integer']]);
        $read = new ToolDefinition('thing_preview', 'Preview', 'Preview', ['dry_run' => ['type' => 'boolean']], [], Capability::PRODUCTS_READ, static fn (): array => []);
        $registry->add($write);
        $registry->add($read);

        self::assertSame($write, $registry->get('thing_delete'));
        self::assertSame($read, $registry->get('thing_preview'));
    }

    public function testRegistry_ToolDeclaringTheConfirmationArgument_IsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ToolRegistry())->add(self::tool(['dry_run' => ['type' => 'boolean'], 'confirmation_token' => ['type' => 'string']]));
    }

    /**
     * @param array<string, mixed> $properties
     */
    private static function tool(array $properties): ToolDefinition
    {
        return new ToolDefinition(
            'thing_delete',
            'Delete',
            'Deletes a thing.',
            $properties,
            [],
            Capability::PRODUCTS_DELETE,
            static fn (): array => [],
            readOnly: false,
            destructive: true
        );
    }

    private static function anyContext(): AuthContext
    {
        return new AuthContext(
            new Token(1, 1, 1, 'test', 'mcp_test', [Capability::PRODUCTS_DELETE], [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(1),
            1,
            1,
            new AccessReport([Capability::PRODUCTS_DELETE], []),
            '127.0.0.1'
        );
    }
}
