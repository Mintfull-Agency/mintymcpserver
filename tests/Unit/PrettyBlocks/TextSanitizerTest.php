<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\PrettyBlocks;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockPatcher;
use Mintfull\MintyMcpServer\PrettyBlocks\TextSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextSanitizerTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUnsafeHtml(): iterable
    {
        yield 'script' => ['<p>Hi</p><script>alert(1)</script>'];
        yield 'event attribute' => ['<p><img src="x" onerror="alert(1)"></p>'];
        yield 'javascript link' => ['<p><a href="javascript:alert(1)">x</a></p>'];
        yield 'iframe' => ['<p><iframe src="https://example.test"></iframe></p>'];
        yield 'form' => ['<form action="/"><input name="x"></form>'];
        yield 'embed' => ['<embed src="x.swf">'];
        yield 'right-to-left override' => ["<p>a\u{202E}b</p>"];
    }

    #[DataProvider('provideUnsafeHtml')]
    public function testClean_UnsafeEditorHtml_Throws(string $html): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Unsafe HTML');

        (new TextSanitizer())->clean('editor', $html);
    }

    public function testClean_SafeEditorHtml_IsKept(): void
    {
        $html = '<p>Hello <a href="https://example.test">you</a></p>';

        self::assertSame($html, (new TextSanitizer())->clean('editor', $html));
    }

    public function testClean_InjectedCheck_RunsOnThePurifiedHtml(): void
    {
        $seen = [];
        $sanitizer = new TextSanitizer(
            static fn (string $html): string => strtoupper($html),
            static function (string $html) use (&$seen): bool {
                $seen[] = $html;

                return false;
            }
        );

        try {
            $sanitizer->clean('editor', '<p>x</p>');
            self::fail('The injected check was ignored.');
        } catch (InvalidArgumentsException) {
            self::assertSame(['<P>X</P>'], $seen);
        }
    }

    public function testClean_PurifierLetsAScriptThrough_StillRefused(): void
    {
        // Tools::purifyHTML returns its input unchanged when PS_USE_HTMLPURIFIER is off.
        $this->expectException(InvalidArgumentsException::class);

        (new TextSanitizer(static fn (string $html): string => $html))->clean('editor', '<script>alert(1)</script>');
    }

    public function testClean_PlainTextStartingWithAScriptUrl_Throws(): void
    {
        try {
            (new TextSanitizer())->clean('text', ' javascript:alert(1)');
            self::fail('A plain text starting with javascript: must be refused.');
        } catch (InvalidArgumentsException $e) {
            // The hint speaks of the plain text field, not of HTML the client did not send.
            self::assertStringContainsString('plain text', (string) $e->hint());
            self::assertStringNotContainsString('iframe', (string) $e->hint());
        }
    }

    public function testClean_PlainText_StripsTags(): void
    {
        self::assertSame('Hello you', (new TextSanitizer())->clean('textarea', ' Hello <b>you</b> '));
    }

    public function testPatchTexts_UnsafeEditorHtml_NamesThePath(): void
    {
        $definition = ['code' => 'minty_faq', 'repeater' => ['groups' => ['answer' => ['type' => 'editor', 'label' => 'Answer']]]];

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('"items.1.answer": Unsafe HTML');

        (new BlockPatcher())->patchTexts('{}', '{"1":{"answer":{"type":"editor","value":""}}}', $definition, ['items.1.answer' => '<img src=x onerror=alert(1)>']);
    }

    public function testPatchValues_UnsafeEditorHtml_NamesThePath(): void
    {
        $definition = ['code' => 'minty_text', 'config' => ['fields' => ['body' => ['type' => 'editor', 'label' => 'Body']]]];

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('"fields.body": Unsafe HTML');

        (new BlockPatcher())->patchValues('{}', null, $definition, ['fields.body' => '<p onclick="x()">Hi</p>']);
    }
}
