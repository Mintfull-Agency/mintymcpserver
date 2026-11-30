<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\PrettyBlocks;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\PrettyBlocks\FieldValueWriter;
use Mintfull\MintyMcpServer\PrettyBlocks\TextSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FieldValueWriterTest extends TestCase
{
    private function writer(): FieldValueWriter
    {
        return new FieldValueWriter(
            new TextSanitizer(),
            static fn (string $collection, int $id): ?string => 'Product' === $collection && 42 === $id ? 'Serum' : null,
            static fn (string $url): string => str_replace('https://cdn.example/', 'https://shop.test/img/', $url)
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, mixed, mixed}>
     */
    public static function provideValues(): iterable
    {
        $choices = ['choices' => ['xl' => 'Large', 'sm' => 'Small']];

        yield 'text drops tags' => [['type' => 'text'], 'Our <b>care</b>', 'Our care'];
        yield 'checkbox from string' => [['type' => 'checkbox'], 'false', false];
        yield 'checkbox from bool' => [['type' => 'checkbox'], true, true];
        yield 'select by key' => [['type' => 'select'] + $choices, 'sm', 'sm'];
        yield 'select by label' => [['type' => 'select'] + $choices, 'large', 'xl'];
        yield 'radio group spelling' => [['type' => 'radio_group'] + $choices, 'xl', 'xl'];
        yield 'multiselect' => [['type' => 'multiselect'] + $choices, ['Small', 'xl'], ['sm', 'xl']];
        yield 'slider' => [['type' => 'slider', 'min' => 0, 'max' => 10], '4', 4];
        yield 'date' => [['type' => 'datepicker'], '2026-10-15', '2026-10-15'];
        yield 'colour' => [['type' => 'color'], '#a1b2c3', '#a1b2c3'];
        yield 'selector' => [['type' => 'selector', 'collection' => 'Product'], 42, ['show' => ['id' => 42, 'primary' => 42, 'name' => 'Serum', 'formatted' => '42 - Serum']]];
        yield 'selector cleared' => [['type' => 'selector', 'collection' => 'Product'], null, false];
        yield 'fileupload imported' => [['type' => 'fileupload'], 'https://cdn.example/a/clip.mp4', ['url' => 'https://shop.test/img/a/clip.mp4', 'extension' => 'mp4', 'mediatype' => 'video', 'filename' => 'clip.mp4']];
        yield 'fileupload cleared' => [['type' => 'fileupload'], '', ['url' => '']];
    }

    #[DataProvider('provideValues')]
    public function testWrite_PlainValue_ReturnsStoredForm(array $declaration, mixed $value, mixed $expected): void
    {
        self::assertSame($expected, $this->writer()->write($declaration, $value));
    }

    public function testWrite_Title_KeepsTagAndFormatting(): void
    {
        $current = ['tag' => 'h2', 'classes' => ['x'], 'value' => 'Avant', 'bold' => true];

        self::assertSame(
            ['tag' => 'h2', 'classes' => ['x'], 'value' => 'After', 'bold' => true],
            $this->writer()->write(['type' => 'title'], 'After', $current)
        );
        self::assertSame('h3', $this->writer()->write(['type' => 'title'], ['tag' => 'h3'], $current)['tag']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, mixed}>
     */
    public static function provideInvalidValues(): iterable
    {
        yield 'unknown choice' => [['type' => 'select', 'choices' => ['xl' => 'Large']], 'huge'];
        yield 'slider out of range' => [['type' => 'slider', 'min' => 0, 'max' => 10], 11];
        yield 'not a date' => [['type' => 'datepicker'], '15/10/2026'];
        yield 'not a colour' => [['type' => 'color'], 'red; background:url(x)'];
        yield 'checkbox garbage' => [['type' => 'checkbox'], 'maybe'];
        yield 'missing entity' => [['type' => 'selector', 'collection' => 'Product'], 7];
        yield 'relative file' => [['type' => 'fileupload'], '/img/a.jpg'];
        yield 'heading' => [['type' => 'heading'], 'x'];
        yield 'bad title tag' => [['type' => 'title'], ['text' => 'x', 'tag' => 'script']];
    }

    #[DataProvider('provideInvalidValues')]
    public function testWrite_InvalidValue_Throws(array $declaration, mixed $value): void
    {
        $this->expectException(InvalidArgumentsException::class);

        $this->writer()->write($declaration, $value);
    }
}
