<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

/**
 * What adding products to a shop, or taking them off it, would do: which products move, which are
 * left out and why, and where they land in the categories. Reads nothing, writes nothing.
 */
final class ProductShopPlan
{
    public const SKIP_ALREADY_ON_SHOP = 'already_on_shop';
    public const SKIP_NOT_ON_SHOP = 'not_on_shop';
    public const SKIP_LAST_SHOP = 'last_shop';
    public const SKIP_DEFAULT_SHOP = 'default_shop';
    public const SKIP_ADVANCED_STOCK = 'advanced_stock';
    /**
     * Only for a removal refused one product at a time (ProductShopGateway::removalRefusal()): the tools
     * refuse the whole call.
     */
    public const SKIP_MULTISTORE_OFF = 'multistore_off';

    /**
     * Products to add to the shop, those already on it left out.
     *
     * @param list<int> $matched
     * @param array<int, list<int>> $shops shops of each product
     *
     * @return array{add: list<int>, skipped: array<string, list<int>>}
     */
    public static function additions(array $matched, array $shops, int $toShop): array
    {
        $add = [];
        $already = [];
        foreach ($matched as $idProduct) {
            if (in_array($toShop, $shops[$idProduct] ?? [], true)) {
                $already[] = $idProduct;
            } else {
                $add[] = $idProduct;
            }
        }

        return ['add' => $add, 'skipped' => self::reasons([self::SKIP_ALREADY_ON_SHOP => $already])];
    }

    /**
     * Products to take off the shop. PrestaShop keeps a product on at least one shop and on its default
     * shop (ProductDeleter::deleteFromShops()); a stock handled by the advanced stock management would
     * be deleted on every shop.
     *
     * @param list<int> $matched
     * @param array<int, list<int>> $shops shops of each product
     * @param array<int, int> $defaults default shop of each product
     * @param list<int> $advancedStock products whose stock the advanced stock management handles
     *
     * @return array{remove: list<int>, skipped: array<string, list<int>>}
     */
    public static function removals(array $matched, array $shops, array $defaults, array $advancedStock, int $idShop): array
    {
        $remove = [];
        $skipped = [self::SKIP_NOT_ON_SHOP => [], self::SKIP_LAST_SHOP => [], self::SKIP_DEFAULT_SHOP => [], self::SKIP_ADVANCED_STOCK => []];
        foreach ($matched as $idProduct) {
            $on = $shops[$idProduct] ?? [];
            $reason = match (true) {
                !in_array($idShop, $on, true) => self::SKIP_NOT_ON_SHOP,
                count($on) < 2 => self::SKIP_LAST_SHOP,
                ($defaults[$idProduct] ?? 0) === $idShop => self::SKIP_DEFAULT_SHOP,
                in_array($idProduct, $advancedStock, true) => self::SKIP_ADVANCED_STOCK,
                default => null,
            };
            if (null === $reason) {
                $remove[] = $idProduct;
            } else {
                $skipped[$reason][] = $idProduct;
            }
        }

        return ['remove' => $remove, 'skipped' => self::reasons($skipped)];
    }

    /**
     * The main category of a product added to a shop: that of the source shop when the shop has it,
     * else the first category of the product the shop has, else the home category of the shop.
     *
     * @param list<int> $onShop categories of the product the shop has, in id order
     */
    public static function mainCategoryOnShop(int $sourceMain, array $onShop, int $home): int
    {
        if (in_array($sourceMain, $onShop, true)) {
            return $sourceMain;
        }

        return [] === $onShop ? $home : min($onShop);
    }

    /**
     * Products the shop would show in its home category only: none of their categories but its home
     * belongs to the shop (category_product is shared, category_shop is not).
     *
     * @param list<int> $productIds
     * @param array<int, list<int>> $onShop categories of each product the shop has
     *
     * @return list<int>
     */
    public static function homeOnly(array $productIds, array $onShop, int $home): array
    {
        return array_values(array_filter(
            $productIds,
            static fn (int $id): bool => [] === array_diff($onShop[$id] ?? [], [$home])
        ));
    }

    /**
     * Products that join the home category of the shop, having no category of it: category_product has
     * no id_shop, so they are in that category on every shop that has it, wherever they are.
     *
     * @param list<int> $productIds
     * @param array<int, list<int>> $onShop categories of each product that the shop has
     *
     * @return list<int>
     */
    public static function homeJoiners(array $productIds, array $onShop): array
    {
        return array_values(array_filter($productIds, static fn (int $id): bool => [] === ($onShop[$id] ?? [])));
    }

    /**
     * Shops, other than the target, where the products joining its home category show in it too: those of
     * the products that have the category.
     *
     * @param list<int> $joiners
     * @param array<int, list<int>> $shops shops of each product
     * @param list<int> $categoryShops shops that have the home category
     *
     * @return list<int>
     */
    public static function homeAlsoShownOn(array $joiners, array $shops, array $categoryShops, int $toShop): array
    {
        $also = [];
        foreach ($joiners as $id) {
            $also = array_merge($also, array_intersect($shops[$id] ?? [], $categoryShops));
        }
        $also = array_values(array_diff(array_unique($also), [$toShop]));
        sort($also);

        return $also;
    }

    /**
     * Shops whose rights an add needs beyond the source and the target: those of the products that join
     * the home category, a link the product has on every shop (as catalog_update_products requires).
     *
     * @param list<int> $joiners
     * @param array<int, list<int>> $shops shops of each product
     *
     * @return list<int>
     */
    public static function joinersShops(array $joiners, array $shops): array
    {
        $all = [];
        foreach ($joiners as $id) {
            $all = array_merge($all, $shops[$id] ?? []);
        }
        $all = array_values(array_unique($all));
        sort($all);

        return $all;
    }

    /**
     * Products whose main category on the shop would not be that of the source shop.
     *
     * @param list<int> $productIds
     * @param array<int, int> $sourceMains main category of each product on the source shop
     * @param array<int, list<int>> $onShop categories of each product the shop has
     *
     * @return list<int>
     */
    public static function mainCategoryChanges(array $productIds, array $sourceMains, array $onShop): array
    {
        return array_values(array_filter(
            $productIds,
            static fn (int $id): bool => !in_array($sourceMains[$id] ?? 0, $onShop[$id] ?? [], true)
        ));
    }

    /**
     * @param array<string, list<int>> $skipped
     *
     * @return array<string, list<int>> the reasons that hold products
     */
    private static function reasons(array $skipped): array
    {
        return array_filter($skipped, static fn (array $ids): bool => [] !== $ids);
    }
}
