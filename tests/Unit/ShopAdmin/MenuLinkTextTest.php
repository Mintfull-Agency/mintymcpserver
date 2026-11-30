<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ShopAdmin;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\ShopAdmin\MenuLinkText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MenuLinkTextTest extends TestCase
{
    #[DataProvider('validUrls')]
    public function testUrl_HttpOrShopPath_IsKept(string $url): void
    {
        self::assertSame($url, MenuLinkText::url('  ' . $url . ' ', 'url'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validUrls(): array
    {
        return [
            'https' => ['https://www.example.com/sale?utm=menu'],
            'http' => ['http://example.com'],
            'path' => ['/content/4-about-us'],
        ];
    }

    #[DataProvider('invalidUrls')]
    public function testUrl_ScriptOrForeignScheme_IsRefused(string $url): void
    {
        $this->expectException(InvalidArgumentsException::class);

        MenuLinkText::url($url, 'url');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidUrls(): array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'entity encoded' => ['&#106;avascript:alert(1)'],
            'data' => ['data:text/html,<script>alert(1)</script>'],
            'protocol relative' => ['//evil.example.com'],
            'mailto' => ['mailto:shop@example.com'],
            'no host' => ['https://'],
            'quote' => ['https://example.com/"onmouseover="x'],
            'empty' => ['  '],
            'too long' => ['https://example.com/' . str_repeat('a', 120)],
        ];
    }

    public function testLabel_PlainText_IsTrimmed(): void
    {
        self::assertSame('Nouveautés', MenuLinkText::label(' Nouveautés ', 'label'));
    }

    #[DataProvider('invalidLabels')]
    public function testLabel_EmptyTagsOrTooLong_IsRefused(string $label): void
    {
        $this->expectException(InvalidArgumentsException::class);

        MenuLinkText::label($label, 'label');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidLabels(): array
    {
        return [
            'empty' => [''],
            'tag' => ['<img src=x>'],
            'braces' => ['{$smarty}'],
            'too long' => [str_repeat('a', 129)],
        ];
    }
}
