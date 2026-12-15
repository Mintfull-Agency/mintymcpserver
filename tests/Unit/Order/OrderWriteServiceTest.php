<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Order\OrderEditRepository;
use Mintfull\MintyMcpServer\Order\OrderIdempotencyRepository;
use Mintfull\MintyMcpServer\Repository\CustomerRepository;
use Mintfull\MintyMcpServer\Repository\OrderRepository;
use Mintfull\MintyMcpServer\Service\OrderWriteService;
use PHPUnit\Framework\Attributes\DataProvider;

final class OrderWriteServiceTest extends OrderTestCase
{
    private const NOTHING_LEFT = ['products' => 0, 'shipping' => 0.0];
    private const LINES = [['id_product' => 1, 'id_product_attribute' => 0, 'quantity' => 1]];

    public function testUpdate_CanceledStatus_IsRefusedBeforeAnythingIsWritten(): void
    {
        $orders = $this->createMock(OrderRepository::class);
        $orders->expects(self::never())->method('isVisibleInShop');
        $writer = new OrderWriteService($orders, $this->createMock(CustomerRepository::class), $this->createMock(OrderEditRepository::class), $this->createMock(OrderIdempotencyRepository::class), new ModuleLogger());

        try {
            $writer->update(7, 6, 'TRACK123', 'note', null, 1, new \Employee());
            self::fail('order_update must not cancel an order.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('nothing was written', $e->getMessage());
            self::assertStringContainsString('order_cancel', (string) $e->hint());
            self::assertSame(['id_order_state' => 'status Canceled'], $e->fields());
        }
    }

    /**
     * @return iterable<string, array{int, ?string, ?string, int}> new status, tracking number, message, shipment of the order
     */
    public static function refusedUpdates(): iterable
    {
        yield 'tracking number with forbidden characters' => [4, 'TRACK<123>', null, 4];
        yield 'tracking number on an order without carrier' => [4, 'TRACK123', null, 0];
        yield 'message with forbidden characters' => [4, null, 'Hello <b>you</b>', 4];
        yield 'empty message' => [4, null, ' ', 4];
        yield 'message too long' => [4, null, str_repeat('a', 1601), 4];
        yield 'unchanged status with a valid tracking number' => [2, 'TRACK123', null, 4];
    }

    #[DataProvider('refusedUpdates')]
    public function testUpdate_OneRefusedField_LeavesTheStatusUnchanged(int $idOrderState, ?string $trackingNumber, ?string $message, int $idOrderCarrier): void
    {
        \Order::$idOrderCarrier = $idOrderCarrier;

        try {
            $this->visibleOrderWriter()->update(7, $idOrderState, $trackingNumber, null, $message, 1, self::employee());
            self::fail('The refused field must fail the call.');
        } catch (InvalidArgumentsException|ConflictException) {
            self::assertSame([], \OrderHistory::$states, 'The status was saved, and its email sent, before the refusal.');
        }
    }

    public function testUpdate_ValidStatus_IsChanged(): void
    {
        $result = $this->visibleOrderWriter()->update(7, 4, null, null, null, 1, self::employee());

        self::assertTrue($result['updated']);
        self::assertSame([4], \OrderHistory::$states);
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

    public function testCancelPreviewNote_PaidOrderLeftToRefund_SaysNothingIsWrittenNorRefunded(): void
    {
        $note = OrderWriteService::cancelPreviewNote(true, ['products' => 2, 'shipping' => 0.0], true);

        self::assertStringStartsWith('Nothing was written.', $note);
        self::assertStringContainsString('the customer the email of that status', $note);
        self::assertStringContainsString('No refund would be made (2 product unit(s) left to refund)', $note);
        self::assertStringContainsString('dry_run=false', $note);
    }

    public function testCancelPreviewNote_UnpaidOrderWithoutEmail_MentionsNeitherRefundNorEmail(): void
    {
        $note = OrderWriteService::cancelPreviewNote(false, self::NOTHING_LEFT, false);

        self::assertStringNotContainsString('refund', $note);
        self::assertStringNotContainsString('email', $note);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidIdempotencyKeys(): array
    {
        return [
            'too short' => ['abc'],
            'too long' => [str_repeat('a', 65)],
            'space' => ['order 0001'],
            'quote' => ["order'0001"],
        ];
    }

    #[DataProvider('invalidIdempotencyKeys')]
    public function testAssertIdempotencyKey_InvalidKey_IsRefused(string $key): void
    {
        $this->expectException(InvalidArgumentsException::class);

        OrderWriteService::assertIdempotencyKey($key);
    }

    public function testAssertIdempotencyKey_Uuid_IsAccepted(): void
    {
        OrderWriteService::assertIdempotencyKey('3f2b8c1e-9a4d-4c6b-8e7f-1a2b3c4d5e6f');

        $this->addToAssertionCount(1);
    }

    public function testRequestHash_OtherQuantity_GivesAnotherHash(): void
    {
        $hash = static fn (int $quantity): string => OrderWriteService::requestHash(3, [['id_product' => 1, 'id_product_attribute' => 0, 'quantity' => $quantity]], null, null, null, 'ps_wirepayment', 1, [], null);

        self::assertSame($hash(1), $hash(1));
        self::assertNotSame($hash(1), $hash(2));
    }

    public function testCreate_KeyUsedWithOtherArguments_IsRefusedBeforeAnythingIsChecked(): void
    {
        $customers = $this->createMock(CustomerRepository::class);
        $customers->expects(self::never())->method('isVisibleInShop');
        $idempotency = $this->createMock(OrderIdempotencyRepository::class);
        $idempotency->method('find')->willReturn(['request_hash' => str_repeat('0', 64), 'token' => 'tok', 'id_cart' => 0, 'id_order' => 12, 'age_seconds' => 5]);
        $idempotency->expects(self::never())->method('reserve');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('already used');

        $this->writer($customers, $idempotency)->create(3, [['id_product' => 1, 'id_product_attribute' => 0, 'quantity' => 1]], null, null, null, 'ps_wirepayment', 1, [], null, 1, self::employee(), false, 'order-2026-0001');
    }

    public function testCreate_KeyHeldByARunningCall_AsksToWait(): void
    {
        $lines = [['id_product' => 1, 'id_product_attribute' => 0, 'quantity' => 1]];
        $customers = $this->createMock(CustomerRepository::class);
        $customers->expects(self::never())->method('isVisibleInShop');
        $idempotency = $this->createMock(OrderIdempotencyRepository::class);
        $idempotency->method('find')->willReturn([
            'request_hash' => OrderWriteService::requestHash(3, $lines, null, null, null, 'ps_wirepayment', 1, [], null),
            'token' => 'tok',
            'id_cart' => 0,
            'id_order' => 0,
            'age_seconds' => 5,
        ]);
        $idempotency->expects(self::never())->method('release');

        try {
            $this->writer($customers, $idempotency)->create(3, $lines, null, null, null, 'ps_wirepayment', 1, [], null, 1, self::employee(), false, 'order-2026-0001');
            self::fail('A key held by a running call must not start a second order.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('Another call is creating an order', $e->getMessage());
            self::assertStringContainsString('freed 295 seconds from now', (string) $e->hint());
        }
    }

    public function testCreate_KeyThatCreatedAnOrder_ReturnsItWithoutCheckingAnything(): void
    {
        $customers = $this->createMock(CustomerRepository::class);
        $customers->expects(self::never())->method('isVisibleInShop');
        $idempotency = $this->createMock(OrderIdempotencyRepository::class);
        $idempotency->method('find')->willReturn(self::entry(idOrder: 34));
        $idempotency->expects(self::never())->method('reserve');

        $result = $this->writer($customers, $idempotency)->create(3, self::LINES, null, null, null, 'ps_wirepayment', 1, [], null, 1, self::employee(), false, 'order-2026-0001');

        self::assertSame(34, $result['id_order']);
        self::assertTrue($result['replayed']);
    }

    public function testCreate_OrderCreatedButNotRecorded_IsFoundBackThroughItsCart(): void
    {
        \Order::$byCart = [12 => 34];
        $idempotency = $this->createMock(OrderIdempotencyRepository::class);
        $idempotency->method('find')->willReturn(self::entry(idCart: 12));
        $idempotency->expects(self::once())->method('complete')->with(1, 5, self::anything(), 'tok', 34);

        $result = $this->writer($this->createMock(CustomerRepository::class), $idempotency)
            ->create(3, self::LINES, null, null, null, 'ps_wirepayment', 1, [], null, 1, self::employee(), false, 'order-2026-0001');

        self::assertSame(34, $result['id_order']);
        self::assertTrue($result['replayed']);
    }

    public function testCreate_StaleReservationWithoutOrder_IsFreedAndTheCallGoesOn(): void
    {
        $customers = $this->createMock(CustomerRepository::class);
        $customers->expects(self::once())->method('isVisibleInShop')->willReturn(false);
        $idempotency = $this->createMock(OrderIdempotencyRepository::class);
        $idempotency->method('find')->willReturn(self::entry(idCart: 12, age: 400));
        $idempotency->expects(self::once())->method('release')->with(1, 5, self::anything(), 'tok');

        $this->expectException(NotFoundException::class);

        $this->writer($customers, $idempotency)->create(3, self::LINES, null, null, null, 'ps_wirepayment', 1, [], null, 1, self::employee(), false, 'order-2026-0001');
    }

    public function testCreate_DryRunWithAKeyThatCreatedTheOrder_DescribesItWithoutBuildingACart(): void
    {
        $customers = $this->createMock(CustomerRepository::class);
        $customers->expects(self::never())->method('isVisibleInShop');
        $idempotency = $this->createMock(OrderIdempotencyRepository::class);
        $idempotency->method('find')->willReturn(self::entry(idOrder: 34));
        $idempotency->expects(self::never())->method('reserve');
        $idempotency->expects(self::never())->method('release');
        $idempotency->expects(self::never())->method('complete');

        $result = $this->writer($customers, $idempotency)->create(3, self::LINES, null, null, null, 'ps_wirepayment', 1, [], null, 1, self::employee(), true, 'order-2026-0001');

        self::assertTrue($result['dry_run']);
        self::assertSame(34, $result['id_order']);
        self::assertSame(34, $result['idempotency_key_used_by']);
        self::assertStringContainsString('would return that order', $result['idempotency_key']);
        self::assertStringContainsString('Nothing was created', $result['note']);
        self::assertArrayNotHasKey('replayed', $result);
    }

    public function testCreate_DryRunWithAKeyWhoseOrderIsOnlyFoundThroughItsCart_RecordsNothing(): void
    {
        \Order::$byCart = [12 => 34];
        $idempotency = $this->createMock(OrderIdempotencyRepository::class);
        $idempotency->method('find')->willReturn(self::entry(idCart: 12));
        $idempotency->expects(self::never())->method('complete');

        $result = $this->writer($this->createMock(CustomerRepository::class), $idempotency)
            ->create(3, self::LINES, null, null, null, 'ps_wirepayment', 1, [], null, 1, self::employee(), true, 'order-2026-0001');

        self::assertSame(34, $result['idempotency_key_used_by']);
    }

    public function testCreate_DryRunWithAKey_NeitherReplaysNorWritesTheKey(): void
    {
        $customers = $this->createMock(CustomerRepository::class);
        $customers->expects(self::once())->method('isVisibleInShop')->willReturn(false);
        $idempotency = $this->createMock(OrderIdempotencyRepository::class);
        $idempotency->method('find')->willReturn(self::entry(idCart: 12, age: 400));
        $idempotency->expects(self::never())->method('reserve');
        $idempotency->expects(self::never())->method('release');
        $idempotency->expects(self::never())->method('complete');

        // The checks run as for the real call: here the customer is unknown.
        $this->expectException(NotFoundException::class);

        $this->writer($customers, $idempotency)->create(3, self::LINES, null, null, null, 'ps_wirepayment', 1, [], null, 1, self::employee(), true, 'order-2026-0001');
    }

    /**
     * @return array<string, array{array{request_hash: string, token: string, id_cart: int, id_order: int, age_seconds: int}, int, string}>
     */
    public static function keysForTheDryRun(): array
    {
        return [
            'other arguments' => [['request_hash' => str_repeat('0', 64)] + self::entry(), 0, 'would be refused'],
            'order created' => [self::entry(idOrder: 34), 34, 'would return that order'],
            'call running' => [self::entry(age: 40), 0, 'would wait for it'],
            'stale reservation' => [self::entry(age: 400), 0, 'would free it and create the order'],
        ];
    }

    /**
     * @param array{request_hash: string, token: string, id_cart: int, id_order: int, age_seconds: int} $entry
     */
    #[DataProvider('keysForTheDryRun')]
    public function testDescribeKey_EachStateOfTheKey_SaysWhatTheRealCallWouldDo(array $entry, int $idOrder, string $expected): void
    {
        self::assertStringContainsString($expected, (string) OrderWriteService::describeKey($entry, self::entry()['request_hash'], $idOrder)['idempotency_key']);
    }

    public function testStateEffects_StatusThatInvoicesAndPays_SaysSo(): void
    {
        self::assertSame(
            ['the customer receives the email of the new status', 'the invoice is generated (its number is final)', 'the order counts as paid'],
            OrderWriteService::stateEffects(true, true, true, false, false)
        );
        self::assertSame(['no email to the customer'], OrderWriteService::stateEffects(false, false, false, false, false));
    }

    /**
     * @return array{request_hash: string, token: string, id_cart: int, id_order: int, age_seconds: int}
     */
    private static function entry(int $idOrder = 0, int $idCart = 0, int $age = 5): array
    {
        return [
            'request_hash' => OrderWriteService::requestHash(3, self::LINES, null, null, null, 'ps_wirepayment', 1, [], null),
            'token' => 'tok',
            'id_cart' => $idCart,
            'id_order' => $idOrder,
            'age_seconds' => $age,
        ];
    }

    protected function tearDown(): void
    {
        \Order::$byCart = [];
        \Order::$idOrderCarrier = 4;
        \OrderHistory::$states = [];
        parent::tearDown();
    }

    public function testCreate_InvalidKey_IsRefusedBeforeTheLookup(): void
    {
        $idempotency = $this->createMock(OrderIdempotencyRepository::class);
        $idempotency->expects(self::never())->method('find');

        $this->expectException(InvalidArgumentsException::class);

        $this->writer($this->createMock(CustomerRepository::class), $idempotency)
            ->create(3, [], null, null, null, 'ps_wirepayment', 1, [], null, 1, self::employee(), false, 'bad key');
    }

    private function visibleOrderWriter(): OrderWriteService
    {
        return new OrderWriteService($this->orders, $this->createMock(CustomerRepository::class), $this->createMock(OrderEditRepository::class), $this->createMock(OrderIdempotencyRepository::class), new ModuleLogger());
    }

    private function writer(CustomerRepository $customers, OrderIdempotencyRepository $idempotency): OrderWriteService
    {
        return new OrderWriteService($this->createMock(OrderRepository::class), $customers, $this->createMock(OrderEditRepository::class), $idempotency, new ModuleLogger());
    }
}
