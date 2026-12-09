<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Pricing;

use Mintfull\MintyMcpServer\Pricing\PriceCalculator;
use Mintfull\MintyMcpServer\Pricing\SpecificPriceTerms;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PriceCalculatorTest extends TestCase
{
    /**
     * Product at 23.90 tax excluded, 20 % VAT; expected values checked against the storefront of a
     * PrestaShop 9.2 demo shop.
     *
     * @return iterable<string, array{float, string, float, bool, float, int, array{tax_excl: float, tax_incl: float}}>
     */
    public static function provideTerms(): iterable
    {
        yield '-20 %' => [-1.0, 'percentage', 20.0, true, 0.0, 0, ['tax_excl' => 19.12, 'tax_incl' => 22.94]];
        yield '1 € off tax included' => [-1.0, 'amount', 1.0, true, 0.0, 0, ['tax_excl' => 23.07, 'tax_incl' => 27.68]];
        yield '2 € off tax excluded' => [-1.0, 'amount', 2.0, false, 0.0, 0, ['tax_excl' => 21.9, 'tax_incl' => 26.28]];
        yield 'fixed price of the product: the combination impact is added' => [20.0, 'amount', 0.0, true, 5.0, 0, ['tax_excl' => 25.0, 'tax_incl' => 30.0]];
        yield 'fixed price of one combination: it is the combination price' => [20.0, 'percentage', 10.0, true, 5.0, 14, ['tax_excl' => 18.0, 'tax_incl' => 21.6]];
        yield 'reduction above the price' => [-1.0, 'amount', 100.0, true, 0.0, 0, ['tax_excl' => 0.0, 'tax_incl' => 0.0]];
    }

    /**
     * @param array{tax_excl: float, tax_incl: float} $expected
     */
    #[DataProvider('provideTerms')]
    public function testWithSpecificPrice_Terms_ComputesAsTheCore(float $price, string $type, float $reduction, bool $reductionTax, float $impact, int $idCombination, array $expected): void
    {
        $terms = new SpecificPriceTerms(1, 0, 0, 0, 0, 1, $price, $type, $reduction, $reductionTax, '', '');

        self::assertEqualsWithDelta($expected, PriceCalculator::withSpecificPrice(23.90, $impact, 20.0, $terms, $idCombination), 0.001);
    }

    public function testWithSpecificPrice_CombinationImpactOfAProductWidePrice_IsReduced(): void
    {
        // Product 29 € + combination 20 €, -15 %: 41.65 / 49.98, as on the demo shop.
        $terms = new SpecificPriceTerms(1, 0, 0, 0, 0, 1, -1.0, 'percentage', 15.0, true, '', '');

        self::assertEqualsWithDelta(['tax_excl' => 41.65, 'tax_incl' => 49.98], PriceCalculator::withSpecificPrice(29.0, 20.0, 20.0, $terms, 0), 0.001);
    }

    public function testRegular_AddsImpactAndTax(): void
    {
        self::assertEqualsWithDelta(['tax_excl' => 49.0, 'tax_incl' => 58.8], PriceCalculator::regular(29.0, 20.0, 20.0), 0.001);
    }
}
