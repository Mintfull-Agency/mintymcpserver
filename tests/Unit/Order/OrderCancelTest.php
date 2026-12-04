<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Service\OrderService;
use Mintfull\MintyMcpServer\Service\OrderWriteService;
use Mintfull\MintyMcpServer\Tool\OrderTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderCancelTest extends TestCase
{
    public function testAssertCancellable_PaidOrderWithoutConfirmation_PointsToTheRefundTools(): void
    {
        try {
            OrderWriteService::assertCancellable(true, false);
            self::fail('A paid order must not be cancelled without confirm_paid.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('refunds nothing', $e->getMessage());
            self::assertStringContainsString('order_refund_standard', (string) $e->hint());
            self::assertStringContainsString('confirm_paid=true', (string) $e->hint());
        }
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function allowedCancellations(): iterable
    {
        yield 'unpaid' => [false, false];
        yield 'unpaid, confirmed anyway' => [false, true];
        yield 'paid, confirmed' => [true, true];
    }

    #[DataProvider('allowedCancellations')]
    public function testAssertCancellable_UnpaidOrConfirmed_IsAllowed(bool $paid, bool $confirmPaid): void
    {
        OrderWriteService::assertCancellable($paid, $confirmPaid);

        $this->addToAssertionCount(1);
    }

    public function testCancelNote_PaidOrder_SaysNothingWasRefunded(): void
    {
        self::assertStringContainsString('No refund was made', OrderWriteService::cancelNote(true));
        self::assertStringNotContainsString('refund', OrderWriteService::cancelNote(false));
        self::assertStringNotContainsString('back office', OrderWriteService::cancelNote(true));
    }

    public function testOrderCancel_Description_NamesTheRefundToolsAndTheConfirmation(): void
    {
        $tools = (new OrderTools($this->createMock(OrderService::class), $this->createMock(OrderWriteService::class)))->getTools();
        $cancel = array_values(array_filter($tools, static fn ($tool): bool => 'order_cancel' === $tool->name))[0];

        self::assertArrayHasKey('confirm_paid', $cancel->properties);
        self::assertStringNotContainsString('Refunds are made in the back office', $cancel->description);
        foreach (['order_refund_standard', 'order_refund_partial', 'order_cancel_products', 'confirm_paid'] as $name) {
            self::assertStringContainsString($name, $cancel->description);
        }
    }
}
