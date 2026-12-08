<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Shipping;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Shipping\RangeGrid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RangeGridTest extends TestCase
{
    public function testParse_PriceFillsUnlistedZones_SortedByFrom(): void
    {
        $ranges = RangeGrid::parse([
            ['from' => 2, 'to' => '10', 'prices' => [['id_zone' => 9, 'price' => 12]], 'price' => 7.5],
            ['from' => 0, 'to' => 2, 'price' => 5],
        ], [1, 9]);

        self::assertSame([
            ['from' => 0.0, 'to' => 2.0, 'prices' => [1 => 5.0, 9 => 5.0]],
            ['from' => 2.0, 'to' => 10.0, 'prices' => [1 => 7.5, 9 => 12.0]],
        ], $ranges);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function provideInvalidGrids(): iterable
    {
        yield 'empty' => [[], 'non-empty list'];
        yield 'not a list' => [['from' => 0], 'non-empty list'];
        yield 'to not above from' => [[['from' => 5, 'to' => 5, 'price' => 1]], 'must be greater'];
        yield 'negative cost' => [[['from' => 0, 'to' => 5, 'price' => -1]], 'between 0'];
        yield 'not a number' => [[['from' => 0, 'to' => 'ten', 'price' => 1]], 'must be a number'];
        yield 'zone missing' => [[['from' => 0, 'to' => 5, 'prices' => [['id_zone' => 1, 'price' => 3]]]], 'no cost for zone(s) 9'];
        yield 'zone not served' => [[['from' => 0, 'to' => 5, 'price' => 3, 'prices' => [['id_zone' => 4, 'price' => 3]]]], 'does not serve zone 4'];
        yield 'zone twice' => [[['from' => 0, 'to' => 5, 'price' => 3, 'prices' => [['id_zone' => 1, 'price' => 3], ['id_zone' => 1, 'price' => 4]]]], 'listed twice'];
        yield 'overlap' => [[['from' => 0, 'to' => 5, 'price' => 3], ['from' => 4, 'to' => 8, 'price' => 3]], 'overlap'];
        yield 'unknown key' => [[['from' => 0, 'to' => 5, 'cost' => 3]], 'unknown key "cost"'];
    }

    #[DataProvider('provideInvalidGrids')]
    public function testParse_InvalidGrid_IsRefusedWithAMessage(mixed $raw, string $message): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        RangeGrid::parse($raw, [1, 9]);
    }

    public function testParse_CarrierWithoutZone_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('serves no zone');

        RangeGrid::parse([['from' => 0, 'to' => 5, 'price' => 3]], []);
    }

    public function testGaps_HolesAndStart_AreListed(): void
    {
        self::assertSame(['0-1', '5-6'], RangeGrid::gaps([
            ['from' => 1, 'to' => 5, 'prices' => []],
            ['from' => 6, 'to' => 9, 'prices' => []],
        ]));
        self::assertSame([], RangeGrid::gaps([['from' => 0, 'to' => 5, 'prices' => []], ['from' => 5, 'to' => 9, 'prices' => []]]));
    }

    public function testCompare_DryRun_ShowsBeforeAfterNewAndRemovedRanges(): void
    {
        $before = [
            ['from' => 0.0, 'to' => 2.0, 'prices' => [1 => 5.0, 9 => 8.0]],
            ['from' => 2.0, 'to' => 10.0, 'prices' => [1 => 7.0, 9 => 11.0]],
        ];
        $after = [
            ['from' => 0.0, 'to' => 2.0, 'prices' => [1 => 5.0, 9 => 9.0]],
            ['from' => 2.0, 'to' => 20.0, 'prices' => [1 => 7.0, 9 => 11.0]],
        ];

        $grid = RangeGrid::compare($before, $after, [1 => 'Europe', 9 => 'France']);

        self::assertSame(3, $grid['changed_costs']);
        self::assertFalse($grid['ranges'][0]['new_range']);
        self::assertSame(['id_zone' => 9, 'zone' => 'France', 'before' => 8.0, 'after' => 9.0], $grid['ranges'][0]['zones'][1]);
        self::assertTrue($grid['ranges'][1]['new_range']);
        self::assertSame(null, $grid['ranges'][1]['zones'][0]['before']);
        self::assertSame([['from' => 2.0, 'to' => 10.0, 'prices' => [
            ['id_zone' => 1, 'zone' => 'Europe', 'price' => 7.0],
            ['id_zone' => 9, 'zone' => 'France', 'price' => 11.0],
        ]]], $grid['removed_ranges']);
    }
}
