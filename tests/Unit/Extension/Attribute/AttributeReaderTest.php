<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute;

use Mintfull\MintyMcpServer\Extension\Attribute\AttributeReader;
use Mintfull\MintyMcpServer\Extension\Attribute\AttributeTool;
use Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures\BlockTools;
use Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures\BrokenTools;
use Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures\EchoTool;
use Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures\NeedsServiceTools;
use Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures\OrderTools;
use Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures\PingTool;
use Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures\WeatherTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AttributeReaderTest extends TestCase
{
    /** @var list<string> */
    private array $errors = [];

    public function testRead_PsMcpServerAttributesWithoutTheModule_ReadsEveryTool(): void
    {
        $tools = $this->read(BlockTools::class, 'everblock');

        self::assertSame(['everblock_blocks_list', 'everblock_block_delete', 'everblock_blocks_shop', 'everblock_blocks_hooks'], array_keys($tools));
        self::assertSame([], $this->errors);

        $list = $tools['everblock_blocks_list'];
        self::assertSame('Blocks', $list->title);
        self::assertSame('List the blocks.', $list->description);
        self::assertTrue($list->readOnly);
        self::assertFalse($list->destructive);
        self::assertTrue($list->idempotent);
        self::assertSame(['category' => 'content'], $list->meta);
        self::assertSame(['type' => 'string', 'default' => 'all', 'enum' => ['all', 'live']], $list->properties['status']);
        self::assertSame(['type' => 'integer', 'default' => 1], $list->properties['page']);
        self::assertSame([], $list->required);
    }

    public function testRead_WriteToolWithDocBlock_DescribesItFromTheDocBlock(): void
    {
        $delete = $this->read(BlockTools::class, 'everblock')['everblock_block_delete'];

        self::assertSame('Deletes one block.', $delete->description);
        self::assertSame('Block delete', $delete->title);
        self::assertSame(['type' => 'integer', 'description' => 'Block ID.'], $delete->properties['id']);
        self::assertSame(['id'], $delete->required);
        self::assertFalse($delete->readOnly);
        self::assertTrue($delete->destructive);
        self::assertFalse($delete->idempotent);
    }

    public function testRead_ContextParameter_IsNotAnArgument(): void
    {
        $shop = $this->read(BlockTools::class, 'everblock')['everblock_blocks_shop'];

        self::assertSame([], $shop->properties);
        self::assertSame('shop', $shop->method);
    }

    public function testRead_PhpMcpPositionalArguments_AreMappedByTheLibraryOrder(): void
    {
        $tools = $this->read(WeatherTools::class, 'weather');

        $weather = $tools['weather_get'];
        self::assertSame('Weather of a city.', $weather->description);
        self::assertSame(['type' => 'string', 'description' => 'City name.', 'minLength' => 2], $weather->properties['city']);
        self::assertSame(['type' => 'string', 'enum' => ['c', 'f']], $weather->properties['unit']);
        self::assertSame(['type' => 'number', 'default' => 1.0], $weather->properties['days']);
        self::assertSame(['city'], $weather->required);
        // No annotations: the MCP defaults make it a write tool.
        self::assertFalse($weather->readOnly);
        self::assertTrue($weather->destructive);
        self::assertTrue($weather->openWorld);
    }

    public function testRead_OpenWorldHintFalse_StaysInsideTheShop(): void
    {
        self::assertFalse($this->read(BlockTools::class, 'everblock')['everblock_blocks_list']->openWorld);
    }

    public function testRead_ArrayParameters_AlwaysDescribeTheirItems(): void
    {
        $sorted = $this->read(OrderTools::class, 'orders')['orders_sorted'];

        self::assertSame(['type' => 'integer'], $sorted->properties['ids']['items']);
        self::assertSame(['type' => 'string'], $sorted->properties['tags']['items']);
        // A type with a space still gives the description.
        self::assertSame('Free tags.', $sorted->properties['tags']['description']);
        self::assertEquals(new \stdClass(), $sorted->properties['extra']['items']);
        self::assertSame('{"type":"array","default":[],"items":{}}', json_encode($sorted->properties['extra']));
        self::assertSame([], $this->errors);
    }

    public function testRead_AttributeOnAnInvokableClass_PublishesItsInvokeMethod(): void
    {
        $ping = $this->read(PingTool::class, 'monitor')['monitor_ping'];

        self::assertSame('__invoke', $ping->method);
        self::assertSame('Ping the shop.', $ping->description);
    }

    public function testRead_RequiredNullableParameter_AcceptsNullInItsSchema(): void
    {
        $flag = $this->read(OrderTools::class, 'orders')['orders_flag'];

        self::assertSame(['type' => ['string', 'null']], $flag->properties['note']);
        self::assertSame(['level', 'note'], $flag->required);
        // Optional nullable: left out rather than null, its type is unchanged.
        self::assertSame('string', $this->read(OrderTools::class, 'orders')['orders_sorted']->properties['reference']['type']);
    }

    public function testRead_AttributeOnTheClassAndOnInvoke_PublishesTheToolOnce(): void
    {
        $tools = (new AttributeReader())->read(EchoTool::class, 'echo', function (string $message): void {
            $this->errors[] = $message;
        });

        self::assertCount(1, $tools);
        self::assertSame('echo', $tools[0]->name);
        self::assertSame([], $this->errors);
    }

    public function testRead_UnsupportedTools_AreReportedAndTheOthersKept(): void
    {
        $tools = $this->read(BrokenTools::class, 'broken');

        self::assertSame(['broken_fine'], array_keys($tools));
        self::assertCount(3, $this->errors);
        self::assertStringContainsString('variadic', $this->errors[0]);
        self::assertStringContainsString('DateTimeImmutable', $this->errors[1]);
        self::assertStringContainsString('longer than 64 characters', $this->errors[2]);
    }

    public function testRead_InstanceMethodOfAClassNeedingArguments_IsReported(): void
    {
        self::assertSame([], $this->read(NeedsServiceTools::class, 'service'));
        self::assertCount(1, $this->errors);
        self::assertStringContainsString('constructor requires arguments', $this->errors[0]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function publishedNames(): iterable
    {
        yield 'prefix added' => ['everblock', 'blocks_list', 'everblock_blocks_list'];
        yield 'prefix kept once' => ['everblock', 'everblock_blocks_list', 'everblock_blocks_list'];
        yield 'camel case' => ['everblock', 'blocksList', 'everblock_blocks_list'];
        yield 'hyphens and capitals' => ['Ever-Block', 'Blocks-List', 'ever_block_blocks_list'];
        yield 'same as the module' => ['ping', 'ping', 'ping'];
    }

    #[DataProvider('publishedNames')]
    public function testPublishedName_VariousNames_ReturnsSnakeCaseWithTheModulePrefix(string $module, string $raw, string $expected): void
    {
        self::assertSame($expected, AttributeReader::publishedName($module, $raw));
    }

    public function testMayDeclareTools_SourceWithoutTheAttribute_IsSkipped(): void
    {
        self::assertTrue(AttributeReader::mayDeclareTools('#[PsMcpTool(name: "x")]'));
        self::assertFalse(AttributeReader::mayDeclareTools('<?php class Foo {}'));
    }

    /**
     * @param class-string $class
     *
     * @return array<string, AttributeTool>
     */
    private function read(string $class, string $module): array
    {
        $tools = [];
        foreach ((new AttributeReader())->read($class, $module, function (string $message): void {
            $this->errors[] = $message;
        }) as $tool) {
            $tools[$tool->name] = $tool;
        }

        return $tools;
    }
}
