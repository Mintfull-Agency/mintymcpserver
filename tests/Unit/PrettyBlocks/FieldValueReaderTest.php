<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\PrettyBlocks;

use Mintfull\MintyMcpServer\PrettyBlocks\FieldValueReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FieldValueReaderTest extends TestCase
{
    /**
     * @param array<string, mixed> $declaration
     */
    #[DataProvider('storedValues')]
    public function testRead_ByFieldType_ReturnsPlainValue(array $declaration, mixed $stored, mixed $expected): void
    {
        self::assertSame($expected, (new FieldValueReader())->read($declaration, $stored));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, mixed, mixed}>
     */
    public static function storedValues(): iterable
    {
        yield 'text' => [['type' => 'text'], 'Soins', 'Soins'];
        yield 'missing value falls back on the default' => [['type' => 'text', 'default' => 'Hello'], null, 'Hello'];
        yield 'checkbox' => [['type' => 'checkbox'], '1', true];
        yield 'select keeps the key' => [['type' => 'select', 'choices' => ['xl' => 'Large']], 'xl', 'xl'];
        yield 'camelCase type' => [['type' => 'radioGroup'], 'left', 'left'];
        yield 'multiselect' => [['type' => 'multiselect'], ['a', 'b'], ['a', 'b']];
        yield 'fileupload' => [['type' => 'fileupload'], ['url' => 'https://shop/img/x.webp', 'extension' => 'webp'], 'https://shop/img/x.webp'];
        yield 'empty fileupload' => [['type' => 'fileupload', 'default' => ['url' => '']], null, ''];
        yield 'selector' => [
            ['type' => 'selector', 'collection' => 'Category'],
            ['show' => ['id' => '12', 'primary' => 12, 'name' => 'Soins', 'formatted' => '12 - Soins']],
            ['id' => 12, 'label' => '12 - Soins'],
        ];
        yield 'empty selector' => [['type' => 'selector'], ['show' => ['id' => 0]], null];
        yield 'title' => [['type' => 'title'], ['tag' => 'h2', 'value' => 'Bonjour'], ['text' => 'Bonjour', 'tag' => 'h2']];
        yield 'slider' => [['type' => 'slider'], '4', 4];
    }

    #[DataProvider('texts')]
    public function testReadText_SkipsWhatIsNotProse(string $type, mixed $stored, string $expected): void
    {
        self::assertSame($expected, (new FieldValueReader())->readText(['type' => $type], $stored));
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function texts(): iterable
    {
        yield 'plain text' => ['text', ' Nos soins ', 'Nos soins'];
        yield 'html' => ['editor', '<p>Bonjour</p>', '<p>Bonjour</p>'];
        yield 'title' => ['title', ['tag' => 'h2', 'value' => 'Bonjour'], 'Bonjour'];
        yield 'absolute url' => ['text', 'https://example.com/video', ''];
        yield 'relative url' => ['text', '/fr/12-soins', ''];
        yield 'anchor' => ['text', '#faq', ''];
        yield 'number' => ['text', '12', ''];
        yield 'empty' => ['text', '', ''];
        yield 'sentence starting with a slash-free word' => ['text', 'Voir https://example.com', 'Voir https://example.com'];
    }
}
