<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Repository\StatsRepository;
use Mintfull\MintyMcpServer\Service\StatsService;
use PHPUnit\Framework\TestCase;

final class StatsServiceTest extends TestCase
{
    public function testPeriod_NoDates_IsThirtyDaysEndingToday(): void
    {
        [$from, $to, $days] = StatsService::period(null, null);

        self::assertSame(30, $days);
        self::assertSame((new \DateTimeImmutable('today'))->format('Y-m-d') . ' 23:59:59', $to);
        self::assertStringEndsWith('00:00:00', $from);
    }

    public function testPeriod_Reversed_Throws(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        StatsService::period('2026-12-01', '2026-11-01');
    }

    public function testPeriod_TooLong_Throws(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        StatsService::period('2020-01-01', '2026-01-01');
    }

    public function testTimeseries_Daily_FillsDaysWithoutOrders(): void
    {
        $repository = $this->createStub(StatsRepository::class);
        $repository->method('timeseries')->willReturn([
            ['period' => '2026-11-02', 'orders' => 2, 'revenue_tax_excl' => '100', 'revenue_tax_incl' => '120', 'customers' => 1],
        ]);

        $result = (new StatsService($repository))->timeseries('2026-11-01', '2026-11-03', 'day', 1);

        self::assertSame(['2026-11-01', '2026-11-02', '2026-11-03'], array_column($result['series'], 'period'));
        self::assertSame(50.0, $result['series'][1]['average_order_tax_excl']);
        self::assertSame(0, $result['series'][0]['orders']);
    }

    public function testSummary_ComparesWithPreviousPeriodOfSameLength(): void
    {
        $repository = $this->createMock(StatsRepository::class);
        $repository->method('salesTotals')->willReturnOnConsecutiveCalls(
            ['orders' => 4, 'revenue_tax_excl' => '200', 'customers' => 3],
            ['orders' => 2, 'revenue_tax_excl' => '100', 'customers' => 2]
        );

        $result = (new StatsService($repository))->summary('2026-11-11', '2026-11-20', true, 1);

        self::assertSame('2026-11-01', $result['previous_period']['from']);
        self::assertSame('2026-11-10', $result['previous_period']['to']);
        self::assertSame(100.0, $result['evolution_percent']['revenue_tax_excl']);
        self::assertSame(50.0, $result['kpis']['average_order_tax_excl']);
    }
}
