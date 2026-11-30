<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * Texts of a product category given by the agent, in one language, checked and mapped to their
 * columns. Lengths and characters follow the core's category definition (Category::$definition:
 * isCatalogName, isGenericName). The URL and the HTML depend on shop settings: CategoryTextWriter
 * checks them.
 */
final class CategoryTexts
{
    // input name => [column, max length, forbidden characters (null: none checked), required]
    private const FIELDS = [
        'name' => ['name', 128, '/[<>{}]/', true],
        'description' => ['description', 0, null, false],
        'additional_description' => ['additional_description', 0, null, false],
        'meta_title' => ['meta_title', 255, '/[<>{}]/', false],
        'meta_description' => ['meta_description', 512, '/[<>{}]/', false],
        'link_rewrite' => ['link_rewrite', 128, null, true],
    ];
    public const HTML_COLUMNS = ['description', 'additional_description'];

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
     * Required fields absent from the columns: what a language without any texts row yet needs
     * (the core then saves every column of that language, and refuses an empty name or URL).
     *
     * @param array<string, string> $columns value by column
     *
     * @return list<string> field names
     */
    public static function missingForNewRow(array $columns): array
    {
        $missing = [];
        foreach (self::FIELDS as $name => [$column, , , $required]) {
            if ($required && '' === ($columns[$column] ?? '')) {
                $missing[] = $name;
            }
        }

        return $missing;
    }
}
