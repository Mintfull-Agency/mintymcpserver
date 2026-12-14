<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CustomerMessage;

use Mintfull\MintyMcpServer\CustomerMessage\MessageText;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MessageTextTest extends TestCase
{
    public function testTitle_WithExtraSpaces_ReturnsOneLine(): void
    {
        self::assertSame('Merci pour votre fidélité', MessageText::title("  Merci  pour\nvotre\tfidélité "));
    }

    public function testBody_WithWindowsLineBreaksAndBlankLines_KeepsParagraphs(): void
    {
        self::assertSame(
            "Merci pour vos commandes.\n\nÀ très vite !",
            MessageText::body("Merci pour vos commandes.  \r\n\r\n\r\n\r\nÀ très vite !\x07")
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function refusedTitles(): iterable
    {
        yield 'empty' => ["  \n ", 'title', 'empty'];
        yield 'too long' => [str_repeat('a', MessageText::TITLE_MAX_LENGTH + 1), 'title', 'too_long'];
        yield 'html' => ['Merci <b>beaucoup</b>', 'title', 'forbidden_characters'];
        yield 'placeholder' => ['Merci {firstname}', 'title', 'forbidden_characters'];
        yield 'url' => ['Voir https://example.test', 'title', 'address'];
        yield 'www' => ['Voir www.example', 'title', 'address'];
        yield 'domain' => ['Rendez-vous sur example.com', 'title', 'address'];
        yield 'e-mail' => ['Écrivez à someone@example.test', 'title', 'address'];
    }

    #[DataProvider('refusedTitles')]
    public function testTitle_WithRefusedText_ThrowsWithFieldCode(string $title, string $field, string $code): void
    {
        try {
            MessageText::title($title);
            self::fail('The title should be refused.');
        } catch (InvalidArgumentsException $e) {
            self::assertSame([$field => $code], $e->fields());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedBodies(): iterable
    {
        yield 'empty' => ["\n\n", 'empty'];
        yield 'too long' => [str_repeat('a', MessageText::BODY_MAX_LENGTH + 1), 'too_long'];
        yield 'too many paragraphs' => ["Un.\n\nDeux.\n\nTrois.\n\nQuatre.", 'too_many_paragraphs'];
        yield 'script' => ['<script>alert(1)</script>', 'forbidden_characters'];
        yield 'javascript scheme' => ['Cliquez javascript://alert', 'address'];
    }

    #[DataProvider('refusedBodies')]
    public function testBody_WithRefusedText_ThrowsWithFieldCode(string $body, string $code): void
    {
        try {
            MessageText::body($body);
            self::fail('The message should be refused.');
        } catch (InvalidArgumentsException $e) {
            self::assertSame(['message' => $code], $e->fields());
        }
    }

    public function testBody_WithPlainFrenchText_IsAccepted(): void
    {
        $text = "Merci d'avoir été là cette année : 12 commandes, ça compte !\n\nL'équipe vous souhaite de belles fêtes.";

        self::assertSame($text, MessageText::body($text));
    }
}
