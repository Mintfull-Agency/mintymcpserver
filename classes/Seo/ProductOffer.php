<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo;

/**
 * Price and availability of a product as the storefront computes them (core Product and
 * StockAvailable), for the shop's default currency, country and group.
 */
class ProductOffer
{
    /**
     * @return array{price: float, currency: string, quantity: int, orderable_out_of_stock: bool, stock_managed: bool}
     */
    public function read(int $idProduct, int $idProductAttribute, int $idShop): array
    {
        $specificPrice = null;
        $price = (float) \Product::getPriceStatic(
            $idProduct,
            true,
            0 === $idProductAttribute ? null : $idProductAttribute,
            6,
            null,
            false,
            true,
            1,
            false,
            null,
            null,
            null,
            $specificPrice
        );

        return [
            'price' => $price,
            'currency' => (string) \Currency::getIsoCodeById((int) \Configuration::get('PS_CURRENCY_DEFAULT', null, null, $idShop)),
            'quantity' => (int) \StockAvailable::getQuantityAvailableByProduct($idProduct, $idProductAttribute, $idShop),
            'orderable_out_of_stock' => (bool) \Product::isAvailableWhenOutOfStock(\StockAvailable::outOfStock($idProduct, $idShop)),
            'stock_managed' => (bool) \Configuration::get('PS_STOCK_MANAGEMENT', null, null, $idShop),
        ];
    }
}
