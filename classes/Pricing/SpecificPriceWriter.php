<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Pricing;

use Mintfull\MintyMcpServer\Support\ObjectValidator;

/**
 * Writes specific prices through the SpecificPrice ObjectModel, so that the core validation, the
 * actionObjectSpecificPrice* hooks, the history and the price caches (SpecificPrice::flushCache(),
 * which also flushes Product::flushPriceCache()) all run as in the back office.
 */
class SpecificPriceWriter
{
    private const NULL_DATE = '0000-00-00 00:00:00';
    private const ARGUMENTS = [
        'id_group' => 'group_id',
        'id_customer' => 'customer_id',
        'id_product_attribute' => 'combination_id',
        'from' => 'date_from',
        'to' => 'date_to',
    ];

    public function create(int $idProduct, int $idProductAttribute, SpecificPriceTerms $terms): int
    {
        $price = new \SpecificPrice();
        $price->id_product = $idProduct;
        $price->id_product_attribute = $idProductAttribute;
        $price->id_cart = 0;
        $price->id_specific_price_rule = 0;
        $price->id_shop_group = 0;
        self::fill($price, $terms);
        ObjectValidator::assertValid($price, self::ARGUMENTS);
        if (!$price->add()) {
            throw new \RuntimeException(sprintf('The specific price of product %d could not be saved.', $idProduct));
        }

        return (int) $price->id;
    }

    public function update(int $idSpecificPrice, SpecificPriceTerms $terms): void
    {
        $price = new \SpecificPrice($idSpecificPrice);
        if (!\Validate::isLoadedObject($price)) {
            throw new \RuntimeException(sprintf('The specific price %d could not be loaded.', $idSpecificPrice));
        }
        self::fill($price, $terms);
        ObjectValidator::assertValid($price, self::ARGUMENTS);
        if (!$price->update()) {
            throw new \RuntimeException(sprintf('The specific price %d could not be saved.', $idSpecificPrice));
        }
    }

    public function delete(int $idSpecificPrice): void
    {
        $price = new \SpecificPrice($idSpecificPrice);
        if (!\Validate::isLoadedObject($price) || !$price->delete()) {
            throw new \RuntimeException(sprintf('The specific price %d could not be deleted.', $idSpecificPrice));
        }
    }

    private static function fill(\SpecificPrice $price, SpecificPriceTerms $terms): void
    {
        $price->id_shop = $terms->idShop;
        $price->id_currency = $terms->idCurrency;
        $price->id_country = $terms->idCountry;
        $price->id_group = $terms->idGroup;
        $price->id_customer = $terms->idCustomer;
        $price->from_quantity = $terms->fromQuantity;
        $price->price = $terms->price;
        $price->reduction_type = $terms->reductionType;
        // PrestaShop keeps a percentage as a fraction: 20 % is 0.2.
        $price->reduction = 'percentage' === $terms->reductionType ? round($terms->reduction / 100, 6) : $terms->reduction;
        $price->reduction_tax = $terms->reductionTax ? 1 : 0;
        $price->from = '' === $terms->from ? self::NULL_DATE : $terms->from;
        $price->to = '' === $terms->to ? self::NULL_DATE : $terms->to;
    }
}
