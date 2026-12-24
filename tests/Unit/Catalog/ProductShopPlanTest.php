<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\ProductShopPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProductShopPlanTest extends TestCase
{
    public function testAdditions_ProductsAlreadyOnTheShop_AreSkipped(): void
    {
        $plan = ProductShopPlan::additions([10, 11, 12], [10 => [2], 11 => [1, 2], 12 => [2, 3]], 1);

        self::assertSame([10, 12], $plan['add']);
        self::assertSame([ProductShopPlan::SKIP_ALREADY_ON_SHOP => [11]], $plan['skipped']);
    }

    public function testRemovals_LastShopDefaultShopAndAdvancedStock_AreSkipped(): void
    {
        $plan = ProductShopPlan::removals(
            [10, 11, 12, 13, 14],
            [10 => [1, 2], 11 => [1], 12 => [1, 2], 13 => [1, 2], 14 => [2]],
            [10 => 2, 11 => 1, 12 => 1, 13 => 2, 14 => 2],
            [13],
            1
        );

        self::assertSame([10], $plan['remove']);
        self::assertSame([
            ProductShopPlan::SKIP_NOT_ON_SHOP => [14],
            ProductShopPlan::SKIP_LAST_SHOP => [11],
            ProductShopPlan::SKIP_DEFAULT_SHOP => [12],
            ProductShopPlan::SKIP_ADVANCED_STOCK => [13],
        ], $plan['skipped']);
    }

    /**
     * @param list<int> $onShop
     */
    #[DataProvider('mainCategories')]
    public function testMainCategoryOnShop_SourceSharedOrNot_PicksTheSourceOneThenTheFirstSharedThenHome(int $sourceMain, array $onShop, int $expected): void
    {
        self::assertSame($expected, ProductShopPlan::mainCategoryOnShop($sourceMain, $onShop, 2));
    }

    /**
     * @return iterable<string, array{int, list<int>, int}>
     */
    public static function mainCategories(): iterable
    {
        yield 'source main category on the shop' => [12, [9, 12], 12];
        yield 'first shared category' => [12, [15, 9], 9];
        yield 'none shared: home' => [12, [], 2];
    }

    public function testHomeOnly_NoOtherCategoryOfTheShop_ListsTheProducts(): void
    {
        self::assertSame([10, 11], ProductShopPlan::homeOnly([10, 11, 12], [10 => [], 11 => [2], 12 => [2, 9]], 2));
    }

    public function testHomeJoiners_NoCategoryOfTheShop_ListsTheProducts(): void
    {
        self::assertSame([10], ProductShopPlan::homeJoiners([10, 11, 12], [11 => [2], 12 => [2, 9]]));
    }

    public function testHomeAlsoShownOn_OtherShopsOfTheProductsWithTheCategory_ListsThemWithoutTheTarget(): void
    {
        self::assertSame([3], ProductShopPlan::homeAlsoShownOn([10, 12], [10 => [1, 3], 12 => [4], 11 => [2]], [1, 2, 3], 1));
        self::assertSame([], ProductShopPlan::homeAlsoShownOn([], [10 => [1, 3]], [1, 3], 1));
    }

    public function testJoinersShops_EveryShopOfTheProducts_InIdOrder(): void
    {
        self::assertSame([1, 2, 3], ProductShopPlan::joinersShops([10, 12], [10 => [3, 1], 12 => [2, 3], 11 => [4]]));
    }

    public function testMainCategoryChanges_SourceMainCategoryNotOnTheShop_ListsTheProducts(): void
    {
        self::assertSame([11, 12], ProductShopPlan::mainCategoryChanges([10, 11, 12], [10 => 9, 11 => 15, 12 => 9], [10 => [9], 11 => [9], 12 => []]));
    }
}
