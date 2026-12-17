<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration;

/**
 * The order writes that default to writing (order_update, order_add_payment, order_add_discount).
 */
final class OrderUpdateTest extends IntegrationTestCase
{
    public static function setUpBeforeClass(): void
    {
        self::resetMugStock();
    }

    public function testOrderWrites_DryRun_ChangeNothingUntilTheRealCall(): void
    {
        $idOrder = self::newOrder([6 => 1]);
        $before = self::state($idOrder);
        self::tool('order_update', ['id_order' => $idOrder, 'id_order_state' => self::DELIVERED, 'dry_run' => true]);
        self::tool('order_add_payment', ['id_order' => $idOrder, 'amount' => 1.5, 'payment_method' => 'Bank wire', 'dry_run' => true]);
        self::tool('order_add_discount', ['id_order' => $idOrder, 'name' => 'it', 'type' => 'percent', 'value' => '10', 'dry_run' => true]);

        self::assertSame($before, self::state($idOrder), 'status, history, payments and discounts after the dry runs');

        // The real change: checks too that the state read before was not empty by mistake.
        self::tool('order_update', ['id_order' => $idOrder, 'id_order_state' => self::DELIVERED]);
        self::assertSame([(string) self::DELIVERED, $before[1] + 1], array_slice(self::state($idOrder), 0, 2), 'status and history after the real change');
    }

    /**
     * Status, history, payments and discounts of an order.
     *
     * @return array{0: string|null, 1: int, 2: int, 3: int}
     */
    private static function state(int $idOrder): array
    {
        return [
            self::order($idOrder)['current_state'],
            self::countRows('ps_order_history WHERE id_order = ?', [$idOrder]),
            self::countRows('ps_order_payment WHERE order_reference = (SELECT reference FROM ps_orders WHERE id_order = ?)', [$idOrder]),
            self::countRows('ps_order_cart_rule WHERE id_order = ?', [$idOrder]),
        ];
    }
}
