<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Support\Args;
use PHPUnit\Framework\TestCase;

final class ArgsTest extends TestCase
{
    public function testInt_NumericString_IsAccepted(): void
    {
        self::assertSame(12, (new Args(['id' => '12']))->requireInt('id', 1));
    }

    public function testInt_OutOfRange_Throws(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        (new Args(['id' => 0]))->requireInt('id', 1);
    }

    public function testInt_Float_Throws(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        (new Args(['id' => 1.5]))->requireInt('id');
    }

    public function testBool_StringValues_AreConverted(): void
    {
        $args = new Args(['a' => 'true', 'b' => '0']);

        self::assertTrue($args->bool('a'));
        self::assertFalse($args->bool('b'));
    }

    public function testDate_InvalidCalendarDate_Throws(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        (new Args(['d' => '2026-02-30']))->date('d');
    }

    public function testDateTime_DayOnlyWithEndOfDay_ReturnsLastSecond(): void
    {
        self::assertSame('2026-11-30 23:59:59', (new Args(['d' => '2026-11-30']))->dateTime('d', true));
    }

    public function testDateTime_WithOffset_IsConvertedToTheShopTimeZone(): void
    {
        $timeZone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');
        try {
            self::assertSame('2026-12-01 01:00:00', (new Args(['d' => '2026-12-01T00:00:00Z']))->dateTime('d'));
            self::assertSame('2026-12-01 01:00:00', (new Args(['d' => '2026-12-01T00:00:00.000Z']))->dateTime('d'));
            self::assertSame('2026-11-30 23:00:00', (new Args(['d' => '2026-12-01T00:00:00+02:00']))->dateTime('d'));
            self::assertSame('2026-12-01 00:00:00', (new Args(['d' => '2026-12-01T00:00:00']))->dateTime('d'));
        } finally {
            date_default_timezone_set($timeZone);
        }
    }

    public function testIntList_WithNegative_Throws(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        (new Args(['ids' => [1, -2]]))->intList('ids');
    }

    public function testLimit_Missing_ReturnsDefault(): void
    {
        self::assertSame(20, (new Args([]))->limit());
    }

    public function testRequireEnum_Missing_Throws(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        (new Args([]))->requireEnum('dimension', ['a', 'b']);
    }
}
