<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * Texts of a product given by the agent, in one language, checked and mapped to their columns.
 * Lengths and characters follow the core's product definition; the short description's
 * limit (a shop setting, counted without the HTML) is left to the core's validation.
 */
final class ProductTexts
{
    // input name => [column, max length, forbidden characters (null: none checked), required]
    private const FIELDS = [
        'name' => ['name', 128, '/[<>;=#{}]/', true],
        'summary' => ['description_short', 0, null, false],
        'description' => ['description', 0, null, false],
        // 128 as the product_lang column and ProductSettings::MAX_META_TITLE_LENGTH, not the 255 of the legacy Product definition.
        'meta_title' => ['meta_title', 128, '/[<>={}]/', false],
        'meta_description' => ['meta_description', 512, '/[<>={}]/', false],
        'link_rewrite' => ['link_rewrite', 128, null, true],
    ];
    private const LINK_REWRITE = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /**
     * @param array<string, string> $columns value by column
     */
    private function __construct(public readonly array $columns)
    {
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function fromArray(array $input): self
    {
        $columns = [];
        foreach ($input as $name => $value) {
            if (!isset(self::FIELDS[$name])) {
                throw new InvalidArgumentsException(sprintf('Unknown field "%s". Fields: %s.', $name, implode(', ', array_keys(self::FIELDS))));
            }
            if (!is_string($value)) {
                throw new InvalidArgumentsException(sprintf('%s must be a text.', $name));
            }
            [$column, $max, $forbidden, $required] = self::FIELDS[$name];
            $value = trim($value);
            if ($max > 0 && mb_strlen($value) > $max) {
                throw new InvalidArgumentsException(sprintf('%s: %d characters at most.', $name, $max));
            }
            if (null !== $forbidden && 1 === preg_match($forbidden, $value)) {
                throw new InvalidArgumentsException(sprintf('%s cannot contain any of %s.', $name, trim($forbidden, '/[]')));
            }
            if ($required && '' === $value) {
                throw new InvalidArgumentsException(sprintf('%s cannot be empty.', $name));
            }
            if ('link_rewrite' === $column && 1 !== preg_match(self::LINK_REWRITE, $value)) {
                throw new InvalidArgumentsException('link_rewrite: lowercase letters, digits and dashes only, e.g. "cleansing-balm-125-ml".');
            }
            $columns[$column] = $value;
        }

        return new self($columns);
    }

    public function isEmpty(): bool
    {
        return [] === $this->columns;
    }

    /**
     * Input name of a column, to report texts with the names the agent uses.
     */
    public static function fieldName(string $column): string
    {
        foreach (self::FIELDS as $name => [$fieldColumn]) {
            if ($fieldColumn === $column) {
                return $name;
            }
        }

        return $column;
    }

    /**
     * @return list<string>
     */
    public static function columnNames(): array
    {
        return array_column(self::FIELDS, 0);
    }

    /**
     * Length of a summary as the core counts it against PS_PRODUCT_SHORT_DESC_LIMIT
     * (Product::validateField): the text without its tags and line breaks.
     */
    public static function summaryLength(string $html): int
    {
        return mb_strlen(str_replace(["\n", "\r"], '', strip_tags($html)));
    }

    /**
     * The shop's summary limit, 800 when unset as in the core.
     *
     * @throws InvalidArgumentsException when the visible text is longer
     */
    public static function assertSummaryLength(string $html, int $limit): void
    {
        $limit = $limit > 0 ? $limit : 800;
        $length = self::summaryLength($html);
        if ($length > $limit) {
            throw new InvalidArgumentsException(
                sprintf('summary: %d characters of text, the shop allows %d (tags not counted).', $length, $limit),
                'Shorten the summary, or raise "Short description max size" in Shop Parameters > Product Settings.',
                ['summary' => 'too long']
            );
        }
    }
}
