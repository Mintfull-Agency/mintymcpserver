<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * Reads the snapshot of a deleted object, as PrestaShopObjects::snapshot() builds it and the
 * history stores it (DELETE_UNDOABLE payload):
 *
 *   shops          list<int>  shops it belonged to ([] when its class is not per shop)
 *   lang_per_shop  bool       its texts differ by shop (CMS, CMS category, SEO page)
 *   states         [id_shop => ObjectDiff state] (key 0 when the class has nothing per shop)
 *   date_add       string|null
 *   rows           [table => list<row>] rows deleted with it and recreated (DeletionPolicy::LINKED_ROWS)
 *   link_blocks    list<{id, content}> footer link blocks that listed it (CMS page)
 *   not_restored   list<string> DeletionPolicy::NOT_RESTORED_*
 *
 * Pure functions: the stored payload comes back from JSON, so every value is checked.
 */
final class DeletionSnapshot
{
    /**
     * @param array<string, mixed> $snapshot
     *
     * @return array<int, array{fields: array<string, string|null>, lang: array<string, array<int, string|null>>}>
     */
    public static function states(array $snapshot): array
    {
        $states = [];
        foreach (is_array($snapshot['states'] ?? null) ? $snapshot['states'] : [] as $idShop => $state) {
            if (!is_array($state)) {
                continue;
            }
            $clean = ['fields' => [], 'lang' => []];
            foreach (is_array($state['fields'] ?? null) ? $state['fields'] : [] as $name => $value) {
                $clean['fields'][(string) $name] = self::text($value);
            }
            foreach (is_array($state['lang'] ?? null) ? $state['lang'] : [] as $name => $values) {
                foreach (is_array($values) ? $values : [] as $idLang => $value) {
                    $clean['lang'][(string) $name][(int) $idLang] = self::text($value);
                }
            }
            $states[(int) $idShop] = $clean;
        }

        return $states;
    }

    /**
     * @param array<string, mixed> $snapshot
     *
     * @return list<int>
     */
    public static function shops(array $snapshot): array
    {
        $shops = array_map('intval', array_filter(is_array($snapshot['shops'] ?? null) ? $snapshot['shops'] : [], 'is_numeric'));
        sort($shops);

        return array_values(array_unique($shops));
    }

    /**
     * The shop whose values the object is recreated with: the shop of the change when it had one.
     *
     * @param array<string, mixed> $snapshot
     */
    public static function baseShop(array $snapshot, int $idShop): int
    {
        $states = self::states($snapshot);
        if (isset($states[$idShop])) {
            return $idShop;
        }
        $first = array_key_first($states);

        return null === $first ? 0 : $first;
    }

    /**
     * State shown in the preview: the values of the shop of the change.
     *
     * @param array<string, mixed> $snapshot
     *
     * @return array{fields: array<string, string|null>, lang: array<string, array<int, string|null>>}
     */
    public static function stateFor(array $snapshot, int $idShop): array
    {
        return self::states($snapshot)[self::baseShop($snapshot, $idShop)] ?? ['fields' => [], 'lang' => []];
    }

    /**
     * @param array<string, mixed> $snapshot
     *
     * @return list<string>
     */
    public static function notRestored(array $snapshot): array
    {
        return array_values(array_map('strval', array_filter(is_array($snapshot['not_restored'] ?? null) ? $snapshot['not_restored'] : [], 'is_string')));
    }

    /**
     * Object updated then deleted by the same call: the undo must give back the state before the
     * call, not the state just before the delete. $before is the state of $idShop at its first
     * write; it also holds for the other shops for the columns they share (fields not per shop, and
     * texts when they are not per shop).
     *
     * @param array<string, mixed> $snapshot
     * @param array{fields: array<string, string|null>, lang: array<string, array<int, string|null>>} $before
     * @param array<string, array<string, mixed>> $definition ObjectModel::$definition['fields']
     *
     * @return array<string, mixed>
     */
    public static function withStateBefore(array $snapshot, int $idShop, array $before, array $definition): array
    {
        $states = self::states($snapshot);
        $langPerShop = !empty($snapshot['lang_per_shop']);
        foreach ($states as $shop => $state) {
            if ($shop === $idShop || 0 === $shop) {
                $states[$shop] = $before;
                continue;
            }
            foreach ($before['fields'] as $name => $value) {
                if (empty($definition[$name]['shop'])) {
                    $state['fields'][$name] = $value;
                }
            }
            if (!$langPerShop) {
                $state['lang'] = $before['lang'];
            }
            $states[$shop] = $state;
        }
        $snapshot['states'] = $states;

        return $snapshot;
    }

    /**
     * Writes a whole state into an object (the caller saves it).
     *
     * @param array{fields: array<string, string|null>, lang: array<string, array<int, string|null>>} $state
     * @param array<string, mixed> $definitionFields ObjectModel::$definition['fields'] ([]: no filter, for tests)
     */
    public static function applyState(object $object, array $state, array $definitionFields = []): void
    {
        // Only the fields the class declares: a stored state never sets an internal property
        // (id, force_id, id_shop_list...), whatever it holds.
        $allowed = static fn (string|int $name): bool => [] === $definitionFields || array_key_exists((string) $name, $definitionFields);
        foreach ($state['fields'] as $name => $value) {
            if ($allowed($name) && property_exists($object, $name)) {
                $object->{$name} = $value;
            }
        }
        foreach ($state['lang'] as $name => $values) {
            if ($allowed($name) && property_exists($object, $name)) {
                $object->{$name} = $values;
            }
        }
    }

    private static function text(mixed $value): ?string
    {
        return null === $value ? null : (is_scalar($value) ? (string) $value : null);
    }
}
