<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CustomerMessage;

/**
 * What the percent or amount of a cart rule applies to (cart_rule.reduction_product), so that the
 * e-mail never shows "20 % off" for a discount on the cheapest product only.
 */
enum DiscountTarget
{
    /** The order, shipping excluded (reduction_product 0), or no percent nor amount at all. */
    case ORDER;
    /** One product, the id in reduction_product. */
    case ONE_PRODUCT;
    /** The cheapest product of the cart (-1). */
    case CHEAPEST_PRODUCT;
    /** The products that match the product conditions of the rule (-2). */
    case SELECTED_PRODUCTS;

    /**
     * @param array<string, mixed> $row cart_rule row
     */
    public static function of(array $row): self
    {
        if ((float) ($row['reduction_percent'] ?? 0) <= 0 && (float) ($row['reduction_amount'] ?? 0) <= 0) {
            return self::ORDER;
        }
        $target = (int) ($row['reduction_product'] ?? 0);

        return match (true) {
            $target > 0 => self::ONE_PRODUCT,
            -1 === $target => self::CHEAPEST_PRODUCT,
            -2 === $target => self::SELECTED_PRODUCTS,
            default => self::ORDER,
        };
    }
}
