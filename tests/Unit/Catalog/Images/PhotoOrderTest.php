<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog\Images;

use Mintfull\MintyMcpServer\Catalog\Images\PhotoOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhotoOrderTest extends TestCase
{
    public function testReorder_PhotosOfAnotherShop_KeepTheirSlots(): void
    {
        // 20 and 40 belong to another shop; this shop shows 10, 30 and 50.
        self::assertSame([50, 20, 10, 40, 30], PhotoOrder::reorder([10, 20, 30, 40, 50], [10, 30, 50], [50, 10, 30]));
    }

    public function testReorder_SingleShop_IsTheNewOrder(): void
    {
        self::assertSame([3, 1, 2], PhotoOrder::reorder([1, 2, 3], [1, 2, 3], [3, 1, 2]));
    }

    /**
     * @return iterable<string, array{list<int>, list<int>, bool}>
     */
    public static function orders(): iterable
    {
        yield 'every photo once' => [[1, 2, 3], [3, 2, 1], true];
        yield 'one missing' => [[1, 2, 3], [3, 2], false];
        yield 'one of another product' => [[1, 2, 3], [3, 2, 9], false];
        yield 'a photo twice' => [[1, 2], [1, 1, 2], false];
        yield 'a photo twice, same count' => [[1, 2, 3], [1, 1, 2], false];
    }

    /**
     * @param list<int> $shown
     * @param list<int> $wanted
     */
    #[DataProvider('orders')]
    public function testIsFullOrder_WantedOrder_ListsEveryPhotoOnce(array $shown, array $wanted, bool $expected): void
    {
        self::assertSame($expected, PhotoOrder::isFullOrder($shown, $wanted));
    }
}
