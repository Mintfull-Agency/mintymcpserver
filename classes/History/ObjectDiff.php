<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * Pure helpers on the state of an ObjectModel: read it, compare two states, check that nothing
 * moved since a change, and put values back. No database here, so every rule is unit tested.
 *
 * A state is ['fields' => [name => value], 'lang' => [name => [id_lang => value]]], values being
 * strings or null as they come from the database.
 */
final class ObjectDiff
{
    /**
     * Never kept in the history, even when they change: secrets and bookkeeping dates.
     */
    public const IGNORED_FIELDS = [
        'date_upd',
        'date_add',
        'passwd',
        'secure_key',
        'reset_password_token',
        'reset_password_validity',
        'last_passwd_gen',
        // Credentials of core and module objects (customer threads, webservice keys, downloads).
        'token',
        'key',
        'password',
        'secret',
        'api_key',
        'download_hash',
    ];

    /**
     * Rewritten by PrestaShop for many objects at once (nested set of categories, search index,
     * caches): not the merchant's work, so they neither count as a change nor block an undo.
     */
    /** Field names that hold credentials in core and module classes (access_token, client_secret...). */
    private const SECRET_FIELD = '/(^|_)(token|secret|passwd|password|pwd|api_?key|hmac|salt|key|hash)$/i';

    public const DERIVED_FIELDS = [
        'nleft',
        'nright',
        'level_depth',
        'indexed',
        'cache_default_attribute',
        'cache_is_pack',
        'cache_has_attachments',
    ];

    public const BEFORE = 'before';
    public const AFTER = 'after';

    /**
     * @param array<string, array<string, mixed>> $fields ObjectModel::$definition['fields']
     *
     * @return array{fields: array<string, string|null>, lang: array<string, array<int, string|null>>}
     */
    public static function read(object $object, array $fields): array
    {
        $state = ['fields' => [], 'lang' => []];
        foreach ($fields as $name => $field) {
            if (!self::isTracked((string) $name) || !property_exists($object, $name)) {
                continue;
            }
            $value = $object->{$name};
            if (!empty($field['lang'])) {
                $values = [];
                foreach (is_array($value) ? $value : [] as $idLang => $text) {
                    $values[(int) $idLang] = self::normalize($text);
                }
                $state['lang'][$name] = $values;
                continue;
            }
            if (is_array($value) || is_object($value)) {
                continue;
            }
            $state['fields'][$name] = self::normalize($value);
        }

        return $state;
    }

    /**
     * Whether a field (or a column of a module table) is compared and put back: not a secret, a
     * bookkeeping date or a value PrestaShop derives itself.
     */
    public static function isTracked(string $name): bool
    {
        return !in_array($name, self::IGNORED_FIELDS, true) && !in_array($name, self::DERIVED_FIELDS, true) && !self::isSecretField($name);
    }

    /**
     * Whether the name of a field or a column says it holds a credential (token, password, key...).
     */
    public static function isSecretField(string $name): bool
    {
        return 1 === preg_match(self::SECRET_FIELD, $name);
    }

    /**
     * Only what changed, with both sides: what a revert writes back and what it checks first.
     *
     * @param array{fields: array<string, string|null>, lang: array<string, array<int, string|null>>} $before
     * @param array{fields: array<string, string|null>, lang: array<string, array<int, string|null>>} $after
     *
     * @return array{fields: array<string, array{before: string|null, after: string|null}>, lang: array<string, array<int, array{before: string|null, after: string|null}>>}
     */
    public static function diff(array $before, array $after): array
    {
        $diff = ['fields' => [], 'lang' => []];
        foreach ($after['fields'] as $name => $value) {
            $old = $before['fields'][$name] ?? null;
            if ($old !== $value) {
                $diff['fields'][$name] = [self::BEFORE => $old, self::AFTER => $value];
            }
        }
        foreach ($after['lang'] as $name => $values) {
            foreach ($values as $idLang => $value) {
                $old = $before['lang'][$name][$idLang] ?? null;
                if ($old !== $value) {
                    $diff['lang'][$name][$idLang] = [self::BEFORE => $old, self::AFTER => $value];
                }
            }
        }

        return $diff;
    }

    /**
     * @param array{fields: array<string, mixed>, lang: array<string, array<int, mixed>>} $diff
     */
    public static function isEmpty(array $diff): bool
    {
        return [] === $diff['fields'] && [] === $diff['lang'];
    }

    /**
     * Fields that no longer hold what the change wrote: someone (back office, another change, an
     * order for stock) changed them since. Overwriting them silently would lose that work.
     *
     * @param array{fields: array<string, array{before: string|null, after: string|null}>, lang: array<string, array<int, array{before: string|null, after: string|null}>>} $diff
     * @param array{fields: array<string, string|null>, lang: array<string, array<int, string|null>>} $current
     *
     * @return list<array{field: string, id_lang: int|null, expected: string|null, current: string|null}>
     */
    public static function conflicts(array $diff, array $current): array
    {
        $conflicts = [];
        foreach ($diff['fields'] as $name => $sides) {
            $now = $current['fields'][$name] ?? null;
            if ($now !== $sides[self::AFTER]) {
                $conflicts[] = ['field' => $name, 'id_lang' => null, 'expected' => $sides[self::AFTER], 'current' => $now];
            }
        }
        foreach ($diff['lang'] as $name => $values) {
            foreach ($values as $idLang => $sides) {
                $now = $current['lang'][$name][$idLang] ?? null;
                if ($now !== $sides[self::AFTER]) {
                    $conflicts[] = ['field' => $name, 'id_lang' => (int) $idLang, 'expected' => $sides[self::AFTER], 'current' => $now];
                }
            }
        }

        return $conflicts;
    }

    /**
     * Writes one side of the diff into the object (the caller saves it).
     *
     * @param array{fields: array<string, array{before: string|null, after: string|null}>, lang: array<string, array<int, array{before: string|null, after: string|null}>>} $diff
     */
    public static function apply(object $object, array $diff, string $side = self::BEFORE): void
    {
        foreach ($diff['fields'] as $name => $sides) {
            if (property_exists($object, $name)) {
                $object->{$name} = $sides[$side];
            }
        }
        foreach ($diff['lang'] as $name => $values) {
            if (!property_exists($object, $name)) {
                continue;
            }
            $current = is_array($object->{$name}) ? $object->{$name} : [];
            foreach ($values as $idLang => $sides) {
                $current[(int) $idLang] = $sides[$side];
            }
            $object->{$name} = $current;
        }
    }

    /**
     * Fingerprint of a whole state: a created object is removed by a revert only if it still is
     * exactly what the change created.
     *
     * @param array{fields: array<string, string|null>, lang: array<string, array<int, string|null>>} $state
     */
    public static function fingerprint(array $state): string
    {
        ksort($state['fields']);
        ksort($state['lang']);
        foreach ($state['lang'] as &$values) {
            ksort($values);
        }
        unset($values);

        return hash('sha256', (string) json_encode($state, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * ObjectModel::setFieldsToUpdate() argument for a diff: the save writes only these fields
     * (and only these languages), so the other fields and shops keep their current values.
     *
     * @param array{fields: array<string, mixed>, lang: array<string, array<int, mixed>>} $diff
     *
     * @return array<string, bool|array<int, bool>>
     */
    public static function fieldsToUpdate(array $diff): array
    {
        $fields = [];
        foreach (array_keys($diff['fields']) as $name) {
            $fields[(string) $name] = true;
        }
        foreach ($diff['lang'] as $name => $values) {
            foreach (array_keys($values) as $idLang) {
                $fields[(string) $name][(int) $idLang] = true;
            }
        }

        return $fields;
    }

    /**
     * Names of the fields a diff touches, languages merged: what the history shows.
     *
     * @param array{fields: array<string, mixed>, lang: array<string, array<int, mixed>>} $diff
     *
     * @return list<string>
     */
    public static function fieldNames(array $diff): array
    {
        return array_values(array_unique(array_merge(array_map('strval', array_keys($diff['fields'])), array_map('strval', array_keys($diff['lang'])))));
    }

    private static function normalize(mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_float($value)) {
            // Same text as the database column gives back on the next load (no 1.0E+20, no locale).
            return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
        }

        return is_scalar($value) ? (string) $value : null;
    }
}
