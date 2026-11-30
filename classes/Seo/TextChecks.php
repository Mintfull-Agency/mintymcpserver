<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo;

/**
 * The text checks every SEO audit shares: lengths of titles and descriptions, words of a
 * text once its tags are removed. One place, so two audits never judge a title differently.
 */
final class TextChecks
{
    /** Past this, a search result cuts the title. */
    public const TITLE_MAX = 70;

    /** Under this, the description says little; past the maximum, a search result cuts it. */
    public const DESCRIPTION_MIN = 70;
    public const DESCRIPTION_MAX = 160;

    /** A product or CMS page under this number of words gives search engines little to rank. */
    public const CONTENT_MIN_WORDS = 150;

    /** A category or brand text under this number of words is thin. */
    public const SHORT_TEXT_MIN_WORDS = 50;

    /**
     * Number of words of a text, HTML tags and entities removed.
     */
    public static function words(string $html): int
    {
        if ('' === trim($html)) {
            return 0;
        }
        // Tags are replaced by spaces so that "<p>a</p><p>b</p>" counts two words.
        $text = html_entity_decode(strip_tags((string) preg_replace('/<[^>]*>/', ' $0 ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $tokens = preg_split('/[\s\x{00A0}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);

        return count(array_filter(
            is_array($tokens) ? $tokens : [],
            static fn (string $token): bool => 1 === preg_match('/[\p{L}\p{N}]/u', $token)
        ));
    }

    /**
     * Length in characters, spaces around ignored.
     */
    public static function length(string $text): int
    {
        return mb_strlen(trim($text));
    }

    /**
     * Problems of a meta title.
     *
     * @return list<array{check: string, value: string|int}>
     */
    public static function metaTitle(string $title, bool $duplicate, bool $reportMissing = true): array
    {
        $title = trim($title);
        if ('' === $title) {
            return $reportMissing ? [['check' => 'meta_title_missing', 'value' => '']] : [];
        }
        $issues = [];
        if (self::length($title) > self::TITLE_MAX) {
            $issues[] = ['check' => 'meta_title_too_long', 'value' => $title];
        }
        if ($duplicate) {
            $issues[] = ['check' => 'meta_title_duplicate', 'value' => $title];
        }

        return $issues;
    }

    /**
     * Problems of a meta description.
     *
     * @return list<array{check: string, value: string|int}>
     */
    public static function metaDescription(string $description, bool $duplicate): array
    {
        $description = trim($description);
        if ('' === $description) {
            return [['check' => 'meta_description_missing', 'value' => '']];
        }
        $issues = [];
        $length = self::length($description);
        if ($length < self::DESCRIPTION_MIN) {
            $issues[] = ['check' => 'meta_description_too_short', 'value' => $description];
        } elseif ($length > self::DESCRIPTION_MAX) {
            $issues[] = ['check' => 'meta_description_too_long', 'value' => $description];
        }
        if ($duplicate) {
            $issues[] = ['check' => 'meta_description_duplicate', 'value' => $description];
        }

        return $issues;
    }

    /**
     * Problems of a main text (description, content), judged on its number of words.
     *
     * @return list<array{check: string, value: string|int}>
     */
    public static function bodyText(string $html, int $minWords, string $prefix = 'description'): array
    {
        $words = self::words($html);
        if (0 === $words) {
            return [['check' => $prefix . '_missing', 'value' => '']];
        }
        if ($words < $minWords) {
            return [['check' => $prefix . '_too_short', 'value' => $words]];
        }

        return [];
    }

    /**
     * Advice on the lengths of a title and a description about to be written.
     *
     * @return list<string>
     */
    public static function lengthAdvice(?string $title, ?string $description): array
    {
        $advice = [];
        if (null !== $title && self::length($title) > self::TITLE_MAX) {
            $advice[] = sprintf('The title is %d characters: past %d, a search result cuts it.', self::length($title), self::TITLE_MAX);
        }
        if (null !== $description && '' !== trim($description)) {
            $length = self::length($description);
            if ($length > self::DESCRIPTION_MAX) {
                $advice[] = sprintf('The meta description is %d characters: past %d, a search result cuts it.', $length, self::DESCRIPTION_MAX);
            } elseif ($length < self::DESCRIPTION_MIN) {
                $advice[] = sprintf('The meta description is %d characters: under %d, it says little.', $length, self::DESCRIPTION_MIN);
            }
        }

        return $advice;
    }

    /**
     * Normalized form used to find duplicates: spaces around dropped, case ignored.
     */
    public static function duplicateKey(string $value): string
    {
        return mb_strtolower(trim($value));
    }
}
