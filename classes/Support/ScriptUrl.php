<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Support;

/**
 * Detects script URLs the way a browser reads them, whatever the shop's HTMLPurifier setting:
 * Validate::isCleanHtml only matches the raw text "script:", so "javascript&colon;", "&#106;avascript:"
 * or "java<TAB>script:" get through it when PS_USE_HTMLPURIFIER is off.
 */
final class ScriptUrl
{
    /** Attributes whose value a browser loads or follows as a URL. */
    private const URL_ATTRIBUTES = 'href|src|action|formaction|xlink:href|poster|background|data|cite|longdesc|lowsrc|dynsrc|ping|srcset';

    /**
     * Attributes whose value a browser parses as a whole HTML document in the page's origin
     * (iframe srcdoc): refused whatever their content, so no decoding of it can be missed.
     */
    private const DOCUMENT_ATTRIBUTES = 'srcdoc';

    /** Inline images pasted in an editor stay allowed. */
    private const SAFE_DATA_IMAGE = '~^data:image/(png|jpe?g|gif|webp);base64,~i';

    /**
     * Whether a URL (or a plain text a template may print in a link) runs a script once decoded.
     */
    public static function isScriptUrl(string $value): bool
    {
        $decoded = $value;
        // Entities may be nested once ("&amp;#106;") by editors or double escaping.
        for ($i = 0; $i < 3; ++$i) {
            $next = html_entity_decode(self::decodeNumericReferences($decoded), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($next === $decoded) {
                break;
            }
            $decoded = $next;
        }
        // Browsers drop ASCII tab and newlines anywhere in a URL and C0 controls and spaces around it.
        $normalised = (string) preg_replace('~[\x00-\x20\x7F]+~', '', $decoded);

        return 1 === preg_match('~^(javascript|vbscript|livescript|data):~i', $normalised)
            && 1 !== preg_match(self::SAFE_DATA_IMAGE, $normalised);
    }

    /**
     * Browsers decode "&#58" and "&#x3a" even without the final ";", html_entity_decode() does not.
     */
    private static function decodeNumericReferences(string $text): string
    {
        return (string) preg_replace_callback(
            '~&#(?:[xX]([0-9a-fA-F]{1,6})|([0-9]{1,7}));?~',
            static function (array $match): string {
                $code = '' !== $match[1] ? (int) hexdec($match[1]) : (int) $match[2];

                return $code > 0 && $code <= 0x10FFFF ? (string) mb_chr($code, 'UTF-8') : '';
            },
            $text
        );
    }

    /**
     * Whether an HTML fragment holds a URL attribute that decodes to a script URL, or an attribute
     * holding a whole HTML document (srcdoc), which runs in the shop's origin when
     * PS_USE_HTMLPURIFIER is off and PS_ALLOW_HTML_IFRAME is on.
     */
    public static function htmlHasScriptUrl(string $html): bool
    {
        $documentAttribute = preg_match('~[\s"\'/](?:' . self::DOCUMENT_ATTRIBUTES . ')\s*=~i', $html);
        if (0 !== $documentAttribute) {
            // Found, or the regex failed (backtracking limit): treat the fragment as unsafe.
            return true;
        }

        $pattern = '~[\s"\'/](' . self::URL_ATTRIBUTES . ')\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~i';
        if (false === preg_match_all($pattern, $html, $matches, PREG_SET_ORDER)) {
            // Backtracking limit or invalid UTF-8: treat the fragment as unsafe.
            return true;
        }
        foreach ($matches as $match) {
            $value = ($match[2] ?? '') . ($match[3] ?? '') . ($match[4] ?? '');
            // srcset lists "url size" pairs separated by commas; any other attribute is a single URL.
            $urls = 0 === strcasecmp($match[1], 'srcset')
                ? array_map(static fn (string $entry): string => explode(' ', trim($entry))[0], explode(',', $value))
                : [$value];
            foreach ($urls as $url) {
                if (self::isScriptUrl($url)) {
                    return true;
                }
            }
        }

        return false;
    }
}
