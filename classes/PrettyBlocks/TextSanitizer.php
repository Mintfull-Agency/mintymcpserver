<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Support\ScriptUrl;

/**
 * Cleans a text the way the PrettyBlocks editor does before storing it.
 */
final class TextSanitizer
{
    // Quill cannot read these back: the field opens EMPTY in the editor while the
    // front still renders it, and the first keystroke wipes the content.
    private const UNREADABLE_BY_EDITOR = ['div', 'section', 'article', 'figure', 'figcaption', 'cite', 'table'];

    private const UNSAFE_HTML = 'Unsafe HTML: no <script>, <iframe>, <embed>, <object>, <form>, on...= attributes or javascript: links.';
    private const UNSAFE_HTML_HINT = 'Remove the scripts, embeds and event attributes from the HTML (iframes are allowed only when the shop allows them). Nothing was saved.';
    private const SCRIPT_URL_HINT = 'This field is plain text and may be printed in a link: write the text itself, without a script scheme at the start (a web link starts with https://). Nothing was saved.';

    /** @var \Closure(string): string */
    private \Closure $purifier;

    /** @var \Closure(string): bool */
    private \Closure $isSafe;

    /**
     * @param (callable(string): string)|null $purifier HTML purifier of the shop, identity when omitted
     * @param (callable(string): bool)|null $isSafe HTML check run after the purifier; a built-in check when omitted
     */
    public function __construct(?callable $purifier = null, ?callable $isSafe = null)
    {
        $this->purifier = null === $purifier ? static fn (string $html): string => $html : $purifier(...);
        $this->isSafe = null === $isSafe ? self::isSafeHtml(...) : $isSafe(...);
    }

    /**
     * The sanitizer of a shop: the core purifier, then the core's field validation
     * (Validate::isCleanHtml, iframes when the shop allows them). The purifier alone is not
     * enough: it returns its input unchanged when PS_USE_HTMLPURIFIER is off, and PrettyBlocks
     * renders editor fields unescaped.
     */
    public static function forShop(int $idShop): self
    {
        $allowIframe = (bool) \Configuration::get('PS_ALLOW_HTML_IFRAME', null, null, $idShop);

        return new self(
            static fn (string $html): string => (string) \Tools::purifyHTML($html),
            static fn (string $html): bool => (bool) \Validate::isCleanHtml($html, $allowIframe)
        );
    }

    /**
     * Built-in check, used when no shop check is injected (unit tests, tools without a shop):
     * the main rules of Validate::isCleanHtml without iframes.
     */
    public static function isSafeHtml(string $html): bool
    {
        return 1 !== preg_match('~<\s*script|<\s*(i?frame|form|input|embed|object)|\son\w+\s*=|script\s*:~i', $html)
            && !str_contains($html, "\xE2\x80\xAE");
    }

    /**
     * @throws InvalidArgumentsException when the HTML is unsafe or would not survive the editor
     */
    public function clean(string $type, string $text): string
    {
        if ('editor' !== $type) {
            $plain = trim(strip_tags($text));
            // A plain text may end up in a link of the template: never a script URL.
            if (ScriptUrl::isScriptUrl($plain)) {
                throw new InvalidArgumentsException('A text cannot start with javascript:, vbscript: or data:.', self::SCRIPT_URL_HINT);
            }

            return $plain;
        }

        $html = trim(($this->purifier)($text));
        // Checked here too: the shop check alone misses encoded schemes when the purifier is off.
        if (!($this->isSafe)($html) || ScriptUrl::htmlHasScriptUrl($html)) {
            throw new InvalidArgumentsException(self::UNSAFE_HTML, self::UNSAFE_HTML_HINT);
        }
        foreach (self::UNREADABLE_BY_EDITOR as $tag) {
            if (1 === preg_match('~<' . $tag . '[\s>/]~i', $html)) {
                throw new InvalidArgumentsException(sprintf('<%s> is not supported by the block editor: use <p>, <h2>-<h6>, <ul>/<ol>, <blockquote>, <strong>, <em>, <a>, <br>.', $tag));
            }
        }

        return $html;
    }
}
