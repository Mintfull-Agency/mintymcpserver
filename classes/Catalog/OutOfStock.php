<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

/**
 * The out-of-stock behaviour of a product (StockAvailable::$out_of_stock, OutOfStockType in the
 * core), by the names the tools use.
 */
final class OutOfStock
{
    public const DENY = 0;
    public const ALLOW = 1;
    public const SHOP_DEFAULT = 2;

    /** Tool value => stored value. */
    public const VALUES = ['deny' => self::DENY, 'allow' => self::ALLOW, 'default' => self::SHOP_DEFAULT];

    public static function name(int $value): string
    {
        return (string) (array_search($value, self::VALUES, true) ?: 'default');
    }
}
