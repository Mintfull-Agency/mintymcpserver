<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Shipping;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * The shipping grid of a carrier: ranges of weight or of order amount, and the cost of each range
 * in each zone the carrier serves, as the "Shipping locations and costs" step of the carrier page.
 *
 * A range covers "from" (included) to "to" (excluded), as Carrier::getDeliveryPriceByWeight() and
 * getDeliveryPriceByPrice() read it. Costs are tax excluded, in the default currency of the shop.
 */
final class RangeGrid
{
    public const MAX_RANGES = 100;
    private const MAX_VALUE = 1_000_000_000;

    /**
     * Reads the "ranges" argument: a list of {from, to, prices: [{id_zone, price}], price}. "price"
     * is the cost of every zone the range does not list in "prices". Every zone of the carrier must
     * get a cost, and only those.
     *
     * @param list<int> $zones zones served by the carrier
     *
     * @return list<array{from: float, to: float, prices: array<int, float>}>
     *
     * @throws InvalidArgumentsException
     */
    public static function parse(mixed $raw, array $zones): array
    {
        if (!is_array($raw) || !array_is_list($raw) || [] === $raw) {
            throw new InvalidArgumentsException(
                'Argument "ranges" must be a non-empty list of ranges.',
                'Example: [{"from": 0, "to": 2, "price": 5.9}, {"from": 2, "to": 10, "prices": [{"id_zone": 1, "price": 7.5}, {"id_zone": 9, "price": 12}]}].',
                ['ranges' => 'required']
            );
        }
        if (count($raw) > self::MAX_RANGES) {
            throw new InvalidArgumentsException(sprintf('A grid has %d ranges at most.', self::MAX_RANGES), null, ['ranges' => 'too_many']);
        }
        if ([] === $zones) {
            throw new InvalidArgumentsException(
                'This carrier serves no zone: there is nothing to price.',
                'Add zones first with carrier_update (zones), then set the grid.',
                ['ranges' => 'no_zone']
            );
        }

        $ranges = [];
        foreach ($raw as $index => $range) {
            $at = sprintf('ranges[%d]', $index);
            if (!is_array($range)) {
                throw new InvalidArgumentsException(sprintf('%s must be an object {from, to, prices}.', $at));
            }
            $unknown = array_diff(array_keys($range), ['from', 'to', 'prices', 'price']);
            if ([] !== $unknown) {
                throw new InvalidArgumentsException(sprintf('%s: unknown key "%s" (from, to, prices and price only).', $at, (string) reset($unknown)));
            }
            $from = self::amount($range['from'] ?? null, $at . '.from');
            $to = self::amount($range['to'] ?? null, $at . '.to');
            if ($to <= $from) {
                throw new InvalidArgumentsException(sprintf('%s: "to" (%s) must be greater than "from" (%s).', $at, self::text($to), self::text($from)));
            }
            $ranges[] = ['from' => $from, 'to' => $to, 'prices' => self::prices($range, $zones, $at)];
        }

        $ranges = CarrierState::ranges($ranges);
        for ($i = 1, $n = count($ranges); $i < $n; ++$i) {
            if ($ranges[$i]['from'] < $ranges[$i - 1]['to']) {
                throw new InvalidArgumentsException(sprintf(
                    'The ranges %s-%s and %s-%s overlap.',
                    self::text($ranges[$i - 1]['from']),
                    self::text($ranges[$i - 1]['to']),
                    self::text($ranges[$i]['from']),
                    self::text($ranges[$i]['to'])
                ), 'Each range starts where the previous one ends at the earliest ("to" is excluded).', ['ranges' => 'overlap']);
            }
        }

        return $ranges;
    }

    /**
     * Holes between ranges and the start of the grid, which PrestaShop prices by its out-of-range
     * rule (highest range, or carrier not offered).
     *
     * @param list<array{from: float, to: float, prices: array<int, float>}> $ranges
     *
     * @return list<string>
     */
    public static function gaps(array $ranges): array
    {
        $gaps = [];
        $previous = null;
        foreach (CarrierState::ranges($ranges) as $range) {
            if (null === $previous && $range['from'] > 0) {
                $gaps[] = '0-' . self::text($range['from']);
            } elseif (null !== $previous && $range['from'] > $previous) {
                $gaps[] = self::text($previous) . '-' . self::text($range['from']);
            }
            $previous = $range['to'];
        }

        return $gaps;
    }

    /**
     * The grid before and after, range by range and zone by zone, for the dry run.
     *
     * @param list<array{from: float, to: float, prices: array<int, float>}> $before
     * @param list<array{from: float, to: float, prices: array<int, float>}> $after
     * @param array<int, string> $zoneNames
     *
     * @return array{ranges: list<array<string, mixed>>, removed_ranges: list<array<string, mixed>>, changed_costs: int}
     */
    public static function compare(array $before, array $after, array $zoneNames): array
    {
        $old = [];
        foreach (CarrierState::ranges($before) as $range) {
            $old[self::key($range)] = $range;
        }
        $rows = [];
        $changed = 0;
        foreach (CarrierState::ranges($after) as $range) {
            $previous = $old[self::key($range)] ?? null;
            unset($old[self::key($range)]);
            $zones = [];
            foreach ($range['prices'] as $idZone => $price) {
                $was = $previous['prices'][$idZone] ?? null;
                if ($was !== $price) {
                    ++$changed;
                }
                $zones[] = ['id_zone' => $idZone, 'zone' => $zoneNames[$idZone] ?? '', 'before' => $was, 'after' => $price];
            }
            $rows[] = ['from' => $range['from'], 'to' => $range['to'], 'new_range' => null === $previous, 'zones' => $zones];
        }
        $removed = array_map(
            static fn (array $range): array => ['from' => $range['from'], 'to' => $range['to'], 'prices' => self::named($range['prices'], $zoneNames)],
            array_values($old)
        );

        return ['ranges' => $rows, 'removed_ranges' => $removed, 'changed_costs' => $changed];
    }

    /**
     * @param array<int, float> $prices
     * @param array<int, string> $zoneNames
     *
     * @return list<array{id_zone: int, zone: string, price: float}>
     */
    public static function named(array $prices, array $zoneNames): array
    {
        $named = [];
        foreach ($prices as $idZone => $price) {
            $named[] = ['id_zone' => (int) $idZone, 'zone' => $zoneNames[(int) $idZone] ?? '', 'price' => $price];
        }

        return $named;
    }

    /**
     * @param array<string, mixed> $range
     * @param list<int> $zones
     *
     * @return array<int, float>
     */
    private static function prices(array $range, array $zones, string $at): array
    {
        $prices = [];
        $listed = $range['prices'] ?? [];
        if (!is_array($listed) || !array_is_list($listed)) {
            throw new InvalidArgumentsException(sprintf('%s.prices must be a list of {id_zone, price}.', $at));
        }
        foreach ($listed as $position => $entry) {
            $where = sprintf('%s.prices[%d]', $at, $position);
            if (!is_array($entry) || [] !== array_diff(array_keys($entry), ['id_zone', 'price'])) {
                throw new InvalidArgumentsException(sprintf('%s must be an object {id_zone, price}.', $where));
            }
            $idZone = $entry['id_zone'] ?? null;
            if (!is_int($idZone) && !(is_string($idZone) && ctype_digit($idZone))) {
                throw new InvalidArgumentsException(sprintf('%s.id_zone must be a zone id.', $where));
            }
            $idZone = (int) $idZone;
            if (!in_array($idZone, $zones, true)) {
                throw new InvalidArgumentsException(
                    sprintf('%s: the carrier does not serve zone %d (it serves %s).', $where, $idZone, implode(', ', $zones)),
                    'Add the zone with carrier_update (zones) first, or leave it out.',
                    ['ranges' => 'zone_not_served']
                );
            }
            if (isset($prices[$idZone])) {
                throw new InvalidArgumentsException(sprintf('%s: zone %d is listed twice in this range.', $where, $idZone));
            }
            $prices[$idZone] = self::amount($entry['price'] ?? null, $where . '.price');
        }
        if (array_key_exists('price', $range) && null !== $range['price']) {
            $all = self::amount($range['price'], $at . '.price');
            foreach ($zones as $idZone) {
                $prices[$idZone] ??= $all;
            }
        }
        $missing = array_values(array_diff($zones, array_keys($prices)));
        if ([] !== $missing) {
            throw new InvalidArgumentsException(
                sprintf('%s has no cost for zone(s) %s.', $at, implode(', ', $missing)),
                'Give a cost for every zone of the carrier in "prices", or one "price" for the zones not listed.',
                ['ranges' => 'missing_zone']
            );
        }
        ksort($prices);

        return $prices;
    }

    private static function amount(mixed $value, string $at): float
    {
        if (is_string($value) && is_numeric(trim($value))) {
            $value = (float) trim($value);
        }
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
            throw new InvalidArgumentsException(sprintf('%s must be a number.', $at));
        }
        if ($value < 0 || $value > self::MAX_VALUE) {
            throw new InvalidArgumentsException(sprintf('%s must be between 0 and %d.', $at, self::MAX_VALUE));
        }

        return CarrierState::number($value);
    }

    /**
     * @param array{from: float, to: float} $range
     */
    private static function key(array $range): string
    {
        return self::text($range['from']) . '-' . self::text($range['to']);
    }

    private static function text(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');

        return '' === $text ? '0' : $text;
    }
}
