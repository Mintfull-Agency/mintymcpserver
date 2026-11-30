<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Admin;

use Mintfull\MintyMcpServer\Admin\AdminDate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdminDateTest extends TestCase
{
    public function testFormat_Date_DayMonthYearHoursMinutes(): void
    {
        self::assertSame('03/11/2026 09:05', AdminDate::format(new \DateTimeImmutable('2026-11-03 09:05:41')));
    }

    public function testFormat_Null_StaysNull(): void
    {
        self::assertNull(AdminDate::format(null));
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function provideDatabaseValues(): iterable
    {
        yield 'datetime column' => ['2026-11-21 14:05:09', '21/11/2026 14:05'];
        yield 'empty' => ['', null];
        yield 'null' => [null, null];
        yield 'not a date, kept as is' => ['yesterday', 'yesterday'];
    }

    #[DataProvider('provideDatabaseValues')]
    public function testFromDatabase_Value_FormattedOrKept(?string $value, ?string $expected): void
    {
        self::assertSame($expected, AdminDate::fromDatabase($value));
    }
}
