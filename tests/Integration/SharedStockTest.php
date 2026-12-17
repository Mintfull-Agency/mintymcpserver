<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;

/**
 * Stock of a shop whose group shares its stock (setup-multistore.php): one quantity for every shop of
 * the group, in the row of the group (id_shop 0). Changing it here changes it in the other shop too,
 * which the module refuses without all_shops; orders take it from that row.
 */
#[Group('multistore')]
final class SharedStockTest extends MultistoreTestCase
{
    public function testStockGet_ShopOfAGroupSharingItsStock_NamesTheOtherShop(): void
    {
        $shared = self::shop('shared');

        $stock = self::tool('stock_get', ['product_id' => 8], self::clientOf('shared'));

        self::assertSame([['id' => $shared['other_shop'], 'name' => 'Shared stock B']], $stock['stock_shared_with_shops'] ?? null, 'shops sharing the stock');
        self::assertSame(self::groupStock(8), (int) $stock['quantity'], 'quantity of the group');
    }

    public function testStockSetQuantity_SharedStock_NeedsAllShops(): void
    {
        $before = self::groupStock(8);
        $before1 = self::stock(8, 1);
        $args = ['product_id' => 8, 'quantity' => $before + 5];

        $preview = self::tool('stock_set_quantity', $args + ['dry_run' => true], self::clientOf('shared'));
        self::assertTrue($preview['all_shops_required'] ?? null, 'all_shops_required of the dry run');

        $refusal = self::toolRefusal('stock_set_quantity', $args + ['dry_run' => false], self::clientOf('shared'));
        self::assertStringContainsString('is shared with Shared stock B', $refusal);
        self::assertSame($before, self::groupStock(8), 'stock of the group after the refusal');

        self::tool('stock_set_quantity', $args + ['dry_run' => false, 'all_shops' => true], self::clientOf('shared'));
        self::assertSame($before + 5, self::groupStock(8), 'stock of the group with all_shops');
        self::assertSame($before1, self::stock(8, 1), 'stock of the first shop');
    }

    public function testOrderCreate_SharedStock_TakesTheStockOfTheGroup(): void
    {
        $shared = self::shop('shared');
        if (300 !== self::groupStock(6)) {
            self::tool('stock_set_quantity', ['product_id' => 6, 'quantity' => 300, 'dry_run' => false, 'all_shops' => true], self::clientOf('shared'));
        }
        $before1 = self::stock(6, 1);
        $before2 = self::stock(6, self::shop('second')['id_shop']);

        $idOrder = (int) self::tool('order_create', [
            'id_customer' => $shared['id_customer'],
            'id_address_delivery' => $shared['id_address'],
        ] + self::orderArgs([6 => 2]), self::clientOf('shared'))['id_order'];

        self::assertSame((string) $shared['id_shop'], self::order($idOrder)['id_shop'], 'shop of the order');
        self::assertSame(298, self::groupStock(6), 'stock of the group');
        self::assertSame(0, self::countRows('ps_stock_available WHERE id_product = 6 AND id_shop = ?', [$shared['id_shop']]), 'rows of the shop itself');
        self::assertSame([$before1, $before2], [self::stock(6, 1), self::stock(6, self::shop('second')['id_shop'])], 'stock of the shops of the other group');
    }

    /**
     * The quantity of a product without combinations in the group sharing its stock.
     */
    private static function groupStock(int $idProduct): int
    {
        return (int) self::one(
            'SELECT quantity FROM ps_stock_available WHERE id_product = ? AND id_product_attribute = 0 AND id_shop = 0 AND id_shop_group = ?',
            [$idProduct, self::shop('shared')['id_shop_group'] ?? 0]
        )['quantity'];
    }
}
