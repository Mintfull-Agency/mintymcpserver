<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Pricing;

use Mintfull\MintyMcpServer\CatalogStructure\PriceRuleRepository;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Pricing\SpecificPriceParser;
use Mintfull\MintyMcpServer\Pricing\SpecificPriceRepository;
use Mintfull\MintyMcpServer\Pricing\SpecificPriceTerms;
use Mintfull\MintyMcpServer\Support\Args;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpecificPriceParserTest extends TestCase
{
    private SpecificPriceParser $parser;

    protected function setUp(): void
    {
        $lookups = $this->createStub(PriceRuleRepository::class);
        $lookups->method('groupOnShop')->willReturnCallback(static fn (int $idGroup): bool => 3 === $idGroup);
        $lookups->method('currencyId')->willReturnCallback(static fn (string $iso): ?int => 'EUR' === strtoupper($iso) ? 1 : null);
        $lookups->method('countryId')->willReturnCallback(static fn (string $iso): ?int => 'FR' === strtoupper($iso) ? 8 : null);
        $prices = $this->createStub(SpecificPriceRepository::class);
        $prices->method('customerExists')->willReturnCallback(static fn (int $id): bool => 12 === $id);
        $this->parser = new SpecificPriceParser($lookups, $prices);
    }

    public function testParse_Sale_KeepsThePercentageAsShown(): void
    {
        $terms = $this->parse(['reduction_type' => 'percentage', 'reduction' => 20, 'date_from' => '2027-01-01', 'date_to' => '2027-01-15']);

        self::assertSame('percentage', $terms->reductionType);
        self::assertSame(20.0, $terms->reduction);
        self::assertSame('2027-01-01 00:00:00', $terms->from);
        self::assertSame('2027-01-15 23:59:59', $terms->to);
        self::assertSame(1, $terms->idShop);
        self::assertFalse($terms->hasFixedPrice());
        self::assertTrue($terms->reductionTax);
    }

    public function testParse_TierPriceForAGroupInACountryAndCurrency_ResolvesTheIds(): void
    {
        $terms = $this->parse(['price' => 9.5, 'from_quantity' => 10, 'group_id' => 3, 'customer_id' => 12, 'country' => 'fr', 'currency' => 'eur']);

        self::assertSame([9.5, 10, 3, 12, 8, 1], [$terms->price, $terms->fromQuantity, $terms->idGroup, $terms->idCustomer, $terms->idCountry, $terms->idCurrency]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideInvalid(): iterable
    {
        yield 'reduction without its type' => [['reduction' => 20], 'reduction_type is required'];
        yield 'nothing changes' => [[], 'would change nothing'];
        yield 'percentage above 100' => [['reduction_type' => 'percentage', 'reduction' => 120], 'at most 100'];
        yield 'negative price other than -1' => [['price' => -0.5], 'or -1 to keep the price'];
        yield 'end before start' => [['price' => 5, 'date_from' => '2027-02-01', 'date_to' => '2027-01-01'], 'date_to is before date_from'];
        yield 'unknown group' => [['price' => 5, 'group_id' => 9], 'No customer group #9'];
        yield 'unknown customer' => [['price' => 5, 'customer_id' => 99], 'No customer #99'];
        yield 'unknown currency' => [['price' => 5, 'currency' => 'XYZ'], 'No currency "XYZ"'];
        yield 'unknown country' => [['price' => 5, 'country' => 'ZZ'], 'Unknown country "ZZ"'];
        yield 'quantity zero' => [['price' => 5, 'from_quantity' => 0], 'from_quantity'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('provideInvalid')]
    public function testParse_InvalidArguments_AreRefusedBeforeAnyWrite(array $arguments, string $message): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        $this->parse($arguments);
    }

    public function testParse_Update_KeepsWhatIsNotGivenAndReadsTheStoredFraction(): void
    {
        $current = self::row(['reduction' => '0.150000', 'from' => '2026-12-01 00:00:00', 'id_group' => '5']);

        $terms = $this->parser->parse(new Args(['date_to' => '2026-12-24']), 1, 1, $current);

        self::assertSame(15.0, $terms->reduction);
        self::assertSame('2026-12-01 00:00:00', $terms->from);
        self::assertSame('2026-12-24 23:59:59', $terms->to);
        // A group the shop no longer has is kept as it is when not given.
        self::assertSame(5, $terms->idGroup);
        self::assertSame(0, $terms->idShop);
    }

    public function testParse_UpdateChangingTheTypeWithoutTheReduction_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('reduction is required when reduction_type changes (now 20 %).');

        // 20 % must not silently become 20 in the currency.
        $this->parser->parse(new Args(['reduction_type' => 'amount']), 1, 1, self::row([]));
    }

    public function testParse_UpdateChangingTheTypeWithTheReduction_TakesBoth(): void
    {
        $terms = $this->parser->parse(new Args(['reduction_type' => 'amount', 'reduction' => 5]), 1, 1, self::row([]));

        self::assertSame('amount', $terms->reductionType);
        self::assertSame(5.0, $terms->reduction);
    }

    public function testParse_UpdateGivingTheSameType_KeepsTheReduction(): void
    {
        $terms = $this->parser->parse(new Args(['reduction_type' => 'percentage']), 1, 1, self::row([]));

        self::assertSame(20.0, $terms->reduction);
    }

    public function testParse_UpdateClearingADate_OpensIt(): void
    {
        $terms = $this->parser->parse(new Args(['date_from' => '']), 1, 1, self::row(['from' => '2026-12-01 00:00:00']));

        self::assertSame('', $terms->from);
    }

    public function testTermsOf_StoredRow_GivesTheTermsAsTheToolsTakeThem(): void
    {
        $terms = SpecificPriceParser::termsOf(self::row(['price' => '20.000000', 'reduction' => '0.100000']));

        self::assertSame(20.0, $terms->price);
        self::assertSame(10.0, $terms->reduction);
        self::assertSame('', $terms->to);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function parse(array $arguments): SpecificPriceTerms
    {
        return $this->parser->parse(new Args($arguments), 1, 1);
    }

    /**
     * @param array<string, string> $changes
     *
     * @return array<string, string>
     */
    private static function row(array $changes): array
    {
        return $changes + [
            'id_specific_price' => '7', 'id_product' => '3', 'id_product_attribute' => '0', 'id_shop' => '0', 'id_currency' => '0', 'id_country' => '0',
            'id_group' => '0', 'id_customer' => '0', 'from_quantity' => '1', 'price' => '-1.000000', 'reduction' => '0.200000',
            'reduction_type' => 'percentage', 'reduction_tax' => '1', 'from' => '0000-00-00 00:00:00', 'to' => '0000-00-00 00:00:00',
            'id_specific_price_rule' => '0', 'id_cart' => '0',
        ];
    }
}
