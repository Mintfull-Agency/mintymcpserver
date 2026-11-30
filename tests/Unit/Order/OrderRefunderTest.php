<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Order\CoreOrderCommands;
use Mintfull\MintyMcpServer\Order\OrderEditRepository;
use Mintfull\MintyMcpServer\Order\OrderRefunder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class OrderRefunderTest extends OrderTestCase
{
    private OrderEditRepository&MockObject $repository;
    private CoreOrderCommands&MockObject $core;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = $this->createMock(OrderEditRepository::class);
        $this->repository->method('lines')->willReturn([self::line(1), self::line(2, ['product_quantity_refunded' => 1])]);
        $this->core = $this->createMock(CoreOrderCommands::class);
        $this->core->method('previewRefund')->willReturn([
            'lines' => [1 => ['quantity' => 1, 'amount_tax_excl' => 16.67, 'amount_tax_incl' => 20.0]],
            'shipping' => 0.0,
            'total' => 20.0,
            'tax_included' => true,
        ]);
    }

    public function testRefundPartial_DryRunByDefault_ComputesWithTheCoreAndWritesNothing(): void
    {
        $this->givenOrder();
        $this->core->expects(self::once())->method('previewRefund')->with(7, [1 => ['quantity' => 1, 'amount' => 20.0]], 0.0, 0);
        $this->core->expects(self::never())->method('issuePartialRefund');

        $result = $this->refunder()->refundPartial(7, [['id_order_detail' => 1, 'quantity' => 1, 'amount' => 20.0]], 0.0, false, true, false, null, true, 1, self::employee());

        self::assertTrue($result['dry_run']);
        self::assertSame(20.0, $result['total_refunded']);
        self::assertSame('Product 1', $result['lines'][0]['name']);
        self::assertTrue($result['restocked'], 'Not delivered: the core always puts the stock back.');
    }

    public function testRefundPartial_Confirmed_ReportsTheCreditSlip(): void
    {
        $this->givenOrder();
        $this->repository->method('lastCreditSlipId')->willReturnOnConsecutiveCalls(3, 4);
        $this->repository->method('lastCartRuleIdOfCustomer')->willReturn(8);
        $this->core->expects(self::once())->method('issuePartialRefund')->with(7, [1 => ['quantity' => 1, 'amount' => 20.0]], 0.0, false, true, false, 0);

        $result = $this->refunder()->refundPartial(7, [['id_order_detail' => 1, 'quantity' => 1, 'amount' => 20.0]], 0.0, false, true, false, null, false, 1, self::employee());

        self::assertTrue($result['refunded']);
        self::assertSame(['id_order_slip' => 4], $result['credit_slip']);
        self::assertNull($result['voucher']);
        self::assertArrayNotHasKey('warning', $result);
    }

    /**
     * @param list<array<string, int|float>> $lines
     */
    #[DataProvider('outOfBoundLines')]
    public function testRefundPartial_LineOutOfBounds_IsRefusedWithoutComputing(array $lines, string $message): void
    {
        $this->givenOrder();
        $this->core->expects(self::never())->method('previewRefund');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        $this->refunder()->refundPartial(7, $lines, 0.0, false, true, false, null, true, 1, self::employee());
    }

    /**
     * @return array<string, array{list<array<string, int|float>>, string}>
     */
    public static function outOfBoundLines(): array
    {
        return [
            'unknown line' => [[['id_order_detail' => 9, 'quantity' => 1, 'amount' => 1.0]], '#9 is not a line of this order'],
            'quantity above what is left' => [[['id_order_detail' => 2, 'quantity' => 2, 'amount' => 1.0]], 'above what is left on line #2 (1)'],
            'amount above the line' => [[['id_order_detail' => 1, 'quantity' => 1, 'amount' => 25.01]], 'amount 25.01 is above'],
            'same line twice' => [[['id_order_detail' => 1, 'quantity' => 1, 'amount' => 1.0], ['id_order_detail' => 1, 'quantity' => 1, 'amount' => 1.0]], 'given twice'],
        ];
    }

    public function testRefundPartial_ShippingAboveWhatIsLeft_IsRefused(): void
    {
        $this->givenOrder();
        $this->repository->method('shippingRefunded')->willReturn(6.0);

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('At most 4.00 EUR of shipping');

        $this->refunder()->refundPartial(7, [], 5.0, false, true, false, null, true, 1, self::employee());
    }

    public function testRefundPartial_UnpaidOrder_PointsToCancel(): void
    {
        $this->givenOrder(['paid' => false, 'has_payments' => false]);

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('not been paid');

        $this->refunder()->refundPartial(7, [['id_order_detail' => 1, 'quantity' => 1, 'amount' => 1.0]], 0.0, false, true, false, null, true, 1, self::employee());
    }

    public function testRefund_NeitherCreditSlipNorVoucher_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('credit slip, a voucher');

        $this->refunder()->refundStandard(7, [['id_order_detail' => 1, 'quantity' => 1]], false, false, false, null, true, 1, self::employee());
    }

    public function testRefund_VoucherTypeOnOrderWithoutVoucher_IsRefused(): void
    {
        $this->givenOrder();

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('voucher_refund_type');

        $this->refunder()->refundStandard(7, [['id_order_detail' => 1, 'quantity' => 1]], false, true, false, 'product_prices', true, 1, self::employee());
    }

    public function testRefundStandard_OrderPaidWithVoucher_DefaultsToExcludingTheVoucher(): void
    {
        $this->givenOrder(['total_discounts' => 5.0]);
        $this->core->expects(self::once())->method('previewRefund')->with(7, [1 => ['quantity' => 1, 'amount' => null]], 10.0, 1);

        $this->refunder()->refundStandard(7, [['id_order_detail' => 1, 'quantity' => 1]], true, true, false, null, true, 1, self::employee());
    }

    public function testRefundPartial_VoucherLargerThanTheProducts_DefaultsToProductPricesAsTheOrderPage(): void
    {
        // A 30.00 voucher deducted from a 20.00 refund would make it negative: the core would mark
        // the product refunded without credit slip nor voucher.
        $this->givenOrder(['total_discounts' => 30.0]);
        $this->core->expects(self::once())->method('previewRefund')->with(7, [1 => ['quantity' => 1, 'amount' => 20.0]], 0.0, 0);

        $this->refunder()->refundPartial(7, [['id_order_detail' => 1, 'quantity' => 1, 'amount' => 20.0]], 0.0, false, true, false, null, true, 1, self::employee());
    }

    public function testRefundStandard_ExcludingAVoucherLargerThanTheProducts_IsRefusedWithoutComputing(): void
    {
        $this->givenOrder(['total_discounts' => 30.0]);
        $this->core->expects(self::never())->method('previewRefund');
        $this->core->expects(self::never())->method('issueStandardRefund');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('the refund would be negative');

        $this->refunder()->refundStandard(7, [['id_order_detail' => 1, 'quantity' => 1]], false, true, false, 'product_prices_excluding_voucher', false, 1, self::employee());
    }

    public function testRefundStandard_DeliveredOrder_PointsToReturn(): void
    {
        $this->givenOrder(['delivered' => true]);

        try {
            $this->refunder()->refundStandard(7, [['id_order_detail' => 1, 'quantity' => 1]], false, true, false, null, true, 1, self::employee());
            self::fail('Expected a refusal');
        } catch (ConflictException $e) {
            self::assertStringContainsString('order_return_products', (string) $e->hint());
        }
    }

    public function testRefundStandard_ReturnsDisabled_IsRefused(): void
    {
        \Configuration::$values['PS_ORDER_RETURN'] = 0;
        $this->givenOrder();

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('Merchandise returns are disabled');

        $this->refunder()->refundStandard(7, [['id_order_detail' => 1, 'quantity' => 1]], false, true, false, null, true, 1, self::employee());
    }

    public function testReturnProducts_NotDelivered_IsRefused(): void
    {
        $this->givenOrder();

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('not been delivered');

        $this->refunder()->returnProducts(7, [['id_order_detail' => 1, 'quantity' => 1]], true, false, true, false, null, true, 1, self::employee());
    }

    public function testReturnProducts_Confirmed_PassesRestockAndReportsTheVoucher(): void
    {
        $this->givenOrder(['delivered' => true]);
        $this->repository->method('lastCreditSlipId')->willReturn(0);
        $this->repository->method('lastCartRuleIdOfCustomer')->willReturnOnConsecutiveCalls(8, 9);
        $this->repository->method('cartRuleCode')->willReturn(['id_cart_rule' => 9, 'code' => 'V0C3O7']);
        $this->core->expects(self::once())->method('issueReturn')->with(7, [1 => 1], false, false, false, true, 0);

        $result = $this->refunder()->returnProducts(7, [['id_order_detail' => 1, 'quantity' => 1]], false, false, false, true, null, false, 1, self::employee());

        self::assertFalse($result['restocked']);
        self::assertSame(['id_cart_rule' => 9, 'code' => 'V0C3O7'], $result['voucher']);
    }

    public function testCancelProducts_PaidOrder_PointsToRefunds(): void
    {
        $this->givenOrder();

        try {
            $this->refunder()->cancelProducts(7, [['id_order_detail' => 1, 'quantity' => 1]], true, 1, self::employee());
            self::fail('Expected a refusal');
        } catch (ConflictException $e) {
            self::assertStringContainsString('order_refund_standard', (string) $e->hint());
        }
    }

    public function testCancelProducts_DryRunOfEveryProduct_SaysTheOrderWouldBeCancelled(): void
    {
        $this->givenOrder(['paid' => false, 'has_payments' => false]);
        $this->core->expects(self::never())->method('cancelProducts');

        $result = $this->refunder()->cancelProducts(7, [['id_order_detail' => 1, 'quantity' => 2], ['id_order_detail' => 2, 'quantity' => 1]], true, 1, self::employee());

        self::assertTrue($result['dry_run']);
        self::assertSame(0, $result['would_cancel'][0]['quantity_left']);
        // Line 2 had 1 unit refunded already, 2 ordered: one unit stays on it.
        self::assertFalse($result['order_would_be_cancelled']);
    }

    public function testCancelProducts_Confirmed_ReportsTheStatus(): void
    {
        $this->givenOrder(['paid' => false, 'has_payments' => false, 'current_state' => 6, 'state_name' => 'Canceled']);
        $this->core->expects(self::once())->method('cancelProducts')->with(7, [1 => 1]);

        $result = $this->refunder()->cancelProducts(7, [['id_order_detail' => 1, 'quantity' => 1]], false, 1, self::employee());

        self::assertTrue($result['order_cancelled']);
    }

    private function refunder(): OrderRefunder
    {
        return new OrderRefunder($this->locator(), $this->repository, $this->core);
    }
}
