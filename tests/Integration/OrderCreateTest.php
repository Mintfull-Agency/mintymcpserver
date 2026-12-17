<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration;

/**
 * order_create on a real core: the order stored, its dry run and its idempotency key.
 */
final class OrderCreateTest extends IntegrationTestCase
{
    public static function setUpBeforeClass(): void
    {
        self::resetMugStock();
    }

    public function testOrderCreate_TwoProducts_StoresTheOrderItsPaymentAndTakesTheStock(): void
    {
        $before = [6 => self::stock(6), 7 => self::stock(7)];
        $answer = self::tool('order_create', self::orderArgs([6 => 2, 7 => 1]));
        $idOrder = (int) $answer['id_order'];
        $order = self::order($idOrder);

        self::assertSame(
            [(string) self::CUSTOMER, (string) self::PAID, '1', 'ps_wirepayment'],
            [$order['id_customer'], $order['current_state'], $order['valid'], $order['module']],
            'customer, status, valid, payment module'
        );
        $lines = [];
        $linesTotal = 0.0;
        foreach (self::rows('SELECT product_id, product_quantity, total_price_tax_incl FROM ps_order_detail WHERE id_order = ?', [$idOrder]) as $line) {
            $lines[(int) $line['product_id']] = (int) $line['product_quantity'];
            $linesTotal += (float) $line['total_price_tax_incl'];
        }
        ksort($lines);
        self::assertSame([6 => 2, 7 => 1], $lines, 'order lines');
        self::assertSame(self::num($answer['total_paid_tax_incl']), self::num($order['total_paid_tax_incl']), 'total paid stored vs answered');
        self::assertSame(self::paidTotal($order), self::num($order['total_paid_tax_incl']), 'total paid = products + shipping + wrapping - discounts');
        self::assertSame(self::num($linesTotal), self::num($order['total_products_wt']), 'products total = sum of the lines');
        self::assertSame(1, self::countRows('ps_order_history WHERE id_order = ? AND id_order_state = ?', [$idOrder, self::PAID]), 'status history');
        self::assertSame(1, self::countRows('ps_order_payment WHERE order_reference = ?', [(string) $order['reference']]), 'payment recorded');
        self::assertSame([6 => $before[6] - 2, 7 => $before[7] - 1], [6 => self::stock(6), 7 => self::stock(7)], 'available stock after the order');
    }

    public function testOrderCreate_DryRun_WritesNothingAndPreviewsTheTotalsOfTheRealOrder(): void
    {
        $args = self::orderArgs([6 => 1, 7 => 2]);
        $before = self::footprint();
        $preview = self::tool('order_create', $args + ['dry_run' => true]);

        self::assertTrue($preview['dry_run'] ?? null, 'dry run answer');
        self::assertNull($preview['warnings'] ?? null, 'warnings of the dry run (temporary cart not deleted?)');
        // The temporary cart is built then deleted: nothing stays, not even the cart.
        self::assertSame($before, self::footprint(), 'orders, lines, carts and stock after a dry run');
        $lines = array_map(static fn (array $line): array => [(int) $line['id_product'], (int) $line['quantity']], (array) $preview['lines']);
        sort($lines);
        self::assertSame([[6, 1], [7, 2]], $lines, 'previewed lines');

        // The same call for real: the order is the one previewed.
        $order = self::order((int) self::tool('order_create', $args)['id_order']);
        self::assertSame(
            [self::num($preview['total_products_tax_incl']), self::num($preview['total_shipping_tax_incl']), self::num($preview['total_paid_tax_incl'])],
            [self::num($order['total_products_wt']), self::num($order['total_shipping_tax_incl']), self::num($order['total_paid_tax_incl'])],
            'order created vs dry run totals'
        );
    }

    public function testOrderCreate_SameIdempotencyKey_CreatesOneOrderAndRefusesOtherArguments(): void
    {
        $args = self::orderArgs([6 => 1, 7 => 2]);
        $key = bin2hex(random_bytes(16)); // new per run: the test also passes on a kept shop
        $orders = self::countRows('ps_orders');
        $first = self::tool('order_create', $args + ['idempotency_key' => $key]);
        $again = self::tool('order_create', $args + ['idempotency_key' => $key]);

        self::assertSame(
            [$first['id_order'], true, null],
            [$again['id_order'], $again['replayed'] ?? null, $first['replayed'] ?? null],
            'retry with the same key'
        );
        self::assertSame($orders + 1, self::countRows('ps_orders'), 'orders created by two calls with one key');
        $entry = self::one('SELECT id_order FROM ps_mintymcpserver_order_idempotency WHERE key_hash = ?', [hash('sha256', $key)]);
        self::assertSame((string) $first['id_order'], $entry['id_order'], 'idempotency entry');

        // A dry run with a used key tells what the real call would do, and writes nothing.
        $before = self::footprint();
        $preview = self::tool('order_create', $args + ['idempotency_key' => $key, 'dry_run' => true]);
        self::assertSame($first['id_order'], $preview['idempotency_key_used_by'] ?? null, 'dry run with a used key');
        $other = ['products' => [['id_product' => 6, 'quantity' => 3]], 'idempotency_key' => $key] + $args;
        $preview = self::tool('order_create', $other + ['dry_run' => true]);
        self::assertStringContainsString('already used with other arguments', (string) ($preview['idempotency_key'] ?? ''), 'dry run with a used key and other arguments');

        // The same key with other arguments is refused for that reason, and creates nothing, not even a cart.
        self::assertStringContainsString('already used', self::toolRefusal('order_create', $other), 'refusal of the same key with other arguments');
        self::assertSame($before, self::footprint(), 'orders, lines, carts and stock after the dry runs and the refusal');
    }

    /**
     * What an order creation leaves in the database: orders, lines, carts, stock of the mugs.
     *
     * @return array<string, mixed>
     */
    private static function footprint(): array
    {
        $row = self::one('SELECT (SELECT COUNT(*) FROM ps_orders) AS orders, (SELECT COUNT(*) FROM ps_order_detail) AS order_lines, '
            . '(SELECT COUNT(*) FROM ps_cart) AS carts, (SELECT COALESCE(MAX(id_cart), 0) FROM ps_cart) AS last_cart');

        return $row + ['stock' => [self::stock(6), self::stock(7)]];
    }
}
