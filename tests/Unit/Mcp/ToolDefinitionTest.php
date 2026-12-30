<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Mcp;

use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use PHPUnit\Framework\TestCase;

final class ToolDefinitionTest extends TestCase
{
    public function testWithHandler_NewHandler_KeepsEveryOtherPropertyAndChangesOnlyTheHandler(): void
    {
        // Every property differs from its default, so a property dropped by withHandler() shows.
        $tool = new ToolDefinition(
            'demo_write',
            'Demo: write',
            'Writes a demo item.',
            ['id' => ['type' => 'integer']],
            ['id'],
            Capability::CONTENT_UPDATE,
            static fn (Args $args): array => ['handler' => 'original'],
            readOnly: false,
            destructive: true,
            idempotent: false,
            logArguments: false,
            alsoRequires: [Capability::PERSONAL_DATA_READ],
            undoable: false,
            openWorld: true,
            objectRights: ['MyModuleItem' => ['delete' => Capability::CONTENT_UPDATE]],
            tables: ['mymodule_item'],
        );
        $handler = static fn (Args $args): array => ['handler' => 'new'];

        $copy = $tool->withHandler($handler);

        self::assertNotSame($tool, $copy);
        self::assertSame($handler, $copy->handler);
        self::assertSame(['handler' => 'original'], ($tool->handler)(new Args([])));
        $properties = (new \ReflectionClass(ToolDefinition::class))->getProperties();
        self::assertNotEmpty($properties);
        foreach ($properties as $property) {
            if ('handler' === $property->getName()) {
                continue;
            }
            self::assertSame($property->getValue($tool), $property->getValue($copy), $property->getName());
        }
    }

    public function testToMcpArray_OpenWorld_IsAnnouncedAsOpenWorldHint(): void
    {
        $inside = new ToolDefinition('demo_read', 'Demo', 'Reads.', [], [], Capability::CONTENT_READ, static fn (): array => []);
        $outside = new ToolDefinition('demo_import', 'Demo', 'Imports.', [], [], Capability::CONTENT_UPDATE, static fn (): array => [], readOnly: false, openWorld: true);

        self::assertFalse($inside->toMcpArray()['annotations']['openWorldHint']);
        self::assertTrue($outside->toMcpArray()['annotations']['openWorldHint']);
    }
}
