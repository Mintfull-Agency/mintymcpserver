<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration;

use Mintfull\MintyMcpServer\Tests\Integration\Support\McpClient;
use PHPUnit\Framework\Attributes\Group;

/**
 * Writes through the token of a second shop (setup-multistore.php): they change that shop only.
 * run.sh runs this group after the other tests, once the shop is a multistore.
 */
#[Group('multistore')]
final class MultistoreTest extends IntegrationTestCase
{
    /** @var array{id_shop: int, id_customer: int, id_address: int, key: string}|null */
    private static ?array $shop2 = null;
    private static ?McpClient $client2 = null;

    protected function setUp(): void
    {
        if (false === getenv('MCP_SHOP2') || '' === getenv('MCP_SHOP2')) {
            self::markTestSkipped('MCP_SHOP2 is not set: run.sh sets it after setup-multistore.php.');
        }
    }

    public function testToken_OfTheFirstShop_RefusedOnTheSecondShop(): void
    {
        $connectTo = getenv('MCP_SHOP2_CONNECT_TO');
        $client = new McpClient(self::env('MCP_SHOP2_BASE_URL'), self::env('MCP_KEY'), false === $connectTo || '' === $connectTo ? null : $connectTo);

        $answer = $client->post('tools/list', []);

        self::assertArrayNotHasKey('result', $answer, 'tools listed with the token of another shop');
        self::assertStringContainsString('belongs to another shop', self::json($answer));
    }

    /**
     * ps_product is not checked: ObjectModel::getFields() copies the shop fields into it "for retro
     * compatibility", so the core's own product repository writes the price of the edited shop there too.
     */
    public function testProductUpdate_OnTheSecondShop_ChangesItsPriceOnly(): void
    {
        $shop2 = self::shop2()['id_shop'];
        $before1 = self::price(8, 1);
        // Always a new price, so that a kept shop can run the test again.
        $newPrice = self::num(self::price(8, $shop2) + 1.11);

        self::tool('product_update', ['id_product' => 8, 'price_tax_excl' => $newPrice], self::client2());

        self::assertSame($newPrice, self::price(8, $shop2), 'price on the second shop');
        self::assertSame($before1, self::price(8, 1), 'price on the first shop');
    }

    public function testStockSetQuantity_OnTheSecondShop_ChangesItsStockOnly(): void
    {
        $shop2 = self::shop2()['id_shop'];
        $before1 = self::stock(8, 1);
        $target = self::stock(8, $shop2) + 7;

        self::tool('stock_set_quantity', ['product_id' => 8, 'quantity' => $target, 'dry_run' => false], self::client2());

        self::assertSame($target, self::stock(8, $shop2), 'stock on the second shop');
        self::assertSame($before1, self::stock(8, 1), 'stock on the first shop');
        self::assertSame($target, (int) self::tool('stock_get', ['product_id' => 8], self::client2())['quantity'], 'stock_get on the second shop');
    }

    public function testOrderCreate_OnTheSecondShop_OrderAndStockOfThatShop(): void
    {
        $shop2 = self::shop2();
        if (300 !== self::stock(6, $shop2['id_shop'])) {
            self::tool('stock_set_quantity', ['product_id' => 6, 'quantity' => 300, 'dry_run' => false], self::client2());
        }
        $before1 = self::stock(6, 1);

        $idOrder = (int) self::tool('order_create', [
            'id_customer' => $shop2['id_customer'],
            'id_address_delivery' => $shop2['id_address'],
        ] + self::orderArgs([6 => 2]), self::client2())['id_order'];

        $order = self::order($idOrder);
        self::assertSame([(string) $shop2['id_shop'], (string) $shop2['id_customer']], [$order['id_shop'], $order['id_customer']], 'shop and customer of the order');
        self::assertSame((string) $shop2['id_shop'], self::one('SELECT id_shop FROM ps_cart WHERE id_cart = ?', [(int) $order['id_cart']])['id_shop'], 'shop of the cart');
        self::assertSame(298, self::stock(6, $shop2['id_shop']), 'stock on the second shop');
        self::assertSame($before1, self::stock(6, 1), 'stock on the first shop');
    }

    public function testOrderCreate_CustomerOfTheFirstShop_Refused(): void
    {
        $orders = self::countRows('ps_orders');

        $refusal = self::toolRefusal('order_create', self::orderArgs([6 => 1]), self::client2());

        self::assertStringContainsString('does not exist in this shop', $refusal);
        self::assertSame($orders, self::countRows('ps_orders'), 'orders after the refusal');
    }

    public function testOrderGet_OrderOfTheFirstShop_NotFoundOnTheSecondShop(): void
    {
        $idOrder = self::newOrder([6 => 1]);

        $refusal = self::toolRefusal('order_get', ['id_order' => $idOrder], self::client2());

        self::assertStringContainsString('does not exist in this shop', $refusal);
    }

    public function testFeatureValueCreate_FeatureOfEveryShop_NeedsAllShops(): void
    {
        $values = self::countRows('ps_feature_value WHERE id_feature = 1');
        $args = ['feature_id' => 1, 'value' => 'ci-' . bin2hex(random_bytes(4))];

        $refusal = self::toolRefusal('feature_value_create', $args, self::client2());

        self::assertStringContainsString('all_shops', $refusal);
        self::assertSame($values, self::countRows('ps_feature_value WHERE id_feature = 1'), 'values after the refusal');

        self::tool('feature_value_create', $args + ['all_shops' => true], self::client2());
        self::assertSame($values + 1, self::countRows('ps_feature_value WHERE id_feature = 1'), 'values with all_shops');
    }

    /**
     * @return array{id_shop: int, id_customer: int, id_address: int, key: string}
     */
    private static function shop2(): array
    {
        if (null === self::$shop2) {
            $data = json_decode(self::env('MCP_SHOP2'), true, 512, JSON_THROW_ON_ERROR);
            self::$shop2 = [
                'id_shop' => (int) $data['id_shop'],
                'id_customer' => (int) $data['id_customer'],
                'id_address' => (int) $data['id_address'],
                'key' => (string) $data['key'],
            ];
        }

        return self::$shop2;
    }

    private static function client2(): McpClient
    {
        $connectTo = getenv('MCP_SHOP2_CONNECT_TO');

        return self::$client2 ??= new McpClient(
            self::env('MCP_SHOP2_BASE_URL'),
            self::shop2()['key'],
            false === $connectTo || '' === $connectTo ? null : $connectTo
        );
    }

    private static function price(int $idProduct, int $idShop): float
    {
        return self::num(self::one('SELECT price FROM ps_product_shop WHERE id_product = ? AND id_shop = ?', [$idProduct, $idShop])['price']);
    }
}
