<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Cms;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * Texts of a CMS page or category given by the agent, checked and mapped to their columns.
 */
final class CmsTexts
{
    public const LINK_REWRITE_MAX = 128;

    // input name => [column, max length, forbidden characters (null: none checked), required, plain text]
    private const PAGE = [
        'title' => ['meta_title', 255, '/[<>={}]/', true, false],
        'seo_title' => ['head_seo_title', 255, '/[<>={}]/', false, false],
        'meta_description' => ['meta_description', 512, '/[<>={}]/', false, false],
        'link_rewrite' => ['link_rewrite', self::LINK_REWRITE_MAX, null, true, false],
        'content' => ['content', 0, null, false, false],
    ];
    private const CATEGORY = [
        'name' => ['name', 128, '/[<>;=#{}]/', true, false],
        // CMSCategory::$description is TYPE_STRING: the core strips every tag (pSQL) when it saves it.
        'description' => ['description', 0, null, false, true],
        'meta_title' => ['meta_title', 255, '/[<>={}]/', false, false],
        'meta_description' => ['meta_description', 512, '/[<>={}]/', false, false],
        'link_rewrite' => ['link_rewrite', self::LINK_REWRITE_MAX, null, true, false],
    ];
    // The two rules of Validate::isLinkRewrite(), chosen by PS_ALLOW_ACCENTED_CHARS_URL.
    private const LINK_REWRITE = '/^[_a-zA-Z0-9\-]+$/';
    private const LINK_REWRITE_ACCENTED = '/^[_a-zA-Z0-9\x{0600}-\x{06FF}\pL\pS-]+$/u';

    /**
     * @param array<string, string> $columns value by column
     */
    private function __construct(public readonly array $columns)
    {
    }

    /**
     * @param array<string, mixed> $input
     * @param bool $accentedUrls PS_ALLOW_ACCENTED_CHARS_URL of the shop
     */
    public static function page(array $input, bool $accentedUrls = false): self
    {
        return self::map($input, self::PAGE, $accentedUrls);
    }

    /**
     * @param array<string, mixed> $input
     * @param bool $accentedUrls PS_ALLOW_ACCENTED_CHARS_URL of the shop
     */
    public static function category(array $input, bool $accentedUrls = false): self
    {
        return self::map($input, self::CATEGORY, $accentedUrls);
    }

    public function isEmpty(): bool
    {
        return [] === $this->columns;
    }

    /**
     * Cuts a URL made from a title to the column size, at the last dash that fits when there is one.
     */
    public static function truncateSlug(string $slug, int $max = self::LINK_REWRITE_MAX): string
    {
        if (mb_strlen($slug) <= $max) {
            return $slug;
        }
        $cut = mb_substr($slug, 0, $max);
        $dash = mb_strrpos($cut, '-');
        if (false !== $dash && $dash > 0) {
            $cut = mb_substr($cut, 0, $dash);
        }

        return rtrim($cut, '-');
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, array{string, int, string|null, bool, bool}> $fields
     */
    private static function map(array $input, array $fields, bool $accentedUrls): self
    {
        $columns = [];
        foreach ($input as $name => $value) {
            $name = (string) $name;
            if (!isset($fields[$name])) {
                throw new InvalidArgumentsException(sprintf('Unknown field "%s". Fields: %s.', $name, implode(', ', array_keys($fields))), null, [$name => 'unknown field']);
            }
            if (!is_string($value)) {
                throw new InvalidArgumentsException(sprintf('%s must be a text.', $name), null, [$name => 'must be a text']);
            }
            [$column, $max, $forbidden, $required, $plainText] = $fields[$name];
            $value = trim($value);
            if ($max > 0 && mb_strlen($value) > $max) {
                throw new InvalidArgumentsException(sprintf('%s: %d characters at most.', $name, $max), null, [$name => sprintf('%d characters at most', $max)]);
            }
            if (null !== $forbidden && 1 === preg_match($forbidden, $value)) {
                throw new InvalidArgumentsException(sprintf('%s cannot contain any of %s.', $name, trim($forbidden, '/[]')), null, [$name => 'forbidden characters']);
            }
            if ($plainText && strip_tags($value) !== $value) {
                throw new InvalidArgumentsException(
                    sprintf('%s is plain text: PrestaShop removes every HTML tag from it when it saves it.', $name),
                    'Give the text without HTML tags.',
                    [$name => 'plain text, no HTML tags']
                );
            }
            if ($required && '' === $value) {
                throw new InvalidArgumentsException(sprintf('%s cannot be empty.', $name), null, [$name => 'cannot be empty']);
            }
            if ('link_rewrite' === $column && 1 !== preg_match($accentedUrls ? self::LINK_REWRITE_ACCENTED : self::LINK_REWRITE, $value)) {
                throw new InvalidArgumentsException(
                    $accentedUrls
                        ? 'link_rewrite: letters, digits, dashes and underscores only (no spaces or punctuation), e.g. "delivery-and-returns".'
                        : 'link_rewrite: unaccented letters, digits, dashes and underscores only, e.g. "delivery-and-returns".',
                    null,
                    ['link_rewrite' => 'invalid characters']
                );
            }
            $columns[$column] = $value;
        }

        return new self($columns);
    }
}
