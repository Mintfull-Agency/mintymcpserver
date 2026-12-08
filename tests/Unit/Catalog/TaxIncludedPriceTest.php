<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\TaxIncludedPrice;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TaxIncludedPriceTest extends TestCase
{
    /**
     * @return iterable<string, array{float, float, float, float}>
     */
    public static function conversionProvider(): iterable
    {
        yield 'French standard rate' => [24.0, 20.0, 0.0, 20.0];
        // 19.99 / 1.2 = 16.658333...: six decimals kept, as the back office form saves it.
        yield 'price that does not divide evenly' => [19.99, 20.0, 0.0, 16.658333];
        yield 'reduced rate' => [10.55, 5.5, 0.0, 10.0];
        yield 'no tax' => [12.34, 0.0, 0.0, 12.34];
        // The price tax included holds the ecotax tax included: (24.60 - 0.60) / 1.2.
        yield 'with an ecotax' => [24.6, 20.0, 0.6, 20.0];
        yield 'price equal to the ecotax' => [0.6, 20.0, 0.6, 0.0];
    }

    #[DataProvider('conversionProvider')]
    public function testTaxExcluded_PriceTaxIncluded_IsConvertedAsTheBackOfficeDoes(float $taxIncluded, float $rate, float $ecotax, float $expected): void
    {
        self::assertSame($expected, TaxIncludedPrice::taxExcluded($taxIncluded, $rate, $ecotax));
    }

    /**
     * @return iterable<string, array{float, float, float}>
     */
    public static function roundTripProvider(): iterable
    {
        yield '19.99 at 20 %' => [19.99, 20.0, 0.0];
        yield '9.99 at 5.5 %' => [9.99, 5.5, 0.0];
        yield '0.01 at 20 %' => [0.01, 20.0, 0.0];
        yield '1234.56 at 21 % with ecotax' => [1234.56, 21.0, 2.42];
        yield '7.77 at 8.1 %' => [7.77, 8.1, 0.0];
    }

    #[DataProvider('roundTripProvider')]
    public function testTaxIncluded_OfTheSavedPrice_GivesBackThePriceEnteredToTheCent(float $taxIncluded, float $rate, float $ecotax): void
    {
        $saved = TaxIncludedPrice::taxExcluded($taxIncluded, $rate, $ecotax);

        self::assertSame($taxIncluded, round(TaxIncludedPrice::taxIncluded($saved, $rate, $ecotax), 2));
    }

    public function testTaxExcluded_PriceBelowTheEcotax_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('below the ecotax');

        TaxIncludedPrice::taxExcluded(0.5, 20.0, 0.6);
    }

    public function testTaxExcluded_NegativePrice_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);

        TaxIncludedPrice::taxExcluded(-1.0, 20.0);
    }

    public function testEcotaxTaxIncluded_AddsTheRateOfItsOwnGroup(): void
    {
        self::assertSame(0.6, TaxIncludedPrice::ecotaxTaxIncluded(0.5, 20.0));
        self::assertSame(0.5, TaxIncludedPrice::ecotaxTaxIncluded(0.5, 0.0));
    }
}
