<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\PrettyBlocks\TextSanitizer;
use Mintfull\MintyMcpServer\Support\ScriptUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ScriptUrlTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function scriptUrls(): iterable
    {
        yield 'plain' => ['javascript:alert(1)'];
        yield 'named entity colon' => ['javascript&colon;alert(1)'];
        yield 'decimal entity' => ['&#106;avascript:alert(1)'];
        yield 'hex entity' => ['&#x6A;avascript:alert(1)'];
        yield 'numeric colon without semicolon' => ['javascript&#58alert(1)'];
        yield 'upper-case hex colon' => ['javascript&#X3A;alert(1)'];
        yield 'double escaped' => ['&amp;#106;avascript:alert(1)'];
        yield 'tab inside' => ["java\tscript:alert(1)"];
        yield 'newline inside' => ["java\nscript:alert(1)"];
        yield 'leading control' => ["\x01javascript:alert(1)"];
        yield 'upper case' => ['JaVaScRiPt:alert(1)'];
        yield 'vbscript' => ['vbscript:msgbox(1)'];
        yield 'data html' => ['data:text/html;base64,PHNjcmlwdD4='];
    }

    #[DataProvider('scriptUrls')]
    public function testIsScriptUrl_EncodedSchemes_AreDetected(string $url): void
    {
        self::assertTrue(ScriptUrl::isScriptUrl($url));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function safeUrls(): iterable
    {
        yield 'https' => ['https://example.com/a?b=javascript:'];
        yield 'relative' => ['/content/1-livraison'];
        yield 'mailto' => ['mailto:shop@example.com'];
        yield 'inline image' => ['data:image/png;base64,iVBORw0KGgo='];
        yield 'plain text' => ['Livraison offerte dès 50 €'];
    }

    #[DataProvider('safeUrls')]
    public function testIsScriptUrl_OrdinaryValues_AreAllowed(string $url): void
    {
        self::assertFalse(ScriptUrl::isScriptUrl($url));
    }

    public function testHtmlHasScriptUrl_EncodedHrefSrcAndSrcset_AreDetected(): void
    {
        self::assertTrue(ScriptUrl::htmlHasScriptUrl('<p><a href="javascript&colon;alert(document.domain)">x</a></p>'));
        self::assertTrue(ScriptUrl::htmlHasScriptUrl("<a href='&#106;avascript:alert(1)'>x</a>"));
        self::assertTrue(ScriptUrl::htmlHasScriptUrl('<a href=java&#x09;script:alert(1)>x</a>'));
        self::assertTrue(ScriptUrl::htmlHasScriptUrl('<svg><a xlink:href="javascript:alert(1)">x</a></svg>'));
        self::assertTrue(ScriptUrl::htmlHasScriptUrl('<img srcset="/a.jpg 1x, javascript:alert(1) 2x">'));
        self::assertTrue(ScriptUrl::htmlHasScriptUrl('<a/href="javascript&#58alert(1)">x</a>'));
        self::assertTrue(ScriptUrl::htmlHasScriptUrl('<a title="x"href="javascript:alert(1)">x</a>'));
    }

    public function testHtmlHasScriptUrl_OrdinaryHtml_IsAllowed(): void
    {
        self::assertFalse(ScriptUrl::htmlHasScriptUrl('<p>Read <a href="https://example.com/guide">the guide</a> <img src="data:image/jpeg;base64,/9j/4AAQ"></p>'));
        self::assertFalse(ScriptUrl::htmlHasScriptUrl('<p>javascript: is just a word here</p>'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function srcdocFragments(): iterable
    {
        $document = '&lt;script&gt;alert(document.domain)&lt;/script&gt;';
        yield 'double quotes' => ['<p>Brand</p><iframe srcdoc="' . $document . '" style="display:none"></iframe>'];
        yield 'single quotes' => ["<iframe srcdoc='" . $document . "'></iframe>"];
        yield 'unquoted' => ['<iframe srcdoc=&lt;img&#32;src=x&#32;onerror=alert(1)&gt;></iframe>'];
        yield 'slash separated' => ['<iframe/srcdoc="' . $document . '"></iframe>'];
        yield 'after a quoted attribute' => ['<iframe title="x"srcdoc="' . $document . '"></iframe>'];
        yield 'upper case' => ['<IFRAME SRCDOC="' . $document . '"></IFRAME>'];
        yield 'spaces around equals' => ["<iframe\n  SrcDoc \t=\n\"" . $document . '"></iframe>'];
        yield 'harmless content' => ['<iframe srcdoc="<p>hello</p>"></iframe>'];
    }

    #[DataProvider('srcdocFragments')]
    public function testHtmlHasScriptUrl_SrcdocAttribute_IsAlwaysRefused(string $html): void
    {
        self::assertTrue(ScriptUrl::htmlHasScriptUrl($html));
    }

    public function testHtmlHasScriptUrl_SrcdocAsPlainWord_IsAllowed(): void
    {
        self::assertFalse(ScriptUrl::htmlHasScriptUrl('<p>The srcdoc attribute of an iframe is not used here.</p>'));
    }

    /**
     * Run alone: a pattern already compiled with the JIT in this process ignores the backtracking limit.
     */
    #[RunInSeparateProcess]
    public function testHtmlHasScriptUrl_RegexFailure_IsTreatedAsUnsafe(): void
    {
        $jit = (string) ini_get('pcre.jit');
        $limit = (string) ini_get('pcre.backtrack_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
        try {
            self::assertTrue(ScriptUrl::htmlHasScriptUrl(str_repeat('<p class="a" title="b">x</p>', 50)));
        } finally {
            ini_set('pcre.jit', $jit);
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    public function testTextSanitizer_EditorWithSrcdocIframeAndPurifierOff_IsRefused(): void
    {
        // What a shop with PS_USE_HTMLPURIFIER=0 and PS_ALLOW_HTML_IFRAME=1 lets through.
        $sanitizer = new TextSanitizer(static fn (string $html): string => $html, static fn (string $html): bool => true);

        $this->expectExceptionMessage('Unsafe HTML');
        $sanitizer->clean('editor', '<iframe srcdoc="&lt;script&gt;alert(document.domain)&lt;/script&gt;"></iframe>');
    }

    public function testTextSanitizer_EditorWithEncodedScriptLinkAndPurifierOff_IsRefused(): void
    {
        // Identity purifier and an always-true shop check: what a shop with PS_USE_HTMLPURIFIER=0 lets through.
        $sanitizer = new TextSanitizer(static fn (string $html): string => $html, static fn (string $html): bool => true);

        $this->expectExceptionMessage('Unsafe HTML');
        $sanitizer->clean('editor', '<p><a href="javascript&colon;alert(document.domain)">x</a></p>');
    }

    public function testTextSanitizer_PlainTextWithTabSplitScheme_IsRefused(): void
    {
        $this->expectExceptionMessage('cannot start with javascript:');
        (new TextSanitizer())->clean('text', "java\tscript:alert(1)");
    }
}
