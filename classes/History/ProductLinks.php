<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

use Mintfull\MintyMcpServer\Catalog\OutOfStock;

/**
 * The links of a product that live in their own tables, written by SQL or static core helpers
 * (so no ObjectModel hook sees them): categories, tags, related products, features, carriers,
 * and the out-of-stock behaviour of its stock lines.
 *
 * Pure helpers on a link set, so that every rule is unit tested. A link set, as ShopObjects reads it:
 * - categories: ['ids' => list<id_category>, 'positions' => [id_category => position]];
 * - accessories: ['ids' => list<id_product>] (the related products that belong to the shop);
 * - tags: ['lang' => [id_lang => list<name>]];
 * - features: ['values' => [id_feature => list<id_feature_value>], 'custom' => [id_feature_value => [id_lang => text]]],
 *   'custom' holding the texts of the product's own (custom) values, which are deleted with the link
 *   and so must be recreated from their texts on undo;
 * - carriers: ['ids' => list<id_carrier_reference>] ticked for the product on the shop of the change
 *   (product_carrier is per shop), only the references that still have a carrier (deleted = 0): the
 *   core ignores the others. [] = none ticked, the product accepts every carrier;
 * - combination_images: ['images' => [id_product_attribute => list<id_image>]], the images each
 *   combination of the product shows (product_attribute_image, global), combinations without any left out;
 * - out_of_stock: ['lines' => [id_product_attribute => 0 deny, 1 allow or 2 shop default]], StockAvailable::$out_of_stock
 *   of each stock line of the product on the shop (on its group when the group shares its stock), 0 being the
 *   product's own line; a combination without a stock line is left out. Older records hold
 *   ['value' => ...], the product's own line only, read as ['lines' => [0 => value], 'all_lines' => true]: the
 *   write then set every line, so the undo puts that value back on every line;
 * - shops: ['ids' => list<id_shop>, 'default' => id_shop_default], the shops the product is on (product_shop). The
 *   default shop is kept to plan an undo (the shop values are copied from it, and it is never taken off), not compared.
 */
final class ProductLinks
{
    public const CATEGORIES = 'categories';
    public const TAGS = 'tags';
    public const ACCESSORIES = 'accessories';
    public const FEATURES = 'features';
    public const CARRIERS = 'carriers';
    public const COMBINATION_IMAGES = 'combination_images';
    public const OUT_OF_STOCK = 'out_of_stock';
    public const SHOPS = 'shops';

    public const KINDS = [self::CATEGORIES, self::TAGS, self::ACCESSORIES, self::FEATURES, self::CARRIERS, self::COMBINATION_IMAGES, self::OUT_OF_STOCK, self::SHOPS];

    /** Class of the object the links belong to, as in the history records. */
    public const PRODUCT_CLASS = 'Product';

    public static function isKind(string $kind): bool
    {
        return in_array($kind, self::KINDS, true);
    }

    /**
     * Canonical form of a link set: two reads of the same links compare equal, whatever the order
     * of the rows or the types JSON gave back.
     *
     * @param array<mixed> $links
     *
     * @return array<string, mixed>
     */
    public static function normalize(string $kind, array $links): array
    {
        switch ($kind) {
            case self::CATEGORIES:
                $ids = self::ids($links['ids'] ?? []);
                $positions = [];
                foreach (is_array($links['positions'] ?? null) ? $links['positions'] : [] as $idCategory => $position) {
                    if (in_array((int) $idCategory, $ids, true) && is_numeric($position)) {
                        $positions[(int) $idCategory] = (int) $position;
                    }
                }
                ksort($positions);

                return ['ids' => $ids, 'positions' => $positions];

            case self::ACCESSORIES:
            case self::CARRIERS:
                return ['ids' => self::ids($links['ids'] ?? [])];

            case self::SHOPS:
                return ['ids' => self::ids($links['ids'] ?? []), 'default' => is_numeric($links['default'] ?? null) ? max(0, (int) $links['default']) : 0];

            case self::TAGS:
                $languages = [];
                foreach (is_array($links['lang'] ?? null) ? $links['lang'] : [] as $idLang => $names) {
                    $list = [];
                    foreach (is_array($names) ? $names : [] as $name) {
                        if (is_scalar($name) && '' !== trim((string) $name)) {
                            $list[] = trim((string) $name);
                        }
                    }
                    $list = array_values(array_unique($list));
                    sort($list, SORT_STRING);
                    if ((int) $idLang > 0 && [] !== $list) {
                        $languages[(int) $idLang] = $list;
                    }
                }
                ksort($languages);

                return ['lang' => $languages];

            case self::FEATURES:
                $values = [];
                foreach (is_array($links['values'] ?? null) ? $links['values'] : [] as $idFeature => $valueIds) {
                    $list = self::ids(is_array($valueIds) ? $valueIds : []);
                    if ((int) $idFeature > 0 && [] !== $list) {
                        $values[(int) $idFeature] = $list;
                    }
                }
                ksort($values);
                $used = [] === $values ? [] : array_merge(...array_values($values));
                $custom = [];
                foreach (is_array($links['custom'] ?? null) ? $links['custom'] : [] as $idValue => $texts) {
                    if (!in_array((int) $idValue, $used, true) || !is_array($texts)) {
                        continue;
                    }
                    $byLang = [];
                    foreach ($texts as $idLang => $text) {
                        if ((int) $idLang > 0 && is_scalar($text)) {
                            $byLang[(int) $idLang] = (string) $text;
                        }
                    }
                    ksort($byLang);
                    $custom[(int) $idValue] = $byLang;
                }
                ksort($custom);

                return ['values' => $values, 'custom' => $custom];

            case self::COMBINATION_IMAGES:
                $images = [];
                foreach (is_array($links['images'] ?? null) ? $links['images'] : [] as $idCombination => $imageIds) {
                    $list = self::ids(is_array($imageIds) ? $imageIds : []);
                    if ((int) $idCombination > 0 && [] !== $list) {
                        $images[(int) $idCombination] = $list;
                    }
                }
                ksort($images);

                return ['images' => $images];

            case self::OUT_OF_STOCK:
                if (!is_array($links['lines'] ?? null) && array_key_exists('value', $links)) {
                    return ['lines' => [0 => self::outOfStockValue($links['value'])], 'all_lines' => true];
                }
                $lines = [];
                foreach (is_array($links['lines'] ?? null) ? $links['lines'] : [] as $idCombination => $value) {
                    if (is_numeric($idCombination) && (int) $idCombination >= 0) {
                        $lines[(int) $idCombination] = self::outOfStockValue($value);
                    }
                }
                ksort($lines);

                // Normalized again (an older record read once already): it keeps its meaning.
                return true === ($links['all_lines'] ?? null) && isset($lines[0]) ? ['lines' => [0 => $lines[0]], 'all_lines' => true] : ['lines' => $lines];
        }

        return [];
    }

    /**
     * Whether two link sets hold the same links. The positions in the categories are left out:
     * they move whenever another product joins or leaves the category.
     *
     * @param array<mixed> $a
     * @param array<mixed> $b
     */
    public static function equals(string $kind, array $a, array $b): bool
    {
        $a = self::normalize($kind, $a);
        $b = self::normalize($kind, $b);
        if (self::OUT_OF_STOCK === $kind && (isset($a['all_lines']) || isset($b['all_lines']))) {
            // An older record only knows the product's own line: the others are not compared.
            return array_intersect_key($a['lines'], $b['lines']) === array_intersect_key($b['lines'], $a['lines']);
        }

        return self::comparable($kind, $a) === self::comparable($kind, $b);
    }

    /**
     * What a revert shows: one entry per part that differs (the whole list for categories, related
     * products, carriers and shops, a language for tags, a feature for features, a combination for the
     * images of the combinations). "now" is the state after the change, "restored" the state the
     * revert puts back.
     *
     * Feature values are given by id; a custom value as "custom: <text>" in $idLang (the value
     * itself is recreated with a new id on undo).
     *
     * @param array<mixed> $before
     * @param array<mixed> $after
     *
     * @return list<array{field: string, id_lang: int|null, id_feature?: int, id_combination?: int, now: list<int|string>, restored: list<int|string>}>
     */
    public static function changes(string $kind, array $before, array $after, int $idLang): array
    {
        $before = self::normalize($kind, $before);
        $after = self::normalize($kind, $after);
        $changes = [];
        switch ($kind) {
            case self::CATEGORIES:
            case self::ACCESSORIES:
            case self::CARRIERS:
            case self::SHOPS:
                if ($before['ids'] !== $after['ids']) {
                    $changes[] = ['field' => $kind, 'id_lang' => null, 'now' => $after['ids'], 'restored' => $before['ids']];
                }
                break;

            case self::TAGS:
                $languages = array_unique(array_merge(array_keys($before['lang']), array_keys($after['lang'])));
                sort($languages);
                foreach ($languages as $id) {
                    $old = $before['lang'][$id] ?? [];
                    $new = $after['lang'][$id] ?? [];
                    if ($old !== $new) {
                        $changes[] = ['field' => $kind, 'id_lang' => (int) $id, 'now' => $new, 'restored' => $old];
                    }
                }
                break;

            case self::OUT_OF_STOCK:
                $changes = self::outOfStockChanges($before, $after);
                break;

            case self::FEATURES:
                $features = array_unique(array_merge(array_keys($before['values']), array_keys($after['values'])));
                sort($features);
                foreach ($features as $idFeature) {
                    $old = self::featureDisplay($before, (int) $idFeature, $idLang);
                    $new = self::featureDisplay($after, (int) $idFeature, $idLang);
                    if ($old !== $new) {
                        $changes[] = ['field' => $kind, 'id_lang' => null, 'id_feature' => (int) $idFeature, 'now' => $new, 'restored' => $old];
                    }
                }
                break;

            case self::COMBINATION_IMAGES:
                $combinations = array_unique(array_merge(array_keys($before['images']), array_keys($after['images'])));
                sort($combinations);
                foreach ($combinations as $idCombination) {
                    $old = $before['images'][$idCombination] ?? [];
                    $new = $after['images'][$idCombination] ?? [];
                    if ($old !== $new) {
                        $changes[] = ['field' => $kind, 'id_lang' => null, 'id_combination' => (int) $idCombination, 'now' => $new, 'restored' => $old];
                    }
                }
                break;
        }

        return $changes;
    }

    /**
     * The ids a link set points to, by kind of target, to check they still exist before putting
     * them back: categories, products (related products), predefined feature values, carrier
     * references, images (images of the combinations), shops. Tags are recreated from their names,
     * custom feature values from their texts: never missing.
     *
     * @param array<mixed> $links
     *
     * @return list<int>
     */
    public static function targets(string $kind, array $links): array
    {
        $links = self::normalize($kind, $links);

        return match ($kind) {
            self::CATEGORIES, self::ACCESSORIES, self::CARRIERS, self::SHOPS => $links['ids'],
            self::FEATURES => self::predefinedValues($links),
            self::COMBINATION_IMAGES => self::imageIds($links),
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $links normalized features
     *
     * @return list<int>
     */
    public static function predefinedValues(array $links): array
    {
        $ids = [];
        foreach ($links['values'] ?? [] as $valueIds) {
            foreach ($valueIds as $idValue) {
                if (!isset($links['custom'][$idValue])) {
                    $ids[] = (int) $idValue;
                }
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * @param array<string, mixed> $links normalized combination images
     *
     * @return list<int>
     */
    public static function imageIds(array $links): array
    {
        $ids = [] === ($links['images'] ?? []) ? [] : array_merge(...array_values($links['images']));
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }

    /**
     * The shop whose values putting the product back on a shop copies: its default shop while it is on
     * it, else the first of its shops (0 when it is on none). The undo reads it, and the rights checked
     * before it are on that shop.
     *
     * @param array<mixed> $current
     */
    public static function shopSource(array $current): int
    {
        $current = self::normalize(self::SHOPS, $current);

        return in_array($current['default'], $current['ids'], true) ? $current['default'] : ($current['ids'][0] ?? 0);
    }

    /**
     * What putting the shops back writes: the shops to take the product off, and those to add it to
     * again (in id order).
     *
     * @param array<mixed> $current
     * @param array<mixed> $wanted
     *
     * @return array{remove: list<int>, add: list<int>}
     */
    public static function shopWrites(array $current, array $wanted): array
    {
        $current = self::normalize(self::SHOPS, $current);
        $wanted = self::normalize(self::SHOPS, $wanted);

        return [
            'remove' => array_values(array_diff($current['ids'], $wanted['ids'])),
            'add' => array_values(array_diff($wanted['ids'], $current['ids'])),
        ];
    }

    /**
     * What putting the combination images back writes: the images of each combination that
     * differs, in combination order ([] removes them all).
     *
     * @param array<mixed> $current
     * @param array<mixed> $wanted
     *
     * @return array<int, list<int>> by combination id
     */
    public static function combinationImageWrites(array $current, array $wanted): array
    {
        $current = self::normalize(self::COMBINATION_IMAGES, $current);
        $wanted = self::normalize(self::COMBINATION_IMAGES, $wanted);
        $combinations = array_unique(array_merge(array_keys($current['images']), array_keys($wanted['images'])));
        sort($combinations);
        $writes = [];
        foreach ($combinations as $idCombination) {
            $images = $wanted['images'][$idCombination] ?? [];
            if (($current['images'][$idCombination] ?? []) !== $images) {
                $writes[(int) $idCombination] = $images;
            }
        }

        return $writes;
    }

    /**
     * What putting the out-of-stock behaviour back writes: the value of each existing stock line that
     * differs. A line the change created is left as it is, a line deleted since is not created again,
     * and an older record puts its value back on every line, as its write set them all.
     *
     * @param array<mixed> $current
     * @param array<mixed> $wanted
     *
     * @return array<int, int> value by id_product_attribute (0: the product's own line)
     */
    public static function outOfStockWrites(array $current, array $wanted): array
    {
        $current = self::normalize(self::OUT_OF_STOCK, $current);
        $wanted = self::normalize(self::OUT_OF_STOCK, $wanted);
        $writes = [];
        foreach ($current['lines'] as $idCombination => $value) {
            $target = isset($wanted['all_lines']) ? $wanted['lines'][0] : ($wanted['lines'][$idCombination] ?? null);
            if (null !== $target && $target !== $value) {
                $writes[$idCombination] = $target;
            }
        }

        return $writes;
    }

    /**
     * What putting the features back writes, feature by feature (only the features that differ):
     * the values to give the product, in order. A value is its id, or the texts of a custom value
     * that no longer exists (with the same texts) and is to be created again.
     *
     * @param array<mixed> $current
     * @param array<mixed> $wanted
     *
     * @return array<int, list<int|array<int, string>>> by feature id
     */
    public static function featureWrites(array $current, array $wanted): array
    {
        $current = self::normalize(self::FEATURES, $current);
        $wanted = self::normalize(self::FEATURES, $wanted);
        $features = array_unique(array_merge(array_keys($current['values']), array_keys($wanted['values'])));
        sort($features);
        $writes = [];
        foreach ($features as $idFeature) {
            $values = [];
            $same = ($current['values'][$idFeature] ?? []) === ($wanted['values'][$idFeature] ?? []);
            foreach ($wanted['values'][$idFeature] ?? [] as $idValue) {
                $texts = $wanted['custom'][$idValue] ?? null;
                if (null === $texts || ($current['custom'][$idValue] ?? null) === $texts) {
                    $values[] = (int) $idValue;
                    continue;
                }
                $values[] = $texts;
                $same = false;
            }
            if (!$same) {
                $writes[(int) $idFeature] = $values;
            }
        }

        return $writes;
    }

    /**
     * @param array<string, mixed> $links normalized
     *
     * @return array<string, mixed>
     */
    private static function comparable(string $kind, array $links): array
    {
        if (self::CATEGORIES === $kind) {
            unset($links['positions']);
        }
        if (self::SHOPS === $kind) {
            // Moves with the product's shops (Product::delete() picks another one): only the list counts.
            unset($links['default']);
        }

        return $links;
    }

    /**
     * One entry when every line that differs changed the same way (the usual case: product_update sets
     * them all), else one per line, id_combination 0 being the product's own line.
     *
     * @param array<string, mixed> $before normalized out_of_stock
     * @param array<string, mixed> $after normalized out_of_stock
     *
     * @return list<array{field: string, id_lang: null, id_combination?: int, now: list<string>, restored: list<string>}>
     */
    private static function outOfStockChanges(array $before, array $after): array
    {
        $lines = isset($before['all_lines']) || isset($after['all_lines'])
            ? array_keys(array_intersect_key($before['lines'], $after['lines']))
            : array_unique(array_merge(array_keys($before['lines']), array_keys($after['lines'])));
        sort($lines);
        $changes = [];
        foreach ($lines as $idCombination) {
            $old = isset($before['lines'][$idCombination]) ? OutOfStock::name($before['lines'][$idCombination]) : 'no stock line';
            $new = isset($after['lines'][$idCombination]) ? OutOfStock::name($after['lines'][$idCombination]) : 'no stock line';
            if ($old !== $new) {
                $changes[] = ['field' => self::OUT_OF_STOCK, 'id_lang' => null, 'id_combination' => (int) $idCombination, 'now' => [$new], 'restored' => [$old]];
            }
        }
        $pairs = array_unique(array_map(static fn (array $change): string => $change['now'][0] . '>' . $change['restored'][0], $changes));
        if (count($pairs) === 1) {
            return [['field' => self::OUT_OF_STOCK, 'id_lang' => null, 'now' => $changes[0]['now'], 'restored' => $changes[0]['restored']]];
        }

        return $changes;
    }

    private static function outOfStockValue(mixed $value): int
    {
        return is_numeric($value) && in_array((int) $value, OutOfStock::VALUES, true) ? (int) $value : OutOfStock::SHOP_DEFAULT;
    }

    /**
     * @param array<string, mixed> $links normalized features
     *
     * @return list<int|string>
     */
    private static function featureDisplay(array $links, int $idFeature, int $idLang): array
    {
        $display = [];
        foreach ($links['values'][$idFeature] ?? [] as $idValue) {
            $texts = $links['custom'][$idValue] ?? null;
            $display[] = null === $texts ? (int) $idValue : 'custom: ' . (string) ($texts[$idLang] ?? (reset($texts) ?: ''));
        }

        return $display;
    }

    /**
     * @param mixed $ids
     *
     * @return list<int>
     */
    private static function ids(mixed $ids): array
    {
        $list = [];
        foreach (is_array($ids) ? $ids : [] as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $list[] = (int) $id;
            }
        }
        $list = array_values(array_unique($list));
        sort($list);

        return $list;
    }
}
