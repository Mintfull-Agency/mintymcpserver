<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Pricing;

/**
 * The price a specific price gives, computed as Product::priceCalculation() does (PrestaShop 8.1 to
 * 9.2) for one unit in the shop default currency: a fixed price replaces the product price (and,
 * on one combination, its impact too), then the reduction is taken off, tax excluded and tax
 * included. Ecotax and group reductions are left out, as the result says.
 */
final class PriceCalculator
{
    /**
     * @param float $basePrice product price tax excluded (product_shop.price)
     * @param float $impact price impact of the combination tax excluded, 0 for the product itself
     * @param float $taxRate rate in percent (20 = 20 %)
     * @param int $idProductAttribute combination the specific price is on, 0 for every combination
     *
     * @return array{tax_excl: float, tax_incl: float}
     */
    public static function withSpecificPrice(float $basePrice, float $impact, float $taxRate, SpecificPriceTerms $terms, int $idProductAttribute): array
    {
        $price = $terms->hasFixedPrice() ? $terms->price : $basePrice;
        // As the core: a fixed price on one combination already is the price of that combination.
        if (!$terms->hasFixedPrice() || 0 === $idProductAttribute) {
            $price += $impact;
        }
        $factor = 1 + $taxRate / 100;
        $taxIncl = $price * $factor;
        if ('percentage' === $terms->reductionType) {
            $reductionExcl = $price * $terms->reduction / 100;
            $reductionIncl = $taxIncl * $terms->reduction / 100;
        } elseif ($terms->reductionTax) {
            $reductionIncl = $terms->reduction;
            $reductionExcl = $terms->reduction / $factor;
        } else {
            $reductionExcl = $terms->reduction;
            $reductionIncl = $terms->reduction * $factor;
        }

        return [
            'tax_excl' => round(max(0.0, $price - $reductionExcl), 2),
            'tax_incl' => round(max(0.0, $taxIncl - $reductionIncl), 2),
        ];
    }

    /**
     * @return array{tax_excl: float, tax_incl: float}
     */
    public static function regular(float $basePrice, float $impact, float $taxRate): array
    {
        $price = $basePrice + $impact;

        return ['tax_excl' => round($price, 2), 'tax_incl' => round($price * (1 + $taxRate / 100), 2)];
    }
}
