<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Sales;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Repository\StatsRepository;
use Mintfull\MintyMcpServer\Sales\InsightsRepository;
use Mintfull\MintyMcpServer\Sales\InsightsService;
use Mintfull\MintyMcpServer\Sales\StatsModules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

final class InsightsServiceTest extends TestCase
{
    private InsightsRepository&MockObject $repository;
    private StatsRepository&Stub $stats;
    private StatsModules&Stub $modules;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(InsightsRepository::class);
        $this->stats = $this->createStub(StatsRepository::class);
        $this->modules = $this->createStub(StatsModules::class);
        $this->modules->method('minWordLength')->willReturn(3);
    }

    public function testSearchTerms_ModuleNotInstalled_IsRefusedWithAClearMessage(): void
    {
        $this->modules->method('isInstalled')->willReturn(false);
        $this->repository->expects(self::never())->method('searchTerms');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('statssearch');

        $this->service()->searchTerms(null, null, 1, false, 1, 20, 0);
    }

    public function testSearchTerms_ModuleInstalledButDisabled_GivesTheHistoryWithANote(): void
    {
        $this->modules->method('isInstalled')->willReturn(true);
        $this->modules->method('isActive')->willReturn(false);
        $this->repository->expects(self::once())->method('searchTerms')->willReturn(['rows' => [], 'total' => 0]);

        $result = $this->service()->searchTerms(null, null, 1, false, 1, 20, 0);

        self::assertFalse($result['searches_recorded']);
        self::assertStringContainsString('disabled', (string) $result['note']);
    }

    public function testSearchTerms_ModuleActive_ReadsWithTheShopMinimumWordLength(): void
    {
        $this->modules->method('isInstalled')->willReturn(true);
        $this->modules->method('isActive')->willReturn(true);
        $this->repository->expects(self::once())->method('searchTerms')
            ->with('2026-11-01 00:00:00', '2026-11-20 23:59:59', 1, 3, 2, true, 20, 0)
            ->willReturn(['rows' => [['keywords' => 'mug noir', 'searches' => '4', 'results' => '0', 'last_searched' => '2026-11-19 10:00:00']], 'total' => 1]);

        $result = $this->service()->searchTerms('2026-11-01', '2026-11-20', 2, true, 1, 20, 0);

        self::assertSame([['keywords' => 'mug noir', 'searches' => 4, 'results' => 0, 'last_searched' => '2026-11-19 10:00:00']], $result['terms']);
        self::assertSame(20, $result['period']['days']);
        self::assertTrue($result['searches_recorded']);
        self::assertArrayNotHasKey('note', $result);
    }

    public function testViewedNotSold_NoStatsdataAndNoSavedViews_IsRefused(): void
    {
        $this->modules->method('isInstalled')->willReturn(false);
        $this->repository->method('hasPageViews')->willReturn(false);
        $this->repository->expects(self::never())->method('viewedProducts');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('statsdata');

        $this->service()->viewedNotSold(null, null, 1, false, null, 1, 1, 20, 0);
    }

    /**
     * @param array{0: bool, 1: bool, 2: bool} $state installed, active, page views saved
     */
    #[DataProvider('recordingStates')]
    public function testViewedNotSold_RecordingState_IsReported(array $state, bool $recording): void
    {
        $this->modules->method('isInstalled')->willReturn($state[0]);
        $this->modules->method('isActive')->willReturn($state[1]);
        $this->modules->method('pageViewsSaved')->willReturn($state[2]);
        $this->repository->method('hasPageViews')->willReturn(true);
        $this->repository->method('viewedProducts')->willReturn(['rows' => [], 'total' => 0]);

        $result = $this->service()->viewedNotSold(null, null, 1, false, null, 1, 1, 20, 0);

        self::assertSame($recording, $result['page_views_recorded']);
        self::assertSame(!$recording, isset($result['note']));
    }

    /**
     * @return array<string, array{array{bool, bool, bool}, bool}>
     */
    public static function recordingStates(): array
    {
        return [
            'recording' => [[true, true, true], true],
            'page views setting off' => [[true, true, false], false],
            'module disabled' => [[true, false, true], false],
            'uninstalled, old views kept' => [[false, false, false], false],
        ];
    }

    public function testViewedNotSold_Rows_GiveTheConversionRate(): void
    {
        $this->modules->method('isInstalled')->willReturn(true);
        $this->modules->method('isActive')->willReturn(true);
        $this->modules->method('pageViewsSaved')->willReturn(true);
        $this->repository->method('viewedProducts')->willReturn(['rows' => [
            ['id_product' => '5', 'name' => 'Mug', 'reference' => 'MUG', 'active' => '1', 'page_views' => '200', 'quantity_sold' => '3',
                'revenue_tax_excl' => '30.004', 'quantity' => '12'],
        ], 'total' => 1]);

        $result = $this->service()->viewedNotSold(null, null, 1, true, null, 1, 1, 20, 0);

        self::assertSame(0.015, $result['products'][0]['conversion_rate']);
        self::assertSame(30.0, $result['products'][0]['revenue_tax_excl']);
    }

    public function testUnsold_OnlyOneDate_IsRefused(): void
    {
        $this->repository->expects(self::never())->method('unsoldProducts');

        $this->expectException(InvalidArgumentsException::class);

        $this->service()->unsold('2026-11-01', null, 1, null, 1, 1, 20, 0);
    }

    public function testUnsold_NoPeriod_MeansNeverSold(): void
    {
        $this->repository->expects(self::once())->method('unsoldProducts')
            ->with(null, null, 1, 1, 1, null, 20, 0)
            ->willReturn(['rows' => [
                ['id_product' => '5', 'name' => 'Mug', 'reference' => 'MUG', 'quantity' => '12', 'price' => '10', 'wholesale_price' => '0.000000',
                    'stock_value' => null, 'date_add' => '2025-01-01 00:00:00', 'last_sold' => null],
            ], 'total' => 1, 'stock_value' => 0.0]);

        $result = $this->service()->unsold(null, null, 1, null, 1, 1, 20, 0);

        self::assertNull($result['period']);
        self::assertNull($result['products'][0]['wholesale_price']);
        self::assertNull($result['products'][0]['stock_value_tax_excl']);
        self::assertNull($result['products'][0]['last_sold']);
    }

    public function testCategoryKpis_Counts_GiveTheAverageAndTheTopByRevenue(): void
    {
        $this->repository->method('categoryCounts')->willReturn(['categories' => 4, 'disabled' => 1, 'empty' => 2, 'without_description' => 3, 'product_links' => 10]);
        $this->repository->method('categorySample')->willReturn([['id_category' => '9', 'name' => 'Old', 'active' => '0']]);
        $this->repository->method('largestCategories')->willReturn([['id_category' => '3', 'name' => 'Mugs', 'products' => '8']]);
        $this->stats->method('topCategories')->willReturn([['id_category' => '3', 'name' => 'Mugs', 'revenue_tax_excl' => '99.999', 'quantity' => '9', 'orders' => '4']]);

        $result = $this->service()->categoryKpis(null, null, 1, 1);

        self::assertSame(2.5, $result['products_per_category']);
        self::assertSame([['category_id' => 9, 'name' => 'Old']], $result['empty_sample']);
        self::assertSame(8, $result['largest'][0]['products']);
        self::assertSame(100.0, $result['top_by_revenue']['categories'][0]['revenue_tax_excl']);
    }

    public function testCategoryKpis_NoCategory_AverageIsZero(): void
    {
        $this->repository->method('categoryCounts')->willReturn(['categories' => 0, 'disabled' => 0, 'empty' => 0, 'without_description' => 0, 'product_links' => 0]);
        $this->repository->method('categorySample')->willReturn([]);
        $this->repository->method('largestCategories')->willReturn([]);
        $this->stats->method('topCategories')->willReturn([]);

        self::assertSame(0.0, $this->service()->categoryKpis(null, null, 1, 1)['products_per_category']);
    }

    private function service(): InsightsService
    {
        return new InsightsService($this->repository, $this->stats, $this->modules);
    }
}
