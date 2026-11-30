<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\PrettyBlocks;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockPatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BlockPatcherTest extends TestCase
{
    private const DEFINITION = [
        'code' => 'minty_text',
        'config' => ['fields' => [
            'title' => ['type' => 'text', 'label' => 'Title', 'default' => ''],
            'heading' => ['type' => 'title', 'label' => 'Heading'],
            'body' => ['type' => 'editor', 'label' => 'Body', 'default' => ''],
            'size' => ['type' => 'select', 'label' => 'Size', 'choices' => ['xl' => 'Large'], 'default' => 'xl'],
        ]],
        'repeater' => ['groups' => [
            'label' => ['type' => 'text', 'label' => 'Label', 'default' => ''],
            'image' => ['type' => 'fileupload', 'label' => 'Image', 'default' => ['url' => '']],
        ]],
    ];

    public function testPatchTexts_ConfigField_KeepsTheRestOfTheBlock(): void
    {
        $patched = (new BlockPatcher())->patchTexts(
            '{"title":{"type":"text","value":"Nos soins"},"size":{"value":"xl"}}',
            '{"1":{"label":{"type":"text","value":"Visage"}}}',
            self::DEFINITION,
            ['fields.title' => 'Our <b>care</b>']
        );

        self::assertSame(
            ['title' => ['type' => 'text', 'value' => 'Our care'], 'size' => ['value' => 'xl']],
            json_decode($patched['config'], true)
        );
        self::assertSame('{"1":{"label":{"type":"text","value":"Visage"}}}', $patched['state']);
    }

    public function testPatchTexts_ItemStoredInShortForm_WritesTheFullDeclaration(): void
    {
        $patched = (new BlockPatcher())->patchTexts(
            '{}',
            '{"2":{"label":{"value":"Visage"},"image":{"value":{"url":"https://shop/a.webp"}}}}',
            self::DEFINITION,
            ['items.2.label' => 'Face']
        );

        self::assertSame(
            ['2' => [
                'label' => ['value' => 'Face', 'type' => 'text', 'label' => 'Label', 'default' => ''],
                'image' => ['value' => ['url' => 'https://shop/a.webp']],
            ]],
            json_decode($patched['state'], true)
        );
        self::assertSame('{}', $patched['config']);
    }

    public function testPatchTexts_Title_KeepsTagAndFormatting(): void
    {
        $patched = (new BlockPatcher())->patchTexts(
            '{"heading":{"value":{"tag":"h2","classes":["x"],"value":"Bonjour","bold":true}}}',
            '[]',
            self::DEFINITION,
            ['fields.heading' => 'Hello']
        );

        self::assertSame(
            ['tag' => 'h2', 'classes' => ['x'], 'value' => 'Hello', 'bold' => true],
            json_decode($patched['config'], true)['heading']['value']
        );
        self::assertSame('[]', $patched['state']);
    }

    public function testPatchTexts_Editor_KeepsHtml(): void
    {
        $patched = (new BlockPatcher())->patchTexts('{}', null, self::DEFINITION, ['fields.body' => '<p>Hello <strong>you</strong></p>']);

        self::assertSame('<p>Hello <strong>you</strong></p>', json_decode($patched['config'], true)['body']['value']);
    }

    /**
     * @param array<string, mixed> $definition
     * @param array<string, string> $texts
     */
    #[DataProvider('refusedWrites')]
    public function testPatchTexts_InvalidWrite_Throws(array $definition, ?string $state, array $texts, string $message): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        (new BlockPatcher())->patchTexts('{}', $state, $definition, $texts);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?string, array<string, string>, string}>
     */
    public static function refusedWrites(): iterable
    {
        yield 'unregistered block type' => [[], '[]', ['fields.title' => 'x'], 'no longer registered'];
        yield 'unknown field' => [self::DEFINITION, '[]', ['fields.nope' => 'x'], 'no such field'];
        yield 'not a text field' => [self::DEFINITION, '[]', ['fields.size' => 'x'], 'not a text'];
        yield 'image of an item' => [self::DEFINITION, '{"1":{"label":{"value":"a"}}}', ['items.1.image' => 'x'], 'not a text'];
        yield 'missing item' => [self::DEFINITION, '{"1":{"label":{"value":"a"}}}', ['items.4.label' => 'x'], 'no item 4'];
        yield 'empty item' => [self::DEFINITION, '{"1":[]}', ['items.1.label' => 'x'], 'no item 1'];
        yield 'malformed path' => [self::DEFINITION, '[]', ['title' => 'x'], 'not a field path'];
        yield 'html the editor cannot read' => [self::DEFINITION, '[]', ['fields.body' => '<div>x</div>'], '<div> is not supported'];
    }

    public function testPatchValues_SelectAndItemImage_WritesStoredForms(): void
    {
        $patched = (new BlockPatcher())->patchValues(
            '{"size":{"value":"xl"}}',
            '{"1":{"label":{"type":"text","value":"Visage"}}}',
            self::DEFINITION,
            ['fields.size' => 'Large', 'items.1.image' => 'https://shop/b.webp']
        );

        self::assertSame(['size' => ['value' => 'xl']], json_decode($patched['config'], true));
        self::assertSame(
            ['url' => 'https://shop/b.webp', 'extension' => 'webp', 'mediatype' => 'image', 'filename' => 'b.webp'],
            json_decode($patched['state'], true)['1']['image']['value']
        );
        self::assertSame('fileupload', json_decode($patched['state'], true)['1']['image']['type']);
    }

    public function testPatchValues_InvalidValue_NamesThePath(): void
    {
        $this->expectExceptionMessage('"fields.size"');

        (new BlockPatcher())->patchValues('{}', '[]', self::DEFINITION, ['fields.size' => 'huge']);
    }

    public function testNewBlock_WithDefaultsAndItems_WritesFullItems(): void
    {
        $content = (new BlockPatcher())->newBlock(
            self::DEFINITION + ['insert_default_values' => true],
            ['title' => 'Hello'],
            [['label' => 'One'], ['label' => 'Two']]
        );

        $config = json_decode($content['config'], true);
        $state = json_decode($content['state'], true);
        self::assertSame('Hello', $config['title']['value']);
        self::assertSame('xl', $config['size']['value']);
        self::assertSame(['1', '2'], array_map('strval', array_keys($state)));
        self::assertSame('Two', $state['2']['label']['value']);
        self::assertSame(['url' => ''], $state['2']['image']['value']);
        self::assertSame('fileupload', $state['2']['image']['type']);
    }

    public function testNewBlock_WithoutDefaultsOrItems_WritesEmptyJson(): void
    {
        $content = (new BlockPatcher())->newBlock(self::DEFINITION, [], null);

        self::assertSame(['config' => '[]', 'state' => '[]'], $content);
    }

    public function testAddItem_AtPosition_RenumbersInOrder(): void
    {
        $added = (new BlockPatcher())->addItem(
            '{"1":{"label":{"value":"A"}},"3":{"label":{"value":"C"}}}',
            self::DEFINITION,
            ['label' => 'B'],
            2
        );

        $state = json_decode($added['state'], true);
        self::assertSame('2', $added['key']);
        self::assertSame(['A', 'B', 'C'], array_map(static fn (array $item): string => $item['label']['value'], array_values($state)));
        self::assertSame(['1', '2', '3'], array_map('strval', array_keys($state)));
    }

    public function testMoveItem_ToFirst_RenumbersInOrder(): void
    {
        $moved = (new BlockPatcher())->moveItem('{"1":{"l":"A"},"2":{"l":"B"},"5":{"l":"C"}}', '5', 1);

        self::assertSame('1', $moved['key']);
        self::assertSame('{"1":{"l":"C"},"2":{"l":"A"},"3":{"l":"B"}}', $moved['state']);
    }

    public function testRemoveItem_LastItem_LeavesEmptyArrayJson(): void
    {
        self::assertSame(['state' => '[]'], (new BlockPatcher())->removeItem('{"1":{"l":"A"}}', '1'));
    }
}
