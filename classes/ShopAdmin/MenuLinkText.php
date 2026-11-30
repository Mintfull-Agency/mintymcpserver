<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ShopAdmin;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Support\ScriptUrl;

/**
 * Checks the label and URL of a custom link of the main menu. ps_mainmenu stores them as given
 * (128 characters, tags stripped) and prints the URL in an href, so only absolute http(s)
 * addresses and paths of the shop are taken, never a script URL.
 */
final class MenuLinkText
{
    public const MAX_LENGTH = 128;

    public static function label(string $value, string $field): string
    {
        $value = trim($value);
        if ('' === $value) {
            throw new InvalidArgumentsException(sprintf('%s cannot be empty.', $field), null, [$field => 'empty']);
        }
        if (mb_strlen($value) > self::MAX_LENGTH) {
            throw new InvalidArgumentsException(sprintf('%s cannot exceed %d characters.', $field, self::MAX_LENGTH), null, [$field => 'too long']);
        }
        // Validate::isGenericName: the module would strip tags, refuse them instead.
        if (1 !== preg_match('/^[^<>={}]*$/u', $value)) {
            throw new InvalidArgumentsException(sprintf('%s cannot contain < > = { }.', $field), 'Use plain text.', [$field => 'invalid characters']);
        }

        return $value;
    }

    public static function url(string $value, string $field): string
    {
        $value = trim($value);
        $hint = 'Give an absolute address starting with https:// (or http://), or a path of the shop starting with /, e.g. "/content/4-about-us".';
        if ('' === $value) {
            throw new InvalidArgumentsException(sprintf('%s cannot be empty.', $field), $hint, [$field => 'empty']);
        }
        if (mb_strlen($value) > self::MAX_LENGTH) {
            throw new InvalidArgumentsException(sprintf('%s cannot exceed %d characters.', $field, self::MAX_LENGTH), 'Use a shorter address.', [$field => 'too long']);
        }
        $isPath = str_starts_with($value, '/') && !str_starts_with($value, '//');
        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
        $host = (string) parse_url($value, PHP_URL_HOST);
        if (ScriptUrl::isScriptUrl($value)
            || 1 === preg_match('/[\s"\'<>`\\\\{}]/u', $value)
            || (!$isPath && (!in_array($scheme, ['http', 'https'], true) || '' === $host))
        ) {
            throw new InvalidArgumentsException(sprintf('%s is not a valid link: "%s".', $field, $value), $hint, [$field => 'invalid URL']);
        }

        return $value;
    }
}
