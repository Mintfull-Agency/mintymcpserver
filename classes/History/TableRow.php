<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * Pure helpers on one row of a module table, written by SQL and reported through SqlWrites: its
 * key, how the history names it, and what changed. No database here, so every rule is unit tested.
 *
 * A row is [column => value], values being strings or null as they come from the database. A key is
 * [column => value] on the columns of the table's primary key, in the order of that key.
 */
final class TableRow
{
    /** Prefix of ChangeRecord::$objectType for a row: never confused with an ObjectModel class. */
    public const TYPE_PREFIX = 'Table:';

    /** A table name as an extension declares it: without the prefix, in lower case. */
    private const TABLE_NAME = '/^[a-z0-9_]{1,64}\z/';
    private const COLUMN_NAME = '/^[A-Za-z0-9_]{1,64}\z/';

    /** Longest value of one key column: a key is an identifier, not a text. */
    private const MAX_KEY_LENGTH = 191;

    /** Longest object ref the history stores (ChangeStore column). */
    private const MAX_REF_LENGTH = 191;

    /**
     * Dates the database or the module sets on every write, with ObjectDiff::IGNORED_FIELDS: neither
     * compared nor put back. Columns the database updates itself are left out when the row is read.
     */
    private const ROW_DATES = ['created_at', 'updated_at'];

    public static function isTableName(string $table): bool
    {
        return 1 === preg_match(self::TABLE_NAME, $table);
    }

    public static function isColumnName(string $column): bool
    {
        return 1 === preg_match(self::COLUMN_NAME, $column);
    }

    public static function type(string $table): string
    {
        return self::TYPE_PREFIX . $table;
    }

    public static function isRowType(string $objectType): bool
    {
        return str_starts_with($objectType, self::TYPE_PREFIX);
    }

    /**
     * The key as the history keeps it, or null when it is not exactly the primary key of the table:
     * every column of it, no other, each with an integer or a string.
     *
     * @param array<mixed> $key as the extension gave it
     * @param list<string> $primary columns of the primary key, in index order
     *
     * @return array<string, string>|null
     */
    public static function key(array $key, array $primary): ?array
    {
        if ([] === $primary || count($key) !== count($primary)) {
            return null;
        }
        $normalized = [];
        foreach ($primary as $column) {
            $value = $key[$column] ?? null;
            if (is_int($value)) {
                $value = (string) $value;
            }
            if (!is_string($value) || '' === $value || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > self::MAX_KEY_LENGTH) {
                return null;
            }
            $normalized[$column] = $value;
        }

        return $normalized;
    }

    /**
     * ChangeRecord::$objectId: the value of a single integer key column, 0 otherwise.
     *
     * @param array<string, string> $key
     */
    public static function objectId(array $key): int
    {
        if (1 !== count($key)) {
            return 0;
        }
        $value = (string) reset($key);

        return 1 === preg_match('/^[1-9][0-9]{0,9}\z/', $value) && (int) $value <= 2147483647 ? (int) $value : 0;
    }

    /**
     * The part of the object ref after the type: the id for a single integer key, as for an
     * ObjectModel, otherwise every column and value, encoded so that two keys never read the same.
     *
     * @param array<array-key, mixed> $key
     */
    public static function keyText(array $key): string
    {
        $values = array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $key);
        $id = self::objectId($values);
        if ($id > 0) {
            return (string) $id;
        }
        $parts = [];
        foreach ($values as $column => $value) {
            $parts[] = rawurlencode((string) $column) . '=' . rawurlencode($value);
        }

        return implode(';', $parts);
    }

    /**
     * @param array<string, string> $key
     */
    public static function ref(string $table, array $key): string
    {
        return self::fitRef(self::type($table) . ':' . self::keyText($key));
    }

    /**
     * A ref the store can hold: one too long keeps its start and ends with a hash of the whole ref,
     * so that two keys which differ only at the end never share a ref.
     */
    public static function fitRef(string $ref): string
    {
        if (mb_strlen($ref) <= self::MAX_REF_LENGTH) {
            return $ref;
        }

        return mb_substr($ref, 0, self::MAX_REF_LENGTH - 41) . '#' . sha1($ref);
    }

    /**
     * Whether the key shows nothing but numbers ("id_video 12"): any other key may name a person or
     * hold a code, so it is shown only with personal_data.read.
     *
     * @param array<array-key, mixed> $key
     */
    public static function isPlainKey(array $key): bool
    {
        foreach ($key as $value) {
            if (!is_int($value) && !(is_string($value) && 1 === preg_match('/^[0-9]{1,20}\z/', $value))) {
                return false;
            }
        }

        return [] !== $key;
    }

    /**
     * As isPlainKey(), on a label made by label().
     */
    public static function isPlainLabel(string $label): bool
    {
        return 1 === preg_match('/^[A-Za-z0-9_]{1,64} [0-9]{1,20}(, [A-Za-z0-9_]{1,64} [0-9]{1,20})*\z/', $label);
    }

    /**
     * Columns of the key that look like credentials (ObjectDiff::isSecretField()): the history would
     * keep them in its key, so such a table is refused.
     *
     * @param list<string> $primary
     *
     * @return list<string>
     */
    public static function secretKeyColumns(array $primary): array
    {
        return array_values(array_filter($primary, static fn (string $column): bool => ObjectDiff::isSecretField($column)));
    }

    /**
     * Whether every value is valid UTF-8: the history stores JSON, a binary value would come back
     * corrupted.
     *
     * @param array<string, string|null> $row
     */
    public static function isText(array $row): bool
    {
        foreach ($row as $value) {
            if (null !== $value && !mb_check_encoding($value, 'UTF-8')) {
                return false;
            }
        }

        return true;
    }

    /**
     * What the history shows for the row: its key ("id_video 12"), never the values of the row.
     *
     * @param array<string, string> $key
     */
    public static function label(array $key): string
    {
        $parts = [];
        foreach ($key as $column => $value) {
            $parts[] = $column . ' ' . $value;
        }

        return implode(', ', $parts);
    }

    /**
     * The columns compared and put back (ObjectDiff::isTracked()): not the dates (created_at and
     * updated_at too), not the credentials.
     *
     * @param array<string, string|null> $row
     *
     * @return array<string, string|null>
     */
    public static function tracked(array $row): array
    {
        return array_filter($row, static fn (string $column): bool => ObjectDiff::isTracked($column) && !in_array(strtolower($column), self::ROW_DATES, true), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Columns that look like credentials and hold a value: a row with any of them is never kept,
     * so its deletion cannot be undone.
     *
     * @param array<string, string|null> $row
     *
     * @return list<string>
     */
    public static function secrets(array $row): array
    {
        $secrets = [];
        foreach ($row as $column => $value) {
            if (ObjectDiff::isSecretField($column) && null !== $value && '' !== $value && '0' !== $value) {
                $secrets[] = $column;
            }
        }

        return $secrets;
    }

    /**
     * The tracked columns that changed, with both sides.
     *
     * @param array<string, string|null> $before
     * @param array<string, string|null> $after
     *
     * @return array<string, array{before: string|null, after: string|null}>
     */
    public static function diff(array $before, array $after): array
    {
        $before = self::tracked($before);
        $after = self::tracked($after);
        $diff = [];
        foreach (array_keys($before + $after) as $column) {
            $old = $before[$column] ?? null;
            $new = $after[$column] ?? null;
            if ($old !== $new) {
                $diff[$column] = [ObjectDiff::BEFORE => $old, ObjectDiff::AFTER => $new];
            }
        }

        return $diff;
    }

    /**
     * Columns that no longer hold what the change wrote, in the shape of ObjectDiff::conflicts().
     *
     * @param array<string, array{before: string|null, after: string|null}> $diff
     * @param array<string, string|null> $current
     *
     * @return list<array{field: string, id_lang: null, expected: string|null, current: string|null}>
     */
    public static function conflicts(array $diff, array $current): array
    {
        $conflicts = [];
        foreach ($diff as $column => $sides) {
            $now = $current[$column] ?? null;
            if ($now !== $sides[ObjectDiff::AFTER]) {
                $conflicts[] = ['field' => $column, 'id_lang' => null, 'expected' => $sides[ObjectDiff::AFTER], 'current' => $now];
            }
        }

        return $conflicts;
    }

    /**
     * @param array<string, string|null> $row
     */
    public static function fingerprint(array $row): string
    {
        $row = self::tracked($row);
        ksort($row);

        return hash('sha256', (string) json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * The customer whose data the row holds ("Customer:N", from its id_customer column), '' otherwise:
     * the history of a customer's rows is erased with the customer (GDPR).
     *
     * @param array<string, string|null> $row
     */
    public static function owner(array $row): string
    {
        $idCustomer = (int) ($row['id_customer'] ?? 0);

        return $idCustomer > 0 ? 'Customer:' . $idCustomer : '';
    }

    /**
     * The shop of the row (its id_shop column), null when it has none or holds 0 (every shop).
     *
     * @param array<string, string|null> $row
     */
    public static function shop(array $row): ?int
    {
        $idShop = (int) ($row['id_shop'] ?? 0);

        return $idShop > 0 ? $idShop : null;
    }

    /**
     * Values read back from a stored payload: strings or null, anything else dropped.
     *
     * @return array<string, string|null>
     */
    public static function values(mixed $row): array
    {
        $values = [];
        foreach (is_array($row) ? $row : [] as $column => $value) {
            if (is_string($column) && (null === $value || is_scalar($value))) {
                $values[$column] = null === $value ? null : (string) $value;
            }
        }

        return $values;
    }
}
