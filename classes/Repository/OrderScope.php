<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Repository;

/**
 * SQL restriction on orders for one shop. When the shop group shares orders,
 * the orders of every shop of the group are visible, as in the back office.
 */
final class OrderScope
{
    /** @var array<int, string> */
    private static array $cache = [];

    public static function restriction(int $idShop, string $alias): string
    {
        if (!isset(self::$cache[$idShop])) {
            $shop = new \Shop($idShop);
            $group = $shop->getGroup();
            $ids = [$idShop];
            if ($group->share_order) {
                $ids = array_map('intval', \Shop::getShops(false, (int) $group->id, true));
            }
            self::$cache[$idShop] = implode(',', [] === $ids ? [$idShop] : $ids);
        }

        return ' AND ' . $alias . '.`id_shop` IN (' . self::$cache[$idShop] . ')';
    }
}
