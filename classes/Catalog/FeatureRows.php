<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * Feature values to write, one row per product and feature, as the agent sends them.
 *
 * A row gives either "value" (one shared predefined value; exactly "" removes the feature from
 * the product) or "values" (the exact list of values the product must hold for that feature,
 * [] removes it): the long form is what undo_rows use, as a product may hold several values,
 * and custom values (specific to the product, with a text per language).
 */
final class FeatureRows
{
    public const MAX_ROWS = 500;
    public const MAX_VALUE_LENGTH = 255;
    // What PrestaShop refuses in a feature name or value (Validate::isGenericName).
    private const FORBIDDEN = '/[<>={}]/';

    /**
     * @param list<array{by: string, key: string, feature: string, values: list<array{value: string, custom: bool, translations: array<string, string>}>}> $rows
     */
    private function __construct(public readonly array $rows)
    {
    }

    /**
     * @param list<mixed> $rows each {product_id | reference | ean13, feature, value | values}
     *
     * @throws InvalidArgumentsException naming the first wrong row
     */
    public static function fromArray(array $rows): self
    {
        if ([] === $rows) {
            throw new InvalidArgumentsException('No row given.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new InvalidArgumentsException(sprintf('%d rows: at most %d per call, send the rest in another call.', count($rows), self::MAX_ROWS));
        }
        $clean = [];
        foreach (array_values($rows) as $index => $row) {
            $clean[] = self::row($row, $index + 1);
        }

        return new self($clean);
    }

    /**
     * The values of a row as one text, " | " between several, "" for none.
     *
     * @param list<array{value: string, custom: bool, translations: array<string, string>}> $values
     */
    public static function display(array $values): string
    {
        return implode(' | ', array_map(static fn (array $value): string => $value['value'] . ($value['custom'] ? ' (custom)' : ''), $values));
    }

    /**
     * Same values, whatever their order: a row that would not change anything.
     *
     * @param list<array{value: string, custom: bool, translations: array<string, string>}> $left
     * @param list<array{value: string, custom: bool, translations: array<string, string>}> $right
     */
    public static function sameValues(array $left, array $right): bool
    {
        $key = static function (array $values): array {
            $keys = array_map(static fn (array $value): string => ($value['custom'] ? 'c:' : 'p:') . $value['value'], $values);
            sort($keys);

            return $keys;
        };

        return $key($left) === $key($right);
    }

    /**
     * @return array{by: string, key: string, feature: string, values: list<array{value: string, custom: bool, translations: array<string, string>}>}
     */
    private static function row(mixed $row, int $number): array
    {
        if (!is_array($row)) {
            throw new InvalidArgumentsException(sprintf('Row %d: an object is expected.', $number));
        }
        $keys = array_filter(
            ['product_id' => $row['product_id'] ?? null, 'reference' => $row['reference'] ?? null, 'ean13' => $row['ean13'] ?? null],
            static fn (mixed $value): bool => is_scalar($value) && '' !== trim((string) $value)
        );
        if (1 !== count($keys)) {
            throw new InvalidArgumentsException(sprintf('Row %d: give exactly one of product_id, reference or ean13.', $number));
        }
        $by = (string) array_key_first($keys);
        $key = trim((string) $keys[$by]);
        if ('product_id' === $by && (!ctype_digit($key) || 0 === (int) $key)) {
            throw new InvalidArgumentsException(sprintf('Row %d: product_id must be a positive id.', $number));
        }
        if ('ean13' === $by && 1 !== preg_match('/^\d{8,13}$/', $key)) {
            throw new InvalidArgumentsException(sprintf('Row %d: ean13 must be 8 to 13 digits.', $number));
        }
        $feature = is_scalar($row['feature'] ?? null) ? trim((string) $row['feature']) : '';
        if ('' === $feature || mb_strlen($feature) > 128 || 1 === preg_match(self::FORBIDDEN, $feature)) {
            throw new InvalidArgumentsException(sprintf('Row %d: a feature name of 1 to 128 characters, without < > = { }, is expected.', $number));
        }

        $hasValue = array_key_exists('value', $row);
        $hasValues = array_key_exists('values', $row);
        if ($hasValue === $hasValues) {
            throw new InvalidArgumentsException(sprintf('Row %d: give either "value" (a text, "" removes the feature from the product) or "values" (a list).', $number));
        }

        return ['by' => $by, 'key' => $key, 'feature' => $feature, 'values' => $hasValue ? self::single($row['value'], $number) : self::list($row['values'], $number)];
    }

    /**
     * @return list<array{value: string, custom: bool, translations: array<string, string>}>
     */
    private static function single(mixed $value, int $number): array
    {
        // Only an explicit "" removes: a null or blank value is a mistake (an empty cell), not a removal.
        if ('' === $value) {
            return [];
        }
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new InvalidArgumentsException(sprintf('Row %d: the value must be a text ("" removes the feature from the product).', $number));
        }

        return [['value' => self::text((string) $value, $number), 'custom' => false, 'translations' => []]];
    }

    /**
     * @return list<array{value: string, custom: bool, translations: array<string, string>}>
     */
    private static function list(mixed $values, int $number): array
    {
        if (!is_array($values) || !array_is_list($values)) {
            throw new InvalidArgumentsException(sprintf('Row %d: values must be a list of {"value": text, "custom": true|false} ([] removes the feature).', $number));
        }
        $clean = [];
        foreach ($values as $entry) {
            if (!is_array($entry) || !is_string($entry['value'] ?? null)) {
                throw new InvalidArgumentsException(sprintf('Row %d: each entry of values is {"value": text, "custom": true|false, "translations": {"en": text}}.', $number));
            }
            $custom = $entry['custom'] ?? false;
            if (!is_bool($custom)) {
                throw new InvalidArgumentsException(sprintf('Row %d: custom takes true or false.', $number));
            }
            $translations = $entry['translations'] ?? [];
            if (!is_array($translations) || (!$custom && [] !== $translations)) {
                throw new InvalidArgumentsException(sprintf('Row %d: translations is an object keyed by language ISO code, for custom values only.', $number));
            }
            $texts = [];
            foreach ($translations as $iso => $text) {
                if (!is_string($iso) || !is_string($text)) {
                    throw new InvalidArgumentsException(sprintf('Row %d: translations is an object keyed by language ISO code, e.g. {"en": "Dry"}.', $number));
                }
                $texts[$iso] = self::text($text, $number);
            }
            $clean[] = ['value' => self::text($entry['value'], $number), 'custom' => $custom, 'translations' => $texts];
        }

        return $clean;
    }

    private static function text(string $value, int $number): string
    {
        $value = trim($value);
        if ('' === $value) {
            throw new InvalidArgumentsException(sprintf('Row %d: a blank value is refused; send exactly "" to remove the feature from the product.', $number));
        }
        if (mb_strlen($value) > self::MAX_VALUE_LENGTH || 1 === preg_match(self::FORBIDDEN, $value)) {
            throw new InvalidArgumentsException(sprintf('Row %d: the value is limited to %d characters, without < > = { }.', $number, self::MAX_VALUE_LENGTH));
        }

        return $value;
    }
}
