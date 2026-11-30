<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Cms;

use Mintfull\MintyMcpServer\Cms\CmsTexts;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CmsTextsTest extends TestCase
{
    public function testPage_ValidFields_MapsToColumnsAndTrims(): void
    {
        $texts = CmsTexts::page(['title' => ' Livraison ', 'link_rewrite' => 'livraison-et-retours', 'content' => '<p>Sous 48 h</p>', 'seo_title' => '']);

        self::assertSame(['meta_title' => 'Livraison', 'link_rewrite' => 'livraison-et-retours', 'content' => '<p>Sous 48 h</p>', 'head_seo_title' => ''], $texts->columns);
    }

    public function testCategory_Name_MapsToColumn(): void
    {
        self::assertSame(['name' => 'Conseils', 'meta_title' => ''], CmsTexts::category(['name' => 'Conseils', 'meta_title' => ''])->columns);
    }

    public function testPage_NoField_IsEmpty(): void
    {
        self::assertTrue(CmsTexts::page([])->isEmpty());
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('invalidPages')]
    public function testPage_InvalidField_Throws(array $fields): void
    {
        $this->expectException(InvalidArgumentsException::class);
        CmsTexts::page($fields);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidPages(): array
    {
        return [
            'unknown field' => [['name' => 'Livraison']],
            'not a text' => [['title' => 12]],
            'empty title' => [['title' => '  ']],
            'forbidden character' => [['title' => 'A < B']],
            'bad url' => [['link_rewrite' => 'Livraison & retours']],
            'empty url' => [['link_rewrite' => '']],
            'too long' => [['title' => str_repeat('a', 256)]],
        ];
    }

    public function testCategory_HashInName_Throws(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        CmsTexts::category(['name' => 'Aide #1']);
    }

    public function testCategory_HtmlInDescription_IsRefusedAsPlainText(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('description is plain text');
        CmsTexts::category(['description' => '<p>Nos conseils</p>']);
    }

    public function testCategory_PlainDescription_IsKept(): void
    {
        self::assertSame(['description' => 'Nos conseils & astuces'], CmsTexts::category(['description' => 'Nos conseils & astuces'])->columns);
    }

    #[DataProvider('coreLinkRewrites')]
    public function testPage_LinkRewrite_FollowsTheCoreRule(string $linkRewrite, bool $accented, bool $valid): void
    {
        if (!$valid) {
            $this->expectException(InvalidArgumentsException::class);
        }
        self::assertSame(['link_rewrite' => $linkRewrite], CmsTexts::page(['link_rewrite' => $linkRewrite], $accented)->columns);
    }

    /**
     * @return array<string, array{string, bool, bool}>
     */
    public static function coreLinkRewrites(): array
    {
        return [
            'underscore and capitals' => ['Livraison_Retours', false, true],
            'accented, not allowed' => ['livraison-épicée', false, false],
            'accented, allowed' => ['livraison-épicée', true, true],
            'space, allowed accents' => ['livraison retours', true, false],
            'slash' => ['a/b', false, false],
        ];
    }

    #[DataProvider('slugs')]
    public function testTruncateSlug_LongSlug_CutsAtADash(string $slug, int $max, string $expected): void
    {
        self::assertSame($expected, CmsTexts::truncateSlug($slug, $max));
    }

    /**
     * @return array<string, array{string, int, string}>
     */
    public static function slugs(): array
    {
        return [
            'short' => ['livraison-et-retours', 128, 'livraison-et-retours'],
            'cut at the last dash' => ['livraison-et-retours', 15, 'livraison-et'],
            'no dash' => ['livraisonetretours', 10, 'livraisone'],
            'dash right at the limit' => ['livraison-et-retours', 10, 'livraison'],
            'default limit' => [str_repeat('abcd-', 40), 128, rtrim(substr(str_repeat('abcd-', 40), 0, 124), '-')],
        ];
    }
}
