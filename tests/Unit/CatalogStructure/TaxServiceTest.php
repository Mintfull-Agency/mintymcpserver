<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure;

use Mintfull\MintyMcpServer\CatalogStructure\TaxRepository;
use Mintfull\MintyMcpServer\CatalogStructure\TaxService;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TaxServiceTest extends TestCase
{
    /**
     * @param array{string, string} $expected
     */
    #[DataProvider('zipcodes')]
    public function testZipcodes_ValidInput_GivesTheRange(string $zipcode, array $expected): void
    {
        self::assertSame($expected, TaxService::zipcodes($zipcode, 'rules[0]'));
    }

    /**
     * @return array<string, array{string, array{string, string}}>
     */
    public static function zipcodes(): array
    {
        return [
            'every postcode' => ['', ['0', '0']],
            'one postcode' => ['75001', ['75001', '0']],
            'range' => ['20000-20999', ['20000', '20999']],
            'reversed range' => ['20999-20000', ['20000', '20999']],
            'same bounds' => ['20000-20000', ['20000', '0']],
        ];
    }

    #[DataProvider('invalidZipcodes')]
    public function testZipcodes_InvalidInput_IsRefused(string $zipcode): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('rules[0].zipcode');

        TaxService::zipcodes($zipcode, 'rules[0]');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidZipcodes(): array
    {
        return [
            'three parts' => ['1-2-3'],
            'open range' => ['75000-'],
            'symbols' => ['75<001'],
            'too long' => ['1234567890123'],
        ];
    }

    public function testParseRules_ValidRow_IsNormalised(): void
    {
        $taxes = $this->createMock(TaxRepository::class);
        $taxes->method('countryId')->with('FR')->willReturn(8);
        $taxes->method('taxExists')->with(1)->willReturn(true);

        $rules = (new TaxService($taxes))->parseRules([['country' => 'fr', 'id_tax' => 1, 'behavior' => 'combine', 'zipcode' => '20000-20999']]);

        self::assertCount(1, $rules);
        self::assertSame([8, 0, '20000', '20999', 1, 1], [$rules[0]->idCountry, $rules[0]->idState, $rules[0]->zipcodeFrom, $rules[0]->zipcodeTo, $rules[0]->idTax, $rules[0]->behavior]);
    }

    public function testParseRules_NoTax_IsAllowed(): void
    {
        $taxes = $this->createMock(TaxRepository::class);
        $taxes->method('countryId')->willReturn(8);
        $taxes->expects(self::never())->method('taxExists');

        $rules = (new TaxService($taxes))->parseRules([['country' => 'FR', 'id_tax' => 0]]);

        self::assertSame(0, $rules[0]->idTax);
        self::assertSame(0, $rules[0]->behavior);
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('invalidRules')]
    public function testParseRules_InvalidRow_IsRefusedWithItsPath(array $row, string $message): void
    {
        $taxes = $this->createMock(TaxRepository::class);
        $taxes->method('countryId')->willReturnCallback(static fn (string $iso): ?int => 'FR' === $iso ? 8 : null);
        $taxes->method('stateId')->willReturn(null);
        $taxes->method('taxExists')->willReturn(false);

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        (new TaxService($taxes))->parseRules([$row]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidRules(): array
    {
        return [
            'unknown country' => [['country' => 'XX', 'id_tax' => 1], 'rules[0].country: unknown country ISO code "XX"'],
            'unknown state' => [['country' => 'FR', 'state' => 'ZZ', 'id_tax' => 1], 'rules[0].state: no state "ZZ" in FR'],
            'unknown tax' => [['country' => 'FR', 'id_tax' => 99], 'rules[0].id_tax: no tax #99'],
            'tax as text' => [['country' => 'FR', 'id_tax' => 'TVA'], 'rules[0].id_tax'],
            'unknown behavior' => [['country' => 'FR', 'id_tax' => 0, 'behavior' => 'sum'], 'rules[0].behavior must be one of'],
            'unknown field' => [['country' => 'FR', 'id_tax' => 0, 'rate' => 20], 'rules[0]: unknown field rate'],
            'html description' => [['country' => 'FR', 'id_tax' => 0, 'description' => '<b>x</b>'], 'rules[0].description'],
        ];
    }

    public function testParseRules_SecondRuleAfterThisTaxOnly_IsRefusedAsInTheBackOffice(): void
    {
        $taxes = $this->createMock(TaxRepository::class);
        $taxes->method('countryId')->willReturn(8);
        $taxes->method('taxExists')->willReturn(true);

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('rules[1]: rules[0] already gives FR its only tax (this_tax_only).');

        (new TaxService($taxes))->parseRules([['country' => 'FR', 'id_tax' => 1], ['country' => 'FR', 'id_tax' => 2, 'behavior' => 'combine']]);
    }

    public function testParseRules_CombinedRulesForOnePlace_AreAccepted(): void
    {
        $taxes = $this->createMock(TaxRepository::class);
        $taxes->method('countryId')->willReturn(8);
        $taxes->method('taxExists')->willReturn(true);

        $rules = (new TaxService($taxes))->parseRules([
            ['country' => 'FR', 'id_tax' => 1, 'behavior' => 'combine'],
            ['country' => 'FR', 'id_tax' => 2, 'behavior' => 'this_tax_only'],
        ]);

        self::assertCount(2, $rules);
    }

    public function testParseRules_PostcodeOutOfTheCountryFormat_IsRefused(): void
    {
        $taxes = $this->createMock(TaxRepository::class);
        $taxes->method('countryId')->willReturn(8);
        $taxes->method('taxExists')->willReturn(true);
        $taxes->method('zipcodeFormat')->with(8)->willReturn('NNNNN');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('rules[0].zipcode: "2A000" is not a postcode of FR (format NNNNN');

        (new TaxService($taxes))->parseRules([['country' => 'FR', 'id_tax' => 1, 'zipcode' => '2A000-20999']]);
    }

    #[DataProvider('zipcodeFormats')]
    public function testMatchesFormat_AsCountryCheckZipCode(string $zipcode, string $format, bool $expected): void
    {
        self::assertSame($expected, TaxService::matchesFormat($zipcode, $format, 'GB'));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function zipcodeFormats(): array
    {
        return [
            'digits' => ['75001', 'NNNNN', true],
            'too short' => ['7500', 'NNNNN', false],
            'letters and space' => ['sw1 1aa', 'LLN NLL', true],
            'country code' => ['GB123', 'CNNN', true],
            'wrong country code' => ['FR123', 'CNNN', false],
        ];
    }
}
