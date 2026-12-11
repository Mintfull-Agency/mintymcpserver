<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Order\OrderEditRepository;
use Mintfull\MintyMcpServer\Repository\CustomerRepository;
use Mintfull\MintyMcpServer\Repository\OrderRepository;
use Mintfull\MintyMcpServer\Service\OrderWriteService;
use PHPUnit\Framework\Attributes\DataProvider;

final class OrderWriteServiceTest extends OrderTestCase
{
    private const NOTHING_LEFT = ['products' => 0, 'shipping' => 0.0];

    public function testUpdate_CanceledStatus_IsRefusedBeforeAnythingIsWritten(): void
    {
        $orders = $this->createMock(OrderRepository::class);
        $orders->expects(self::never())->method('isVisibleInShop');
        $writer = new OrderWriteService($orders, $this->createMock(CustomerRepository::class), $this->createMock(OrderEditRepository::class));

        try {
            $writer->update(7, 6, 'TRACK123', 'note', null, 1, new \Employee());
            self::fail('order_update must not cancel an order.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('nothing was written', $e->getMessage());
            self::assertStringContainsString('order_cancel', (string) $e->hint());
            self::assertSame(['id_order_state' => 'status Canceled'], $e->fields());
        }
    }

    public function testCreate_InvalidIdempotencyKey_IsRefusedBeforeAnythingIsRead(): void
    {
        $customers = $this->createMock(CustomerRepository::class);
        $customers->expects(self::never())->method('isVisibleInShop');
        $writer = new OrderWriteService($this->createMock(OrderRepository::class), $customers, $this->createMock(OrderEditRepository::class));

        $this->expectException(InvalidArgumentsException::class);

        $writer->create(3, [['id_product' => 12, 'id_product_attribute' => 0, 'quantity' => 1]], null, null, null, 'ps_wirepayment', 10, [], null, 1, new \Employee(), false, 'order 42');
    }

    public function testCreate_IdempotencyKeyWithoutKeyStore_IsRefusedRatherThanIgnored(): void
    {
        $customers = $this->createMock(CustomerRepository::class);
        $customers->expects(self::never())->method('isVisibleInShop');
        $writer = new OrderWriteService($this->createMock(OrderRepository::class), $customers, $this->createMock(OrderEditRepository::class));

        $this->expectException(\LogicException::class);

        $writer->create(3, [['id_product' => 12, 'id_product_attribute' => 0, 'quantity' => 1]], null, null, null, 'ps_wirepayment', 10, [], null, 1, new \Employee(), false, 'order-42');
    }

    public function testCancelNote_DryRun_DescribesWhatWouldHappen(): void
    {
        $note = OrderWriteService::cancelNote(true, ['products' => 2, 'shipping' => 0.0], true);

        self::assertStringContainsString('would be kept with the status Canceled', $note);
        self::assertStringContainsString('No refund would be made (2 product unit(s) left to refund)', $note);
    }

    public function testAssertNotCancelState_OtherStatus_IsAllowed(): void
    {
        OrderWriteService::assertNotCancelState(2, 6);
        // PS_OS_CANCELED unset (0): no status is mistaken for it.
        OrderWriteService::assertNotCancelState(6, 0);

        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{list<array<string, int>>, float, float, array{products: int, shipping: float}}>
     */
    public static function refundStates(): iterable
    {
        $line = static fn (int $quantity, int $refunded, int $returned): array => [
            'product_quantity' => $quantity,
            'product_quantity_refunded' => $refunded,
            'product_quantity_return' => $returned,
        ];

        yield 'nothing refunded' => [[$line(2, 0, 0), $line(1, 0, 0)], 4.9, 0.0, ['products' => 3, 'shipping' => 4.9]];
        yield 'products refunded, shipping left' => [[$line(2, 2, 0)], 4.9, 0.0, ['products' => 0, 'shipping' => 4.9]];
        yield 'products and shipping refunded' => [[$line(2, 1, 1)], 4.9, 4.9, self::NOTHING_LEFT];
        yield 'free shipping' => [[$line(1, 1, 0)], 0.0, 0.0, self::NOTHING_LEFT];
        yield 'rounding below a cent' => [[$line(1, 1, 0)], 4.9, 4.899999, self::NOTHING_LEFT];
    }

    /**
     * @param list<array<string, int>> $lines
     * @param array{products: int, shipping: float} $expected
     */
    #[DataProvider('refundStates')]
    public function testLeftToRefund_RefundedQuantitiesAndShipping_CountsWhatIsLeft(array $lines, float $shipping, float $shippingRefunded, array $expected): void
    {
        self::assertSame($expected, OrderWriteService::leftToRefund($lines, $shipping, $shippingRefunded));
    }

    public function testAssertCancellable_PaidOrderLeftToRefundWithoutConfirmation_PointsToTheRefundTools(): void
    {
        try {
            OrderWriteService::assertCancellable(true, ['products' => 3, 'shipping' => 4.9], false);
            self::fail('A paid order must not be cancelled without confirm_paid.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('refunds nothing', $e->getMessage());
            self::assertStringContainsString('3 product unit(s) and 4.90 of shipping', $e->getMessage());
            foreach (['available_actions', 'order_edit_options', 'order_refund_partial', 'order_refund_standard', 'not delivered', 'confirm_paid=true'] as $expected) {
                self::assertStringContainsString($expected, (string) $e->hint());
            }
        }
    }

    /**
     * @return iterable<string, array{bool, array{products: int, shipping: float}, bool}>
     */
    public static function allowedCancellations(): iterable
    {
        yield 'unpaid' => [false, self::NOTHING_LEFT, false];
        yield 'unpaid, confirmed anyway' => [false, self::NOTHING_LEFT, true];
        yield 'paid, confirmed' => [true, ['products' => 3, 'shipping' => 4.9], true];
        yield 'paid, fully refunded' => [true, self::NOTHING_LEFT, false];
    }

    /**
     * @param array{products: int, shipping: float} $left
     */
    #[DataProvider('allowedCancellations')]
    public function testAssertCancellable_UnpaidConfirmedOrFullyRefunded_IsAllowed(bool $paid, array $left, bool $confirmPaid): void
    {
        OrderWriteService::assertCancellable($paid, $left, $confirmPaid);

        $this->addToAssertionCount(1);
    }

    public function testCancelNote_PaidOrderLeftToRefund_SaysNothingWasRefunded(): void
    {
        $note = OrderWriteService::cancelNote(true, ['products' => 0, 'shipping' => 4.9]);

        self::assertStringContainsString('No refund was made (4.90 of shipping', $note);
        self::assertStringContainsString('available_actions', $note);
        self::assertStringContainsString('order_refund_standard', $note);
        self::assertStringNotContainsString('back office', $note);
    }

    public function testCancelNote_FullyRefundedOrder_SaysNothingWasLeft(): void
    {
        $note = OrderWriteService::cancelNote(true, self::NOTHING_LEFT);

        self::assertStringContainsString('already been refunded in full', $note);
        self::assertStringNotContainsString('order_refund', $note);
    }

    public function testCancelNote_UnpaidOrder_MentionsNoRefund(): void
    {
        self::assertStringNotContainsString('refund', OrderWriteService::cancelNote(false, self::NOTHING_LEFT));
    }
}
