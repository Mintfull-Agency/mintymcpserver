<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Extension\Attribute\AttributeReader;
use Mintfull\MintyMcpServer\Extension\Attribute\AttributeTool;
use Mintfull\MintyMcpServer\Extension\Attribute\AttributeToolAdapter;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures\BlockTools;
use Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures\PingTool;
use Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures\WeatherTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AttributeToolAdapterTest extends TestCase
{
    public function testDefinition_ReadOnlyTool_KeepsItsContractAndRight(): void
    {
        $definition = AttributeToolAdapter::definition($this->tool(BlockTools::class, 'everblock_blocks_list'), Capability::CMS_READ);

        self::assertSame('everblock_blocks_list', $definition->name);
        self::assertSame(Capability::CMS_READ, $definition->capability);
        self::assertTrue($definition->readOnly);
        self::assertFalse($definition->logArguments);
        self::assertNull($definition->undoable);
        self::assertSame(['status' => 'live', 'page' => 2], ($definition->handler)(new Args(['status' => 'live', 'page' => '2']), $this->context()));
    }

    public function testCall_OptionalArgumentsLeftOut_UseTheMethodDefaults(): void
    {
        self::assertSame(['status' => 'all', 'page' => 1], $this->call(BlockTools::class, 'everblock_blocks_list', []));
        self::assertSame(['status' => 'all', 'page' => 3], $this->call(BlockTools::class, 'everblock_blocks_list', ['page' => 3, 'status' => null]));
    }

    public function testCall_LenientRepresentations_AreConvertedToThePhpTypes(): void
    {
        self::assertSame(['deleted' => 7, 'force' => true], $this->call(BlockTools::class, 'everblock_block_delete', ['id' => 7.0, 'force' => 'true']));
        self::assertSame(['city' => 'Lyon', 'unit' => 'f', 'days' => 3.0], $this->call(WeatherTools::class, 'weather_get', ['city' => 'Lyon', 'unit' => 'f', 'days' => 3]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidArguments(): iterable
    {
        yield 'missing required' => [['force' => true], 'Argument "id" is required.'];
        yield 'null for a required int' => [['id' => null], 'Argument "id" is required.'];
        yield 'text for an int' => [['id' => 'seven'], 'Argument "id" must be of type integer.'];
        yield 'decimal for an int' => [['id' => 7.5], 'Argument "id" must be of type integer.'];
        yield 'text for a bool' => [['id' => 7, 'force' => 'yes'], 'Argument "force" must be of type boolean.'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidArguments')]
    public function testCall_InvalidArgument_ThrowsAClientError(array $arguments, string $message): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        $this->call(BlockTools::class, 'everblock_block_delete', $arguments);
    }

    public function testCall_UnknownEnumValue_ThrowsAClientError(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Argument "unit" must be of type one of the allowed values.');

        $this->call(WeatherTools::class, 'weather_get', ['city' => 'Lyon', 'unit' => 'kelvin']);
    }

    public function testCall_ToolCallException_IsReturnedToTheClient(): void
    {
        try {
            $this->call(BlockTools::class, 'everblock_block_delete', ['id' => 404]);
            self::fail('A ToolException was expected.');
        } catch (ToolException $e) {
            self::assertNotInstanceOf(InvalidArgumentsException::class, $e);
            self::assertSame('Block 404 does not exist.', $e->getMessage());
        }
    }

    public function testCall_OtherException_StaysInternal(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Database down');

        $this->call(BlockTools::class, 'everblock_block_delete', ['id' => 500]);
    }

    public function testCall_ContextScalarAndListResults_AreWrapped(): void
    {
        self::assertSame(['result' => 3], $this->call(BlockTools::class, 'everblock_blocks_shop', []));
        self::assertSame(['result' => ['displayHome', 'displayFooter']], $this->call(BlockTools::class, 'everblock_blocks_hooks', []));
        self::assertSame(['result' => 'pong'], $this->call(PingTool::class, 'monitor_ping', []));
    }

    public function testDefinition_MintyMetaKeys_SetTheLogAndHistoryOptions(): void
    {
        $tool = $this->withMeta($this->tool(BlockTools::class, 'everblock_block_delete'), ['minty/log_arguments' => true, 'minty/undoable' => false]);

        $definition = AttributeToolAdapter::definition($tool, Capability::CMS_UPDATE);

        self::assertTrue($definition->logArguments);
        self::assertFalse($definition->undoable);
    }

    public function testDefinition_MetaKeyNotBoolean_IsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        AttributeToolAdapter::definition($this->withMeta($this->tool(BlockTools::class, 'everblock_block_delete'), ['minty/undoable' => 'no']), Capability::CMS_UPDATE);
    }

    /**
     * @param class-string $class
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function call(string $class, string $name, array $arguments): array
    {
        $result = AttributeToolAdapter::call($this->tool($class, $name), new Args($arguments), $this->context());
        self::assertIsArray($result);

        return $result;
    }

    /**
     * @param class-string $class
     */
    private function tool(string $class, string $name): AttributeTool
    {
        $module = match ($class) {
            WeatherTools::class => 'weather',
            PingTool::class => 'monitor',
            default => 'everblock',
        };
        foreach ((new AttributeReader())->read($class, $module, static function (string $message): void {
            self::fail($message);
        }) as $tool) {
            if ($tool->name === $name) {
                return $tool;
            }
        }
        self::fail(sprintf('No tool %s in %s.', $name, $class));
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function withMeta(AttributeTool $tool, array $meta): AttributeTool
    {
        return new AttributeTool($tool->module, $tool->class, $tool->method, $tool->name, $tool->title, $tool->description, $tool->properties, $tool->required, $tool->readOnly, $tool->destructive, $tool->idempotent, $meta);
    }

    private function context(): AuthContext
    {
        return new AuthContext(
            new Token(1, 1, 3, 'test', 'mcp_test', [Capability::CMS_READ], [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(),
            3,
            1,
            new AccessReport([Capability::CMS_READ], []),
            '127.0.0.1'
        );
    }
}
