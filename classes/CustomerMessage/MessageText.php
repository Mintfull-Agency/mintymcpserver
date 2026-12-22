<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CustomerMessage;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * The two texts the assistant writes in a message: a title (also the e-mail subject) and a body of
 * one to three short paragraphs. Plain text only, checked here before anything is shown or sent:
 * - no < > { }: no HTML, and no {placeholder} that Mail::Send would replace;
 * - no web address nor e-mail address: links come from the button only, built by the module, so
 *   an e-mail sent from the shop cannot point anywhere else (phishing through an injected text).
 */
final class MessageText
{
    public const TITLE_MAX_LENGTH = 80;
    public const BODY_MAX_LENGTH = 1200;
    public const MAX_PARAGRAPHS = 3;

    private const FORBIDDEN_CHARACTERS = '/[<>{}]/u';

    /**
     * A scheme (http://, javascript:// ...), www., an e-mail address, or any host name: labels joined
     * by dots with no space, the last one of two letters or more, whatever the top-level domain
     * (mail clients turn shop-secure.xyz into a link as well as shop.com). A label needs a letter,
     * so that 12.50 or 1.5 stay allowed. A sentence glued to the next one ("Merci.Bonne journée") is
     * refused too: the answer asks for a space after the dot.
     */
    private const ADDRESS = '~(?:\b[a-z][a-z0-9+.-]*://|\bwww\.|[^\s@]+@[^\s@]+\.\p{L}{2,}|(?<![\p{L}\p{N}.-])(?:[\p{L}\p{N}-]*\p{L}[\p{L}\p{N}-]*\.)+\p{L}{2,}(?![\p{L}\p{N}]))~iu';

    /** Characters a mail client may read as the dot of a host name (full-width and ideographic dots...). */
    private const DOT_LOOKALIKES = ["\u{FF0E}", "\u{3002}", "\u{FF61}", "\u{2024}", "\u{FE52}"];

    private function __construct()
    {
    }

    /**
     * One line, spaces collapsed, 1 to 80 characters.
     */
    public static function title(string $raw): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', self::withoutControlCharacters($raw)));
        if ('' === $title) {
            throw new InvalidArgumentsException('The title is empty.', 'Write a short title: it is also the e-mail subject.', ['title' => 'empty']);
        }
        if (mb_strlen($title) > self::TITLE_MAX_LENGTH) {
            throw new InvalidArgumentsException(
                sprintf('The title is %d characters long, %d at most.', mb_strlen($title), self::TITLE_MAX_LENGTH),
                'Shorten it: it is also the e-mail subject.',
                ['title' => 'too_long']
            );
        }
        self::assertPlain($title, 'title');

        return $title;
    }

    /**
     * Line breaks kept, at most one empty line between two paragraphs, 1 to 3 paragraphs and
     * 1200 characters.
     */
    public static function body(string $raw): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", self::withoutControlCharacters($raw));
        $lines = array_map(static fn (string $line): string => rtrim((string) preg_replace('/[ \t]+/u', ' ', $line)), explode("\n", $text));
        $text = trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
        if ('' === $text) {
            throw new InvalidArgumentsException('The message is empty.', 'Write one to three short paragraphs.', ['message' => 'empty']);
        }
        if (mb_strlen($text) > self::BODY_MAX_LENGTH) {
            throw new InvalidArgumentsException(
                sprintf('The message is %d characters long, %d at most.', mb_strlen($text), self::BODY_MAX_LENGTH),
                'Shorten it: a thank-you reads best in a few lines.',
                ['message' => 'too_long']
            );
        }
        $paragraphs = count(preg_split("/\n\n/", $text) ?: []);
        if ($paragraphs > self::MAX_PARAGRAPHS) {
            throw new InvalidArgumentsException(
                sprintf('The message has %d paragraphs, %d at most.', $paragraphs, self::MAX_PARAGRAPHS),
                'Merge some paragraphs (an empty line separates two of them).',
                ['message' => 'too_many_paragraphs']
            );
        }
        self::assertPlain($text, 'message');

        return $text;
    }

    /**
     * Whether the text reads as holding a web or e-mail address once shown by a mail client:
     * also used for the texts the module adds itself (product names of a cart rule).
     */
    public static function containsAddress(string $text): bool
    {
        // Invisible format characters (zero-width space, soft hyphen, word joiner: \p{Cf}) removed,
        // dot look-alikes read as dots. The text itself keeps them (an emoji sequence needs its
        // zero-width joiners).
        $visible = str_replace(self::DOT_LOOKALIKES, '.', (string) preg_replace('/\p{Cf}/u', '', $text));

        return 1 === preg_match(self::ADDRESS, $visible);
    }

    private static function assertPlain(string $text, string $field): void
    {
        if (1 === preg_match(self::FORBIDDEN_CHARACTERS, $text)) {
            throw new InvalidArgumentsException(
                sprintf('The %s contains < > { }, which are not allowed.', $field),
                'Plain text only: no HTML and no {placeholder}. The customer\'s first name and the cart rule are added by the module.',
                [$field => 'forbidden_characters']
            );
        }
        if (self::containsAddress($text)) {
            throw new InvalidArgumentsException(
                sprintf('The %s contains a web or e-mail address, which is not allowed.', $field),
                'Remove it: the only link of the e-mail is its button (button: shop, account_vouchers, product or contact), built by the module. Words joined by a dot read as an address too: put a space after the dot that ends a sentence.',
                [$field => 'address']
            );
        }
    }

    private static function withoutControlCharacters(string $text): string
    {
        // Keeps \t and \n (\r is normalised by the caller), drops the other control characters.
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
    }
}
