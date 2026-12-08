<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Combination;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * What the combination generator of the back office does, as pure functions: one combination per
 * element of the cartesian product of the values chosen in each group, skipping the combinations
 * the product already has (same values, whatever their order).
 */
final class CombinationPlanner
{
    /** Combinations created by one call at most: each is a recorded object of the history (ChangeRecording::MAX_OBJECTS). */
    public const MAX_NEW = 100;

    /**
     * Values grouped by attribute group, groups and values in their back-office order.
     *
     * @param array<int, array{id_attribute: int, id_attribute_group: int, group_position: int, position: int}> $values
     *
     * @return array<int, list<int>> group id => value ids
     */
    public static function byGroup(array $values): array
    {
        uasort($values, static fn (array $a, array $b): int => [$a['group_position'], $a['id_attribute_group'], $a['position'], $a['id_attribute']]
            <=> [$b['group_position'], $b['id_attribute_group'], $b['position'], $b['id_attribute']]);
        $groups = [];
        foreach ($values as $value) {
            $groups[$value['id_attribute_group']][] = $value['id_attribute'];
        }

        return $groups;
    }

    /**
     * Number of combinations the groups make, without building them.
     *
     * @param array<int, list<int>> $groups
     */
    public static function count(array $groups): int
    {
        if ([] === $groups) {
            return 0;
        }
        $count = 1;
        foreach ($groups as $values) {
            $count *= count($values);
            if ($count > PHP_INT_MAX / 1000) {
                break;
            }
        }

        return $count;
    }

    /**
     * Cartesian product of the groups: one value of each group per combination.
     *
     * @param array<int, list<int>> $groups
     *
     * @return list<list<int>>
     */
    public static function cartesian(array $groups): array
    {
        if ([] === $groups) {
            return [];
        }
        $combinations = [[]];
        foreach ($groups as $values) {
            $next = [];
            foreach ($combinations as $combination) {
                foreach ($values as $value) {
                    $next[] = array_merge($combination, [$value]);
                }
            }
            $combinations = $next;
        }

        return $combinations;
    }

    /**
     * Key of a set of values, whatever their order.
     *
     * @param list<int> $attributeIds
     */
    public static function key(array $attributeIds): string
    {
        $ids = array_values(array_unique(array_map('intval', $attributeIds)));
        sort($ids);

        return implode('-', $ids);
    }

    /**
     * Which combinations to create, which exist already on the shop, which exist on other shops only.
     *
     * @param array<int, list<int>> $groups
     * @param array<int, array{attribute_ids: list<int>, shops: list<int>}> $existing combinations of the product, by id
     *
     * @return array{create: list<list<int>>, existing: list<int>, other_shops_only: list<int>}
     *
     * @throws InvalidArgumentsException when more than $max combinations would be created
     */
    public static function plan(array $groups, array $existing, int $idShop, int $max = self::MAX_NEW): array
    {
        $total = self::count($groups);
        $groupOf = [];
        foreach ($groups as $idGroup => $values) {
            foreach ($values as $value) {
                $groupOf[$value] = $idGroup;
            }
        }
        $byKey = [];
        $inProduct = 0;
        foreach ($existing as $id => $combination) {
            $key = self::key($combination['attribute_ids']);
            if (isset($byKey[$key])) {
                continue;
            }
            $byKey[$key] = $id;
            // Part of the requested product: one value of each group given, and nothing else.
            $ids = array_values(array_unique(array_map('intval', $combination['attribute_ids'])));
            $covered = array_map(static fn (int $value): ?int => $groupOf[$value] ?? null, $ids);
            if (count($ids) === count($groups) && !in_array(null, $covered, true) && count(array_unique($covered)) === count($groups)) {
                ++$inProduct;
            }
        }
        // Checked on the total first: a huge product of values is refused before it is built.
        if ($total - $inProduct > $max) {
            throw new InvalidArgumentsException(
                sprintf('These values make %d combinations: at most %d new ones can be generated in one call.', $total, $max),
                'Generate them in several calls, with fewer values of one group each time (the combinations already there are skipped). Nothing was created.'
            );
        }

        $plan = ['create' => [], 'existing' => [], 'other_shops_only' => []];
        foreach (self::cartesian($groups) as $attributeIds) {
            $id = $byKey[self::key($attributeIds)] ?? null;
            if (null === $id) {
                $plan['create'][] = $attributeIds;
            } elseif (in_array($idShop, $existing[$id]['shops'], true)) {
                $plan['existing'][] = $id;
            } else {
                $plan['other_shops_only'][] = $id;
            }
        }
        if (count($plan['create']) > $max) {
            throw new InvalidArgumentsException(
                sprintf('These values make %d new combinations: at most %d can be generated in one call.', count($plan['create']), $max),
                'Generate them in several calls, with fewer values of one group each time (the combinations already there are skipped). Nothing was created.'
            );
        }

        return $plan;
    }
}
