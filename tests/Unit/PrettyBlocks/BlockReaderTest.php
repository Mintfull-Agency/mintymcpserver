<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\PrettyBlocks;

use Mintfull\MintyMcpServer\PrettyBlocks\BlockReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BlockReaderTest extends TestCase
{
    private const DEFINITION = [
        'name' => 'Selections',
        'code' => 'minty_selections',
        'config' => ['fields' => [
            'section' => ['type' => 'heading', 'label' => 'Head'],
            'title' => ['type' => 'text', 'label' => 'Title', 'default' => ''],
            'title_size' => ['type' => 'select', 'label' => 'Size', 'choices' => ['xl' => 'Large'], 'default' => 'xl'],
        ]],
        'repeater' => ['groups' => [
            'title' => ['type' => 'text', 'label' => 'Item title', 'default' => ''],
            'url' => ['type' => 'text', 'label' => 'Link', 'default' => ''],
            'image' => ['type' => 'fileupload', 'label' => 'Image', 'default' => ['url' => '']],
        ]],
    ];

    public function testPresent_FullRow_ReturnsFieldsAndItems(): void
    {
        $block = (new BlockReader())->present($this->row(
            '{"title":{"value":"Nos soins"},"title_size":{"type":"select","value":"xl"},"gone":{"value":"x"}}',
            '{"1":{"title":{"type":"text","value":"Visage"},"url":{"value":"/fr/3-visage"},"image":{"value":{"url":"https://shop/a.webp"}}},'
            . '"3":{"title":{"value":"Corps"}}}'
        ), self::DEFINITION);

        self::assertSame(42, $block['id']);
        self::assertSame('Selections', $block['type_name']);
        self::assertTrue($block['type_registered']);
        self::assertSame(['title' => 'Nos soins', 'title_size' => 'xl'], $block['fields']);
        self::assertSame([
            ['key' => 1, 'fields' => ['title' => 'Visage', 'url' => '/fr/3-visage', 'image' => 'https://shop/a.webp']],
            ['key' => 3, 'fields' => ['title' => 'Corps', 'url' => '', 'image' => '']],
        ], $block['items']);
    }

    #[DataProvider('emptyStates')]
    public function testPresent_EmptyState_ReturnsNoItem(?string $state): void
    {
        $block = (new BlockReader())->present($this->row('{}', $state), self::DEFINITION);

        self::assertSame([], $block['items']);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function emptyStates(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
        yield 'empty list' => ['[]'];
        yield 'empty first item' => ['{"1":[]}'];
        yield 'invalid json' => ['{'];
    }

    public function testPresent_UnregisteredType_ReadsStoredDeclarations(): void
    {
        $block = (new BlockReader())->present(
            $this->row('{"title":{"type":"text","value":"Nos soins"}}', '{"1":{"title":{"type":"text","value":"Visage"}}}'),
            []
        );

        self::assertFalse($block['type_registered']);
        self::assertSame(['title' => 'Nos soins'], $block['fields']);
        self::assertSame([['key' => 1, 'fields' => ['title' => 'Visage']]], $block['items']);
    }

    public function testTexts_KeepsProseOnly(): void
    {
        $texts = (new BlockReader())->texts($this->row(
            '{"title":{"value":"Nos soins"},"title_size":{"value":"xl"}}',
            '{"2":{"title":{"value":"Visage"},"url":{"value":"/fr/3-visage"},"image":{"value":{"url":"https://shop/a.webp"}}}}'
        ), self::DEFINITION);

        self::assertSame([
            ['block_id' => 42, 'path' => 'fields.title', 'label' => 'Title', 'type' => 'text', 'text' => 'Nos soins'],
            ['block_id' => 42, 'path' => 'items.2.title', 'label' => 'Item title', 'type' => 'text', 'text' => 'Visage'],
        ], $texts);
    }

    /**
     * @return array{id_prettyblocks: int, code: string, zone_name: string, position: int, template: string, id_lang: int, config: ?string, state: ?string}
     */
    private function row(?string $config, ?string $state): array
    {
        return [
            'id_prettyblocks' => 42,
            'code' => 'minty_selections',
            'zone_name' => 'displayHome',
            'position' => 3,
            'template' => 'default',
            'id_lang' => 1,
            'config' => $config,
            'state' => $state,
        ];
    }
}
