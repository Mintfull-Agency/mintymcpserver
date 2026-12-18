<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;

/**
 * Writes through the token of a second shop, in the group of the first one (stock and customers not
 * shared): they change that shop only.
 */
#[Group('multistore')]
final class MultistoreTest extends MultistoreTestCase
{
    public function testToken_OfTheFirstShop_RefusedOnTheSecondShop(): void
    {
        $answer = self::clientOf('second', self::env('MCP_KEY'))->post('tools/list', []);

        self::assertArrayNotHasKey('result', $answer, 'tools listed with the token of another shop');
        self::assertStringContainsString('belongs to another shop', self::json($answer));
    }

    /**
     * ps_product is not checked: ObjectModel::getFields() copies the shop fields into it "for retro
     * compatibility", so the core's own product repository writes the price of the edited shop there too.
     */
    public function testProductUpdate_OnTheSecondShop_ChangesItsPriceOnly(): void
    {
        $shop2 = self::shop('second')['id_shop'];
        $before1 = self::price(8, 1);
        // Always a new price, so that a kept shop can run the test again.
        $newPrice = self::num(self::price(8, $shop2) + 1.11);

        self::tool('product_update', ['id_product' => 8, 'price_tax_excl' => $newPrice], self::clientOf('second'));

        self::assertSame($newPrice, self::price(8, $shop2), 'price on the second shop');
        self::assertSame($before1, self::price(8, 1), 'price on the first shop');
    }

    public function testStockSetQuantity_OnTheSecondShop_ChangesItsStockOnly(): void
    {
        $shop2 = self::shop('second')['id_shop'];
        $before1 = self::stock(8, 1);
        $target = self::stock(8, $shop2) + 7;

        self::tool('stock_set_quantity', ['product_id' => 8, 'quantity' => $target, 'dry_run' => false], self::clientOf('second'));

        self::assertSame($target, self::stock(8, $shop2), 'stock on the second shop');
        self::assertSame($before1, self::stock(8, 1), 'stock on the first shop');
        self::assertSame($target, (int) self::tool('stock_get', ['product_id' => 8], self::clientOf('second'))['quantity'], 'stock_get on the second shop');
    }

    public function testOrderCreate_OnTheSecondShop_OrderAndStockOfThatShop(): void
    {
        $shop2 = self::shop('second');
        if (300 !== self::stock(6, $shop2['id_shop'])) {
            self::tool('stock_set_quantity', ['product_id' => 6, 'quantity' => 300, 'dry_run' => false], self::clientOf('second'));
        }
        $before1 = self::stock(6, 1);

        $idOrder = (int) self::tool('order_create', [
            'id_customer' => $shop2['id_customer'],
            'id_address_delivery' => $shop2['id_address'],
        ] + self::orderArgs([6 => 2]), self::clientOf('second'))['id_order'];

        $order = self::order($idOrder);
        self::assertSame([(string) $shop2['id_shop'], (string) $shop2['id_customer']], [$order['id_shop'], $order['id_customer']], 'shop and customer of the order');
        self::assertSame((string) $shop2['id_shop'], self::one('SELECT id_shop FROM ps_cart WHERE id_cart = ?', [(int) $order['id_cart']])['id_shop'], 'shop of the cart');
        self::assertSame(298, self::stock(6, $shop2['id_shop']), 'stock on the second shop');
        self::assertSame($before1, self::stock(6, 1), 'stock on the first shop');
    }

    public function testOrderCreate_CustomerOfTheFirstShop_Refused(): void
    {
        $orders = self::countRows('ps_orders');

        $refusal = self::toolRefusal('order_create', self::orderArgs([6 => 1]), self::clientOf('second'));

        self::assertStringContainsString('does not exist in this shop', $refusal);
        self::assertSame($orders, self::countRows('ps_orders'), 'orders after the refusal');
    }

    public function testOrderGet_OrderOfTheFirstShop_NotFoundOnTheSecondShop(): void
    {
        $idOrder = self::newOrder([6 => 1]);

        $refusal = self::toolRefusal('order_get', ['id_order' => $idOrder], self::clientOf('second'));

        self::assertStringContainsString('does not exist in this shop', $refusal);
    }

    public function testFeatureValueCreate_FeatureOfEveryShop_NeedsAllShops(): void
    {
        $values = self::countRows('ps_feature_value WHERE id_feature = 1');
        $args = ['feature_id' => 1, 'value' => 'ci-' . bin2hex(random_bytes(4))];

        $refusal = self::toolRefusal('feature_value_create', $args, self::clientOf('second'));

        self::assertStringContainsString('all_shops', $refusal);
        self::assertSame($values, self::countRows('ps_feature_value WHERE id_feature = 1'), 'values after the refusal');

        self::tool('feature_value_create', $args + ['all_shops' => true], self::clientOf('second'));
        self::assertSame($values + 1, self::countRows('ps_feature_value WHERE id_feature = 1'), 'values with all_shops');
    }

    private static function price(int $idProduct, int $idShop): float
    {
        return self::num(self::one('SELECT price FROM ps_product_shop WHERE id_product = ? AND id_shop = ?', [$idProduct, $idShop])['price']);
    }
}
