<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * What the history needs to undo a stock change: read a stock line and move it the way the back
 * office does. Kept behind an interface so the revert rules are unit tested.
 */
interface StockLedger
{
    /** The line is that of a pack whose quantity is the one of its products (Pack::STOCK_TYPE_PRODUCTS_ONLY). */
    public const PACK_WITHOUT_OWN_STOCK = 'pack_without_own_stock';

    /**
     * Available quantity of the line as the shop sells it, or null when the product (or the
     * combination) no longer exists on that shop.
     */
    public function quantity(int $idProduct, int $idProductAttribute, int $idShop): ?int;

    /**
     * Why the line cannot be moved by hand (PACK_WITHOUT_OWN_STOCK), or null.
     */
    public function refusal(int $idProduct, int $idProductAttribute, int $idShop): ?string;

    /**
     * The other shops selling from the stock of this one (a shop group that shares its stock).
     *
     * @return list<int>
     */
    public function sharedWith(int $idShop): array;

    /**
     * Whether the employee may change the stock of this shop: every shop sharing it, as stock_set_quantity checks.
     */
    public function mayMove(int $idShop, int $idEmployee): bool;

    /**
     * Moves the line by $delta as Catalog > Stock does (stock movement in the employee's name).
     *
     * @return bool whether the stock movement was saved (the quantity moved either way)
     *
     * @throws \RuntimeException when PrestaShop refused the change
     */
    public function move(int $idProduct, int $idProductAttribute, int $delta, int $idShop, int $idEmployee): bool;
}
