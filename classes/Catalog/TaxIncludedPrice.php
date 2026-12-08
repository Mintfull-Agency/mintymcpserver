<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * A retail price entered tax included, turned into the tax excluded price PrestaShop stores, the
 * way the back office product form does (ProductFormModel, GetProductForEditingHandler):
 *
 *   price tax excl. = (price tax incl. - ecotax tax incl.) / (1 + rate / 100), kept to 6 decimals
 *   price tax incl. = price tax excl. * (1 + rate / 100) + ecotax tax incl.
 *
 * The rate is the one of the product's tax rules group for the shop default country, 0 when taxes
 * are disabled on the shop (PS_TAX). The ecotax only counts when it is enabled (PS_USE_ECOTAX),
 * with the rate of its own tax rules group (PS_ECOTAX_TAX_RULES_GROUP_ID).
 */
final class TaxIncludedPrice
{
    /** Decimals of the tax excluded price the back office saves (FormHelper::DEFAULT_PRICE_PRECISION). */
    public const PRECISION = 6;

    /**
     * @param float $taxRate percent, e.g. 20.0
     * @param float $ecotaxTaxIncluded 0 when the ecotax is not applied
     *
     * @throws InvalidArgumentsException when the price does not even cover the ecotax
     */
    public static function taxExcluded(float $priceTaxIncluded, float $taxRate, float $ecotaxTaxIncluded = 0.0): float
    {
        if ($priceTaxIncluded < 0 || $taxRate < 0 || $ecotaxTaxIncluded < 0) {
            throw new InvalidArgumentsException('Argument "price_tax_incl" must be a positive amount.', null, ['price_tax_incl' => 'negative']);
        }
        $net = round($priceTaxIncluded - $ecotaxTaxIncluded, self::PRECISION);
        if ($net < 0) {
            throw new InvalidArgumentsException(
                sprintf('price_tax_incl (%s) is below the ecotax tax included (%s): the price includes the ecotax.', self::format($priceTaxIncluded), self::format($ecotaxTaxIncluded)),
                'Give the full price paid by the customer, ecotax included, or lower the ecotax. Nothing was changed.',
                ['price_tax_incl' => 'below the ecotax']
            );
        }

        return round($net / (1 + $taxRate / 100), self::PRECISION);
    }

    /**
     * @param float $taxRate percent, e.g. 20.0
     * @param float $ecotaxTaxIncluded 0 when the ecotax is not applied
     */
    public static function taxIncluded(float $priceTaxExcluded, float $taxRate, float $ecotaxTaxIncluded = 0.0): float
    {
        return round($priceTaxExcluded * (1 + $taxRate / 100) + $ecotaxTaxIncluded, self::PRECISION);
    }

    /**
     * The ecotax as the customer pays it: tax excluded amount plus the tax of its own group.
     */
    public static function ecotaxTaxIncluded(float $ecotaxTaxExcluded, float $ecotaxRate): float
    {
        return round($ecotaxTaxExcluded * (1 + $ecotaxRate / 100), self::PRECISION);
    }

    private static function format(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }
}
