<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Seo;

use Mintfull\MintyMcpServer\Seo\TextChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextChecksTest extends TestCase
{
    #[DataProvider('texts')]
    public function testWords_Html_CountsWordsWithoutTags(string $html, int $expected): void
    {
        self::assertSame($expected, TextChecks::words($html));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function texts(): array
    {
        return [
            'empty' => ['', 0],
            'tags only' => ['<p> </p><br/>', 0],
            'adjacent paragraphs' => ['<p>one</p><p>two</p>', 2],
            'entities and punctuation' => ['Crème&nbsp;brûlée &amp; café — 2 kg', 5],
            'accents' => ['Élégant été', 2],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('titles')]
    public function testMetaTitle_Value_ReportsItsProblems(string $title, bool $duplicate, array $expected): void
    {
        self::assertSame($expected, array_column(TextChecks::metaTitle($title, $duplicate), 'check'));
    }

    /**
     * @return array<string, array{string, bool, list<string>}>
     */
    public static function titles(): array
    {
        return [
            'missing' => ['  ', false, ['meta_title_missing']],
            'fine' => ['Baume démaquillant 125 ml', false, []],
            'too long' => [str_repeat('a', 71), false, ['meta_title_too_long']],
            'exactly 70' => [str_repeat('é', 70), false, []],
            'duplicate' => ['Same title', true, ['meta_title_duplicate']],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('descriptions')]
    public function testMetaDescription_Value_ReportsItsProblems(string $description, bool $duplicate, array $expected): void
    {
        self::assertSame($expected, array_column(TextChecks::metaDescription($description, $duplicate), 'check'));
    }

    /**
     * @return array<string, array{string, bool, list<string>}>
     */
    public static function descriptions(): array
    {
        return [
            'missing' => ['', true, ['meta_description_missing']],
            'too short' => ['Short.', false, ['meta_description_too_short']],
            'fine' => [str_repeat('b', 120), false, []],
            'too long and shared' => [str_repeat('c', 161), true, ['meta_description_too_long', 'meta_description_duplicate']],
        ];
    }

    public function testBodyText_ThinOrEmpty_ReportsWithItsPrefix(): void
    {
        self::assertSame([['check' => 'content_missing', 'value' => '']], TextChecks::bodyText('<p></p>', 150, 'content'));
        self::assertSame([['check' => 'description_too_short', 'value' => 3]], TextChecks::bodyText('<p>one two three</p>', 50));
        self::assertSame([], TextChecks::bodyText(str_repeat('word ', 50), 50));
    }

    public function testLengthAdvice_LongTitleAndShortDescription_AdvisesBoth(): void
    {
        $advice = TextChecks::lengthAdvice(str_repeat('a', 85), 'Too short');

        self::assertCount(2, $advice);
        self::assertStringContainsString('85 characters', $advice[0]);
        self::assertStringContainsString('under 70', $advice[1]);
    }
}
