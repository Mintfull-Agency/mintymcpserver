<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration;

/**
 * Refunds and returns: credit slips, refunded quantities and amounts, stock.
 */
final class OrderRefundTest extends IntegrationTestCase
{
    public static function setUpBeforeClass(): void
    {
        self::resetMugStock();
    }

    public function testOrderRefundPartial_OrderNotDelivered_WritesTheSlipAndPutsTheQuantityBackInStock(): void
    {
        $idOrder = self::newOrder([6 => 2]);
        $line = self::detail($idOrder, 6);
        $before = self::stock(6);
        $args = [
            'id_order' => $idOrder,
            'lines' => [['id_order_detail' => (int) $line['id_order_detail'], 'quantity' => 1, 'amount' => 5]],
            'shipping_amount' => 2,
        ];
        self::tool('order_refund_partial', $args); // dry_run by default
        self::assertSame(0, self::countRows('ps_order_slip WHERE id_order = ?', [$idOrder]), 'credit slips after a dry run');
        self::assertSame($before, self::stock(6), 'stock after a dry run');

        self::tool('order_refund_partial', ['dry_run' => false] + $args);
        $slip = self::one('SELECT * FROM ps_order_slip WHERE id_order = ?', [$idOrder]);
        self::assertSame([5.0, 2.0], [self::num($slip['total_products_tax_incl']), self::num($slip['total_shipping_tax_incl'])], 'credit slip products and shipping');
        $slipLine = self::one('SELECT product_quantity, amount_tax_incl FROM ps_order_slip_detail WHERE id_order_slip = ?', [(int) $slip['id_order_slip']]);
        self::assertSame(['1', 5.0], [$slipLine['product_quantity'], self::num($slipLine['amount_tax_incl'])], 'credit slip line');
        $line = self::detail($idOrder, 6);
        self::assertSame(['1', 5.0], [$line['product_quantity_refunded'], self::num($line['total_refunded_tax_incl'])], 'refunded quantity and amount of the line');
        // Not delivered: the refunded quantity goes back in stock.
        self::assertSame($before + 1, self::stock(6), 'stock after the refund of an order not delivered');
    }

    public function testOrderRefundStandard_OneLineAndShipping_RefundsThemAtTheirPriceAndRestocks(): void
    {
        $idOrder = self::newOrder([6 => 1, 7 => 2]);
        $line = self::detail($idOrder, 7);
        $before = [6 => self::stock(6), 7 => self::stock(7)];
        self::tool('order_refund_standard', [
            'id_order' => $idOrder,
            'lines' => [['id_order_detail' => (int) $line['id_order_detail'], 'quantity' => 2]],
            'refund_shipping' => true,
            'dry_run' => false,
        ]);

        $slip = self::one('SELECT * FROM ps_order_slip WHERE id_order = ?', [$idOrder]);
        self::assertSame(
            [self::num(2 * (float) $line['unit_price_tax_incl']), self::num(self::order($idOrder)['total_shipping_tax_incl'])],
            [self::num($slip['total_products_tax_incl']), self::num($slip['total_shipping_tax_incl'])],
            'credit slip products and shipping'
        );
        self::assertSame('2', self::detail($idOrder, 7)['product_quantity_refunded'], 'refunded quantity');
        self::assertSame('0', self::detail($idOrder, 6)['product_quantity_refunded'], 'line not refunded');
        self::assertSame([6 => $before[6], 7 => $before[7] + 2], [6 => self::stock(6), 7 => self::stock(7)], 'stock after a standard refund');
    }

    public function testOrderReturnProducts_DeliveredOrder_RestocksOnlyWhenAsked(): void
    {
        $idOrder = self::newOrder([6 => 1, 7 => 1]);
        self::tool('order_update', ['id_order' => $idOrder, 'id_order_state' => self::DELIVERED]);
        self::assertSame((string) self::DELIVERED, self::order($idOrder)['current_state'], 'order delivered');
        $before = [6 => self::stock(6), 7 => self::stock(7)];
        foreach ([6 => true, 7 => false] as $idProduct => $restock) {
            self::tool('order_return_products', [
                'id_order' => $idOrder,
                'lines' => [['id_order_detail' => (int) self::detail($idOrder, $idProduct)['id_order_detail'], 'quantity' => 1]],
                'restock' => $restock,
                'dry_run' => false,
            ]);
        }

        self::assertSame(2, self::countRows('ps_order_slip WHERE id_order = ?', [$idOrder]), 'one credit slip per return');
        $restocked = self::detail($idOrder, 6);
        self::assertSame(['1', '1'], [$restocked['product_quantity_return'], $restocked['product_quantity_reinjected']], 'returned and restocked line');
        $kept = self::detail($idOrder, 7);
        self::assertSame(['1', '0'], [$kept['product_quantity_return'], $kept['product_quantity_reinjected']], 'returned line not restocked');
        self::assertSame([6 => $before[6] + 1, 7 => $before[7]], [6 => self::stock(6), 7 => self::stock(7)], 'stock after the returns');
    }
}
