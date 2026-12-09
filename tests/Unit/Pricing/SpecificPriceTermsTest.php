<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Pricing;

use Mintfull\MintyMcpServer\Pricing\SpecificPriceTerms;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpecificPriceTermsTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function provideRows(): iterable
    {
        yield 'same buyers, dates inside' => [['from' => '2027-01-05 00:00:00', 'to' => '2027-01-10 23:59:59'], true];
        yield 'same buyers, no dates' => [['from' => '0000-00-00 00:00:00', 'to' => '0000-00-00 00:00:00'], true];
        yield 'same buyers, ends the day it starts' => [['from' => '2026-12-01 00:00:00', 'to' => '2027-01-01 00:00:00'], true];
        yield 'same buyers, ended before' => [['from' => '2026-12-01 00:00:00', 'to' => '2026-12-31 23:59:59'], false];
        yield 'same buyers, starts after' => [['from' => '2027-01-16 00:00:00', 'to' => '0000-00-00 00:00:00'], false];
        yield 'other group' => [['id_group' => 3], false];
        yield 'other quantity tier' => [['from_quantity' => 5], false];
        yield 'every shop, not this one' => [['id_shop' => 0], false];
        yield 'other currency' => [['id_currency' => 2], false];
        yield 'other country' => [['id_country' => 8], false];
        yield 'one customer' => [['id_customer' => 12], false];
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('provideRows')]
    public function testOverlaps_ExistingRow_OnlyWhenSameBuyersQuantityAndTime(array $changes, bool $expected): void
    {
        $row = $changes + [
            'id_shop' => '1', 'id_currency' => '0', 'id_country' => '0', 'id_group' => '0', 'id_customer' => '0', 'from_quantity' => '1',
            'from' => '0000-00-00 00:00:00', 'to' => '0000-00-00 00:00:00',
        ];

        self::assertSame($expected, self::terms('2027-01-01 00:00:00', '2027-01-15 23:59:59')->overlaps($row));
    }

    public function testOverlaps_OpenEndedTerms_MeetAnyLaterRow(): void
    {
        $row = ['id_shop' => 1, 'id_currency' => 0, 'id_country' => 0, 'id_group' => 0, 'id_customer' => 0, 'from_quantity' => 1, 'from' => '2030-01-01 00:00:00', 'to' => '2030-02-01 00:00:00'];

        self::assertTrue(self::terms('', '')->overlaps($row));
        self::assertFalse(self::terms('', '2029-12-31 23:59:59')->overlaps($row));
    }

    public function testDate_ZeroDate_IsOpenEnded(): void
    {
        self::assertSame('', SpecificPriceTerms::date('0000-00-00 00:00:00'));
        self::assertSame('', SpecificPriceTerms::date(null));
        self::assertSame('2027-01-01 00:00:00', SpecificPriceTerms::date('2027-01-01 00:00:00'));
    }

    public function testToArray_OpenDatesAndNoFixedPrice_AreNull(): void
    {
        $array = self::terms('', '')->toArray();

        self::assertNull($array['date_from']);
        self::assertNull($array['date_to']);
        self::assertNull($array['fixed_price_tax_excl']);
        self::assertFalse($array['all_shops']);
        self::assertSame(20.0, $array['reduction']);
    }

    private static function terms(string $from, string $to): SpecificPriceTerms
    {
        return new SpecificPriceTerms(1, 0, 0, 0, 0, 1, SpecificPriceTerms::NO_PRICE, 'percentage', 20.0, true, $from, $to);
    }
}
