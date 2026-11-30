<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Order\CoreOrderCommands;
use Mintfull\MintyMcpServer\Order\OrderDetailsReader;
use Mintfull\MintyMcpServer\Order\OrderEditRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class OrderDetailsReaderTest extends OrderTestCase
{
    private OrderEditRepository&MockObject $repository;
    private CoreOrderCommands&MockObject $core;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = $this->createMock(OrderEditRepository::class);
        $this->core = $this->createMock(CoreOrderCommands::class);
    }

    /**
     * @param array<string, mixed> $facts
     * @param list<string> $expected actions available
     */
    #[DataProvider('orderStages')]
    public function testEditOptions_OrderStage_OffersTheActionsOfTheOrderPage(array $facts, bool $canEditLines, array $expected): void
    {
        $this->givenOrder($facts);
        $this->core->method('canEditLines')->willReturn($canEditLines);

        $actions = $this->reader()->editOptions(7, 1, 1, false)['available_actions'];

        self::assertSame($expected, array_keys(array_filter($actions)));
    }

    /**
     * @return array<string, array{array<string, mixed>, bool, list<string>}>
     */
    public static function orderStages(): array
    {
        return [
            'unpaid' => [['paid' => false, 'has_payments' => false], true, ['order_cancel_products', 'order_add_product', 'order_update_product', 'order_delete_product', 'order_generate_invoice']],
            'paid, not shipped' => [[], true, ['order_refund_partial', 'order_refund_standard', 'order_add_product', 'order_update_product', 'order_delete_product', 'order_generate_invoice']],
            'delivered, invoiced' => [['shipped' => true, 'delivered' => true, 'has_invoice' => true], true, ['order_refund_partial', 'order_return_products']],
            'paid, lines not editable here' => [[], false, ['order_refund_partial', 'order_refund_standard', 'order_generate_invoice']],
        ];
    }

    public function testEditOptions_WithoutPersonalData_HidesTrackingNumbers(): void
    {
        $this->givenOrder();
        $this->repository->method('shipments')->willReturn([['id_order_carrier' => 4, 'id_carrier' => 2, 'carrier' => 'Colissimo', 'id_order_invoice' => 0, 'weight' => 1, 'shipping_cost_tax_excl' => 8.33, 'shipping_cost_tax_incl' => 10, 'tracking_number' => '6A123', 'date_add' => '']]);

        self::assertArrayNotHasKey('tracking_number', $this->reader()->editOptions(7, 1, 1, false)['shipments'][0]);
        self::assertSame('6A123', $this->reader()->editOptions(7, 1, 1, true)['shipments'][0]['tracking_number']);
    }

    public function testEditOptions_Lines_GiveTheQuantityLeftToRefund(): void
    {
        $this->givenOrder();
        $this->repository->method('lines')->willReturn([self::line(1, ['product_quantity' => 5, 'product_quantity_refunded' => 1, 'product_quantity_return' => 2])]);
        $this->repository->method('shippingRefunded')->willReturn(2.5);

        $options = $this->reader()->editOptions(7, 1, 1, false);

        self::assertSame(2, $options['lines'][0]['quantity_refundable']);
        self::assertSame(7.5, $options['shipping_refundable']);
    }

    public function testDocuments_Numbers_UseTheShopPrefixes(): void
    {
        \Configuration::$values['PS_INVOICE_PREFIX'] = '#IN';
        \Configuration::$values['PS_DELIVERY_PREFIX'] = '#DE';
        \Configuration::$values['PS_CREDIT_SLIP_PREFIX'] = '#AV';
        $this->givenOrder();
        $this->repository->method('invoices')->willReturn([
            ['id_order_invoice' => 3, 'number' => 12, 'delivery_number' => 4, 'delivery_date' => '2026-11-02 10:00:00', 'date_add' => '2026-11-01 10:00:00', 'total_paid_tax_excl' => 50, 'total_paid_tax_incl' => 60, 'total_products' => 41.67, 'total_shipping_tax_incl' => 10, 'note' => ''],
        ]);
        $this->repository->method('creditSlips')->willReturn([
            ['id_order_slip' => 2, 'date_add' => '2026-11-05 10:00:00', 'amount' => 20, 'shipping_cost_amount' => 0, 'total_products_tax_excl' => 16.67, 'total_products_tax_incl' => 20, 'total_shipping_tax_excl' => 0, 'total_shipping_tax_incl' => 0, 'partial' => 1],
        ]);

        $documents = $this->reader()->documents(7, 1, 1, true);

        self::assertSame('#IN000012', $documents['invoices'][0]['number']);
        self::assertSame('#DE000004', $documents['delivery_slips'][0]['number']);
        self::assertSame('#AV000002', $documents['credit_slips'][0]['number']);
        self::assertStringContainsString('not returned', $documents['note']);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function personalDataProvider(): iterable
    {
        yield 'with personal_data.read' => [true];
        yield 'without personal_data.read' => [false];
    }

    #[DataProvider('personalDataProvider')]
    public function testDocuments_InvoiceNoteAndTransactionId_AreShownOnlyWithPersonalData(bool $reveal): void
    {
        $this->givenOrder();
        $this->repository->method('invoices')->willReturn([
            ['id_order_invoice' => 3, 'number' => 12, 'delivery_number' => 0, 'delivery_date' => '', 'date_add' => '2026-11-01 10:00:00', 'total_paid_tax_excl' => 50, 'total_paid_tax_incl' => 60, 'note' => 'Delivered to Jane Doe, 3 rue des Lilas'],
            ['id_order_invoice' => 4, 'number' => 13, 'delivery_number' => 0, 'delivery_date' => '', 'date_add' => '2026-11-02 10:00:00', 'total_paid_tax_excl' => 5, 'total_paid_tax_incl' => 6, 'note' => ''],
        ]);
        $this->repository->method('creditSlips')->willReturn([]);
        $this->repository->method('payments')->willReturn([
            ['id_order_payment' => 8, 'date_add' => '2026-11-01 10:00:00', 'payment_method' => 'Bank transfer', 'amount' => 60, 'currency' => 'EUR', 'transaction_id' => 'FR76 3000 VIR DOE'],
        ]);

        $documents = $this->reader()->documents(7, 1, 1, $reveal);

        self::assertSame(!$reveal, $documents['personal_data_masked']);
        self::assertTrue($documents['invoices'][0]['has_note']);
        self::assertFalse($documents['invoices'][1]['has_note']);
        self::assertTrue($documents['payments'][0]['has_transaction_id']);
        if ($reveal) {
            self::assertSame('Delivered to Jane Doe, 3 rue des Lilas', $documents['invoices'][0]['note']);
            self::assertSame('FR76 3000 VIR DOE', $documents['payments'][0]['transaction_id']);
        } else {
            self::assertArrayNotHasKey('note', $documents['invoices'][0]);
            self::assertArrayNotHasKey('transaction_id', $documents['payments'][0]);
            self::assertStringNotContainsString('Doe', (string) json_encode($documents));
        }
    }

    private function reader(): OrderDetailsReader
    {
        return new OrderDetailsReader($this->locator(), $this->repository, $this->core);
    }
}
