<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Shipping;

/**
 * The settings of a carrier as the carrier tools read, compare and write them, on one shop.
 *
 * Keys compared (SETTINGS): what the back-office carrier page edits. The delay is the text of
 * that shop per language, the tax rules group the one of that shop; the ranges are the shipping
 * grid of the billing in use, as the core stores it for every shop (delivery rows without a shop
 * or a shop group). Not compared: id_carrier, id_reference and shops, which only say which
 * version of the carrier the state was read from.
 *
 * The same shape is kept in the change history (ChangeOperation::CARRIER), so normalize() must
 * read back what json_decode() gives.
 */
final class CarrierState
{
    public const BILLING_WEIGHT = 'weight';
    public const BILLING_PRICE = 'price';
    public const BILLINGS = [self::BILLING_WEIGHT, self::BILLING_PRICE];

    public const OUT_OF_RANGE_HIGHEST = 'highest_range';
    public const OUT_OF_RANGE_DISABLED = 'disabled';
    public const OUT_OF_RANGES = [self::OUT_OF_RANGE_HIGHEST, self::OUT_OF_RANGE_DISABLED];

    /** Every setting compared, in the order the answers list them. */
    public const SETTINGS = [
        'name', 'delay', 'url', 'active', 'is_free', 'shipping_handling', 'id_tax_rules_group', 'billing', 'out_of_range',
        'max_width', 'max_height', 'max_depth', 'max_weight', 'grade', 'zones', 'groups', 'ranges',
    ];

    /** Columns of the carrier table, the same for every shop. */
    public const CARRIER_FIELDS = [
        'name', 'url', 'active', 'is_free', 'shipping_handling', 'billing', 'out_of_range',
        'max_width', 'max_height', 'max_depth', 'max_weight', 'grade',
    ];

    /** Settings stored per shop: changing them on one shop leaves the other shops as they are. */
    public const PER_SHOP = ['delay', 'id_tax_rules_group'];

    private const PRECISION = 6;

    /**
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     */
    public static function normalize(array $raw): array
    {
        $delay = [];
        foreach (is_array($raw['delay'] ?? null) ? $raw['delay'] : [] as $idLang => $text) {
            if ((int) $idLang > 0) {
                $delay[(int) $idLang] = is_scalar($text) ? (string) $text : '';
            }
        }
        ksort($delay);
        $billing = (string) ($raw['billing'] ?? self::BILLING_WEIGHT);
        $outOfRange = (string) ($raw['out_of_range'] ?? self::OUT_OF_RANGE_HIGHEST);

        return [
            'id_carrier' => (int) ($raw['id_carrier'] ?? 0),
            'id_reference' => (int) ($raw['id_reference'] ?? 0),
            'shops' => self::ids($raw['shops'] ?? []),
            'name' => (string) ($raw['name'] ?? ''),
            'delay' => $delay,
            'url' => (string) ($raw['url'] ?? ''),
            'active' => (bool) ($raw['active'] ?? false),
            'is_free' => (bool) ($raw['is_free'] ?? false),
            'shipping_handling' => (bool) ($raw['shipping_handling'] ?? false),
            'id_tax_rules_group' => (int) ($raw['id_tax_rules_group'] ?? 0),
            'billing' => in_array($billing, self::BILLINGS, true) ? $billing : self::BILLING_WEIGHT,
            'out_of_range' => in_array($outOfRange, self::OUT_OF_RANGES, true) ? $outOfRange : self::OUT_OF_RANGE_HIGHEST,
            'max_width' => (int) ($raw['max_width'] ?? 0),
            'max_height' => (int) ($raw['max_height'] ?? 0),
            'max_depth' => (int) ($raw['max_depth'] ?? 0),
            'max_weight' => self::number($raw['max_weight'] ?? 0),
            'grade' => (int) ($raw['grade'] ?? 0),
            'zones' => self::ids($raw['zones'] ?? []),
            'groups' => self::ids($raw['groups'] ?? []),
            'ranges' => self::ranges($raw['ranges'] ?? []),
        ];
    }

    /**
     * The settings that differ, in the order of SETTINGS.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return list<string>
     */
    public static function changedKeys(array $before, array $after): array
    {
        $before = self::normalize($before);
        $after = self::normalize($after);
        $changed = [];
        foreach (self::SETTINGS as $key) {
            if ($before[$key] !== $after[$key]) {
                $changed[] = $key;
            }
        }

        return $changed;
    }

    /**
     * @param array<string, mixed> $left
     * @param array<string, mixed> $right
     */
    public static function equals(array $left, array $right): bool
    {
        return [] === self::changedKeys($left, $right);
    }

    /**
     * The state $current with the settings of $changes applied (normalized). A delay given for some
     * languages only keeps the text of the others.
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $changes setting => new value, SETTINGS keys only
     *
     * @return array<string, mixed>
     */
    public static function with(array $current, array $changes): array
    {
        $target = self::normalize($current);
        foreach ($changes as $key => $value) {
            if (!in_array($key, self::SETTINGS, true)) {
                throw new \InvalidArgumentException(sprintf('Unknown carrier setting "%s".', $key));
            }
            if ('delay' === $key && is_array($value)) {
                $value += $target['delay'];
            }
            $target[$key] = $value;
        }

        return self::normalize($target);
    }

    /**
     * Only the settings listed, for the before / after of an answer or of the history.
     *
     * @param array<string, mixed> $state
     * @param list<string> $keys
     *
     * @return array<string, mixed>
     */
    public static function only(array $state, array $keys): array
    {
        $state = self::normalize($state);

        return array_intersect_key($state, array_flip($keys));
    }

    /**
     * One setting as one line of text, for the previews of the history (the back office shows scalars).
     */
    public static function display(string $key, mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }
        if ('ranges' === $key) {
            $lines = [];
            foreach (self::ranges($value) as $range) {
                $prices = [];
                foreach ($range['prices'] as $idZone => $price) {
                    $prices[] = 'zone ' . $idZone . ' = ' . self::text($price);
                }
                $lines[] = self::text($range['from']) . '-' . self::text($range['to']) . ': ' . implode(', ', $prices);
            }

            return [] === $lines ? '(none)' : implode(' | ', $lines);
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $index => $item) {
                $parts[] = ('delay' === $key ? 'lang ' . $index . ': ' : '') . (is_scalar($item) ? (string) $item : '');
            }

            return implode(', ', $parts);
        }

        return is_scalar($value) ? (is_float($value) ? self::text($value) : (string) $value) : null;
    }

    /**
     * @return list<array{from: float, to: float, prices: array<int, float>}>
     */
    public static function ranges(mixed $raw): array
    {
        $ranges = [];
        foreach (is_array($raw) ? $raw : [] as $range) {
            if (!is_array($range)) {
                continue;
            }
            $prices = [];
            foreach (is_array($range['prices'] ?? null) ? $range['prices'] : [] as $idZone => $price) {
                if ((int) $idZone > 0) {
                    $prices[(int) $idZone] = self::number($price);
                }
            }
            ksort($prices);
            $ranges[] = ['from' => self::number($range['from'] ?? 0), 'to' => self::number($range['to'] ?? 0), 'prices' => $prices];
        }
        usort($ranges, static fn (array $a, array $b): int => [$a['from'], $a['to']] <=> [$b['from'], $b['to']]);

        return $ranges;
    }

    /**
     * Settings for an answer: an empty set stays a JSON object ({}), as a set with keys.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>|\stdClass
     */
    public static function jsonObject(array $fields): array|\stdClass
    {
        return [] === $fields ? new \stdClass() : $fields;
    }

    public static function number(mixed $value): float
    {
        return round(is_numeric($value) ? (float) $value : 0.0, self::PRECISION);
    }

    private static function text(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, self::PRECISION, '.', ''), '0'), '.');

        return '' === $text || '-0' === $text ? '0' : $text;
    }

    /**
     * @return list<int>
     */
    private static function ids(mixed $raw): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', is_array($raw) ? array_values(array_filter($raw, 'is_numeric')) : []),
            static fn (int $id): bool => $id > 0
        )));
        sort($ids);

        return $ids;
    }
}
