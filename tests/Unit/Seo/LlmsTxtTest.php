<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Seo;

use Mintfull\MintyMcpServer\Seo\LlmsTxt;
use PHPUnit\Framework\TestCase;

final class LlmsTxtTest extends TestCase
{
    public function testBuild_ShopData_GivesAMarkdownSummary(): void
    {
        $content = LlmsTxt::build(
            'Maison <b>Test</b>',
            "Cosmétiques\nnaturels  faits à Lyon.",
            [['name' => 'Soins [visage]', 'url' => 'https://shop.example/fr/3-soins']],
            [['title' => 'CGV', 'url' => 'https://shop.example/fr/content/3-cgv']],
            'https://shop.example/fr/contact',
            'https://shop.example/fr/'
        );

        self::assertSame(
            "# Maison Test\n\n> Cosmétiques naturels faits à Lyon.\n\nOnline shop: https://shop.example/fr/\n\n"
            . "## Categories\n\n- [Soins (visage)](https://shop.example/fr/3-soins)\n\n"
            . "## Shop information\n\n- [CGV](https://shop.example/fr/content/3-cgv)\n- [Contact](https://shop.example/fr/contact)\n\n"
            . LlmsTxt::MARKER . "\n",
            $content
        );
        self::assertTrue(LlmsTxt::isOurs($content));
    }

    public function testBuild_NothingButTheName_StaysMinimal(): void
    {
        $content = LlmsTxt::build('Shop', '', [], [], null, 'https://shop.example/');

        self::assertStringNotContainsString('##', $content);
        self::assertStringNotContainsString('> ', $content);
    }

    public function testIsOurs_HandWrittenFile_IsNot(): void
    {
        self::assertFalse(LlmsTxt::isOurs("# My shop\n"));
    }
}
