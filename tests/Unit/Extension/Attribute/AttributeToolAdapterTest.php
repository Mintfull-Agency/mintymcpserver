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
use Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures\OrderTools;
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

    public function testDefinition_AlsoRequires_IsKeptOnTheDefinition(): void
    {
        $definition = AttributeToolAdapter::definition($this->tool(BlockTools::class, 'everblock_blocks_list'), Capability::CMS_READ, [Capability::PERSONAL_DATA_READ]);

        self::assertSame([Capability::PERSONAL_DATA_READ], $definition->alsoRequires);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function schemaViolations(): iterable
    {
        yield 'SQL after an enum value' => ['orders_sorted', ['dir' => 'ASC, (SELECT 1)'], 'Argument "dir" must be one of: \'ASC\', \'DESC\'.'];
        yield 'under the minimum' => ['orders_sorted', ['limit' => 0], 'Argument "limit" must be greater than or equal to 1.'];
        yield 'over the maximum' => ['orders_sorted', ['limit' => '101'], 'Argument "limit" must be less than or equal to 100.'];
        yield 'pattern' => ['orders_sorted', ['reference' => 'XKBKNABJK\' OR 1'], 'Argument "reference" does not match the expected format.'];
        yield 'too many items' => ['orders_sorted', ['ids' => [1, 2, 3, 4]], 'Argument "ids" must hold at most 3 items.'];
        yield 'duplicate items' => ['orders_sorted', ['ids' => [1, 1]], 'Argument "ids" must not hold the same item twice.'];
        yield 'item type from @param' => ['orders_sorted', ['ids' => [1, 'two']], 'Argument "ids[1]" must be of type integer.'];
        yield 'object sent for a list' => ['orders_sorted', ['ids' => ['a' => '1 OR 1=1']], 'Argument "ids" must be of type array.'];
        yield 'final line break after a pattern' => ['orders_sorted', ['reference' => "XKBKNABJK\n"], 'Argument "reference" does not match the expected format.'];
        yield 'field outside the allow-list' => ['orders_customer_update', ['id' => 7, 'data' => ['firstname' => 'Ann', 'is_guest' => true, 'max_payment_days' => 90]], 'Argument "data" does not accept: is_guest, max_payment_days.'];
        yield 'list sent for an object' => ['orders_customer_update', ['id' => 7, 'data' => ['Ann']], 'Argument "data" must be of type object.'];
        yield 'no field allowed' => ['orders_options', ['options' => ['debug' => true]], 'Argument "options" does not accept: debug.'];
        yield 'minLength' => ['weather_get', ['city' => 'L'], 'Argument "city" must be at least 2 characters long.'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('schemaViolations')]
    public function testCall_ValueBreakingTheSchema_ThrowsAClientErrorBeforeTheCall(string $name, array $arguments, string $message): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        $this->call($this->classOf($name), $name, $arguments);
    }

    public function testCall_ValuesWithinTheSchema_AreAccepted(): void
    {
        self::assertSame(
            ['dir' => 'DESC', 'limit' => 100, 'reference' => 'XKBKNABJK', 'ids' => [1, 2, 3], 'tags' => ['a', 'b']],
            $this->call(OrderTools::class, 'orders_sorted', ['dir' => 'DESC', 'limit' => 100, 'reference' => 'XKBKNABJK', 'ids' => [1, 2, 3], 'tags' => ['a', 'b'], 'extra' => [1, 'x']])
        );
    }

    public function testCall_AllowedFieldsAndEscapedPattern_AreAccepted(): void
    {
        self::assertSame(['id' => 7, 'data' => ['firstname' => 'Ann', 'email' => 'ann@example.test']], $this->call(OrderTools::class, 'orders_customer_update', ['id' => 7, 'data' => ['firstname' => 'Ann', 'email' => 'ann@example.test']]));
        self::assertSame(['id' => 7, 'data' => []], $this->call(OrderTools::class, 'orders_customer_update', ['id' => 7, 'data' => []]));
        // ^a\\/b$: a slash after an escaped backslash, which a "/" delimiter would break.
        self::assertSame(['options' => [], 'path' => 'a\\/b'], $this->call(OrderTools::class, 'orders_options', ['path' => 'a\\/b']));
    }

    public function testCall_ArrayShape_IsPublishedAndAcceptedAsAnObject(): void
    {
        $tool = $this->tool(OrderTools::class, 'orders_shape');
        $customer = ['firstname' => 'Ann', 'address' => ['city' => 'Lyon']];

        self::assertSame('object', $tool->properties['customer']['type']);
        self::assertSame(['object', 'null'], $tool->properties['extra']['type']);
        self::assertSame(['customer' => $customer, 'extra' => null], $this->call(OrderTools::class, 'orders_shape', ['customer' => $customer, 'extra' => null]));
    }

    public function testCall_UnionType_KeepsAValueThatAlreadyHasOneOfTheTypes(): void
    {
        self::assertSame(['type' => 'int'], $this->call(OrderTools::class, 'orders_lookup', ['idOrReference' => 42]));
        self::assertSame(['type' => 'string'], $this->call(OrderTools::class, 'orders_lookup', ['idOrReference' => 'XKBKNABJK']));
    }

    public function testCall_IntBackedEnumFromAString_IsConverted(): void
    {
        self::assertSame(['level' => 'High', 'note' => 'urgent'], $this->call(OrderTools::class, 'orders_flag', ['level' => '2', 'note' => 'urgent']));
    }

    public function testCall_IntBackedEnumUnknownValue_ThrowsAClientError(): void
    {
        $this->expectException(InvalidArgumentsException::class);

        $this->call(OrderTools::class, 'orders_flag', ['level' => 'urgent', 'note' => null]);
    }

    public function testCall_RequiredNullableArgument_AcceptsNullButNotAMissingKey(): void
    {
        self::assertSame(['level' => 'Low', 'note' => null], $this->call(OrderTools::class, 'orders_flag', ['level' => 1, 'note' => null]));

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Argument "note" is required.');
        $this->call(OrderTools::class, 'orders_flag', ['level' => 1]);
    }

    public function testCall_PlainObjectResult_IsEncodedWithItsPublicProperties(): void
    {
        self::assertSame(['id' => 12, 'reference' => 'XKBKNABJK'], $this->call(OrderTools::class, 'orders_create', []));
    }

    public function testCall_CallToolResultWithIsError_IsARefusal(): void
    {
        try {
            $this->call(OrderTools::class, 'orders_refused', []);
            self::fail('A ToolException was expected.');
        } catch (ToolException $e) {
            self::assertNotInstanceOf(InvalidArgumentsException::class, $e);
            self::assertSame('Order 7 is already shipped.', $e->getMessage());
        }
    }

    public function testCall_CallToolResultWithStructuredContent_ReturnsIt(): void
    {
        self::assertSame(['id' => 7], $this->call(OrderTools::class, 'orders_structured', []));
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
            OrderTools::class => 'orders',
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
     * @return class-string
     */
    private function classOf(string $name): string
    {
        return str_starts_with($name, 'weather') ? WeatherTools::class : OrderTools::class;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function withMeta(AttributeTool $tool, array $meta): AttributeTool
    {
        return new AttributeTool($tool->module, $tool->class, $tool->method, $tool->name, $tool->title, $tool->description, $tool->properties, $tool->required, $tool->readOnly, $tool->destructive, $tool->idempotent, $meta, $tool->openWorld);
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
