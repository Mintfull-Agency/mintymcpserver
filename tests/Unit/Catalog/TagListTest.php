<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\TagList;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TagListTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, list<string>}>
     */
    public static function validProvider(): iterable
    {
        yield 'comma separated string' => ['Licence, Module ,PrestaShop', ['Licence', 'Module', 'PrestaShop']];
        yield 'list of strings' => [['Licence', 'Série limitée'], ['Licence', 'Série limitée']];
        yield 'empty string removes every tag' => ['', []];
        yield 'empty list removes every tag' => [[], []];
        yield 'empties are dropped' => ['Licence,, ,Module', ['Licence', 'Module']];
        yield 'duplicates are dropped case-insensitively, first spelling kept' => [['Licence', 'licence', 'LICENCE '], ['Licence']];
        yield 'inner whitespace is collapsed' => ["Série \t limitée", ['Série limitée']];
        yield '32 characters is the limit' => [str_repeat('a', 32), [str_repeat('a', 32)]];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('validProvider')]
    public function testParse_ValidInput_ReturnsNormalisedTags(mixed $value, array $expected): void
    {
        self::assertSame($expected, TagList::parse($value, 'tags'));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'too long' => [str_repeat('a', 33), 'exceeds 32 characters'];
        yield 'html' => ['<script>', 'forbidden character'];
        yield 'braces' => [['{licence}'], 'forbidden character'];
        yield 'equal sign' => ['a=b', 'forbidden character'];
        yield 'comma inside a list item' => [['Licence, Module'], 'contains a comma'];
        yield 'non string item' => [['Licence', 12], 'must only contain strings'];
        yield 'number' => [12, 'comma separated string or an array'];
        yield 'object' => [['fr' => 'Licence'], 'comma separated string or an array'];
        yield 'too many tags' => [implode(',', array_map(static fn (int $i): string => 'tag' . $i, range(1, 31))), 'more than 30 tags'];
    }

    #[DataProvider('invalidProvider')]
    public function testParse_InvalidInput_Throws(mixed $value, string $message): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        TagList::parse($value, 'tags.fr');
    }

    public function testParse_InvalidTag_ExplainsHowToFix(): void
    {
        try {
            TagList::parse(str_repeat('a', 40), 'tags');
            self::fail('Expected an exception');
        } catch (InvalidArgumentsException $e) {
            self::assertNotNull($e->hint());
            self::assertStringContainsString('32 characters', (string) $e->hint());
        }
    }
}
