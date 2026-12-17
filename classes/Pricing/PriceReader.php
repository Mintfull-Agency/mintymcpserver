<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Pricing;

use Mintfull\MintyMcpServer\Service\TaxRateResolver;

/**
 * Prices as the storefront computes them (core Product::getPriceStatic()), for a visitor of the
 * shop default country, currency and group, buying one unit.
 */
class PriceReader
{
    public function __construct(private readonly TaxRateResolver $taxRates)
    {
    }

    /**
     * Rate in percent of a tax rules group in the shop default country.
     */
    public function taxRate(int $idTaxRulesGroup, int $idShop): float
    {
        return $this->taxRates->rateForGroup($idTaxRulesGroup, $idShop);
    }

    /**
     * What a visitor pays now, every reduction running now included.
     *
     * @return array{tax_excl: float, tax_incl: float}
     */
    public function currentPrice(int $idProduct, int $idProductAttribute): array
    {
        $prices = [];
        foreach (['tax_excl' => false, 'tax_incl' => true] as $key => $withTax) {
            $prices[$key] = round((float) \Product::getPriceStatic($idProduct, $withTax, 0 === $idProductAttribute ? null : $idProductAttribute, 6), 2);
        }

        return $prices;
    }

    /**
     * The catalog price tax excluded a customer gets now on a shop, every reduction running included, in
     * the given currency (which must have a rate there, see conversionRate()). Read in the context of that
     * shop, which may not be the one of the connection: an order of another shop can be edited too.
     * null when it is 0, or when the product is not on the shop.
     */
    public function sellingPrice(int $idProduct, int $idProductAttribute, int $quantity, int $idCustomer, int $idCurrency, int $idShop): ?float
    {
        $previousContext = \Shop::getContext();
        $previousId = match ($previousContext) {
            \Shop::CONTEXT_SHOP => \Shop::getContextShopID(),
            \Shop::CONTEXT_GROUP => \Shop::getContextShopGroupID(),
            default => null,
        };
        $specificPrice = null;
        try {
            \Shop::setContext(\Shop::CONTEXT_SHOP, $idShop);
            $context = \Context::getContext()->cloneContext();
            $context->shop = new \Shop($idShop);
            $context->currency = new \Currency($idCurrency, null, $idShop);
            $price = (float) \Product::getPriceStatic(
                $idProduct,
                false,
                0 === $idProductAttribute ? null : $idProductAttribute,
                6,
                null,
                false,
                true,
                $quantity,
                false,
                $idCustomer,
                null,
                null,
                $specificPrice,
                true,
                true,
                $context
            );
        } finally {
            \Shop::setContext($previousContext, $previousId);
        }

        return $price > 0 ? $price : null;
    }

    /**
     * The price of a product before any reduction (specific prices, price rules and group reductions
     * left out, ecotax excluded as PriceCalculator does), on the given combination or the default one.
     * null when it is 0: there is nothing to measure a discount against.
     */
    public function regularPrice(int $idProduct, bool $withTax, int $idProductAttribute = 0): ?float
    {
        $specificPrice = null;
        $price = (float) \Product::getPriceStatic(
            $idProduct,
            $withTax,
            0 === $idProductAttribute ? null : $idProductAttribute,
            6,
            null,
            false,
            false,
            1,
            false,
            null,
            null,
            null,
            $specificPrice,
            false,
            false
        );

        return $price > 0 ? $price : null;
    }

    /**
     * The order in which PrestaShop weighs the criteria of competing specific prices of this product
     * (its own priorities when set, otherwise those of the shop; the customer always comes first).
     *
     * @return list<string>
     */
    public function priorities(int $idProduct): array
    {
        return array_values(array_filter(array_map('strval', \SpecificPrice::getPriority($idProduct)), static fn (string $field): bool => '' !== $field));
    }

    public function defaultCurrency(int $idShop): int
    {
        return (int) \Configuration::get('PS_CURRENCY_DEFAULT', null, null, $idShop);
    }

    /**
     * Units of $idCurrency for one unit of the default currency of the shop (1 for the default one),
     * as PrestaShop converts prices; null when the currency does not exist or has no rate.
     */
    public function conversionRate(int $idCurrency, int $idShop): ?float
    {
        if ($idCurrency <= 0 || $idCurrency === $this->defaultCurrency($idShop)) {
            return 1.0;
        }
        $currency = new \Currency($idCurrency, null, $idShop);
        $rate = (float) $currency->conversion_rate;

        return \Validate::isLoadedObject($currency) && $rate > 0 ? $rate : null;
    }

    /**
     * The time PrestaShop compares the dates of specific prices with: PHP's, in the shop timezone
     * (PrestaShop sets it from PS_TIMEZONE), never MySQL NOW().
     */
    public function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    /**
     * Forgets prices computed earlier in the call (after a write, the next read gives the new price).
     */
    public function flush(): void
    {
        \SpecificPrice::flushCache();
    }
}
