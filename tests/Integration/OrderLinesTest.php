<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration;

/**
 * Order line tools: listed where the core can edit lines outside the back office (9.0, 9.1), not
 * from 9.2. What this PrestaShop allows comes from ORDER_LINES_EDITABLE, not from the module.
 */
final class OrderLinesTest extends IntegrationTestCase
{
    private const LINE_TOOLS = ['order_add_product', 'order_update_product', 'order_delete_product'];

    public static function setUpBeforeClass(): void
    {
        self::resetMugStock();
    }

    public function testOrderEditOptions_ThisPrestaShop_TellsWhetherLinesAreEditable(): void
    {
        // An order not shipped: its lines are editable wherever the core lets the module do it.
        $options = self::tool('order_edit_options', ['id_order' => self::newOrder([6 => 1])]);

        self::assertSame(self::orderLinesEditable(), $options['available_actions']['order_add_product'] ?? null, 'order lines editable on this PrestaShop');
        $listed = array_values(array_intersect(self::LINE_TOOLS, self::toolNames()));
        self::assertSame(self::orderLinesEditable() ? self::LINE_TOOLS : [], $listed, 'order line tools listed');
    }

    public function testOrderLineTools_AddUpdateDelete_RecomputeTheOrderTotals(): void
    {
        if (!self::orderLinesEditable()) {
            self::markTestSkipped('The core cannot edit order lines outside the back office on this PrestaShop: tools not listed.');
        }
        $idOrder = self::newOrder([6 => 1]);
        self::tool('order_add_product', ['id_order' => $idOrder, 'id_product' => 7, 'quantity' => 2, 'unit_price_tax_incl' => 11.9]);
        $line = self::detail($idOrder, 7);
        self::assertSame(['2', 11.9, 9.92], [$line['product_quantity'], self::num($line['unit_price_tax_incl']), self::num($line['unit_price_tax_excl'])], 'added line, 20% VAT');

        self::tool('order_update_product', ['id_order' => $idOrder, 'id_order_detail' => (int) $line['id_order_detail'], 'quantity' => 3, 'unit_price_tax_incl' => 10]);
        $line = self::detail($idOrder, 7);
        self::assertSame(['3', 30.0, 25.0], [$line['product_quantity'], self::num($line['total_price_tax_incl']), self::num($line['total_price_tax_excl'])], 'updated line, 20% VAT');

        $removed = ['id_order' => $idOrder, 'id_order_detail' => (int) self::detail($idOrder, 6)['id_order_detail']];
        self::tool('order_delete_product', $removed); // dry_run by default
        self::assertSame(2, self::countRows('ps_order_detail WHERE id_order = ?', [$idOrder]), 'lines after a dry run');
        self::tool('order_delete_product', ['dry_run' => false] + $removed);
        self::assertSame(1, self::countRows('ps_order_detail WHERE id_order = ?', [$idOrder]), 'lines after the deletion');

        $order = self::order($idOrder);
        self::assertSame(30.0, self::num($order['total_products_wt']), 'products total recomputed');
        self::assertSame(self::paidTotal($order), self::num($order['total_paid_tax_incl']), 'total paid recomputed');
    }
}
