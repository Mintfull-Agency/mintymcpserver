<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Service\OrderService;
use Mintfull\MintyMcpServer\Service\OrderWriteService;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Tool\OrderTools;
use PHPUnit\Framework\Attributes\DataProvider;

final class OrderToolsTest extends OrderTestCase
{
    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function writeTools(): iterable
    {
        yield 'order_create' => ['order_create', 'create', [
            'id_customer' => 3,
            'products' => [['id_product' => 12, 'quantity' => 2]],
            'payment_module' => 'ps_wirepayment',
            'id_order_state' => 10,
        ]];
        yield 'order_update' => ['order_update', 'update', ['id_order' => 7, 'id_order_state' => 4]];
        yield 'order_cancel' => ['order_cancel', 'cancel', ['id_order' => 7]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('writeTools')]
    public function testHandler_WithoutDryRun_OnlyDescribesTheWrite(string $name, string $method, array $arguments): void
    {
        self::assertSame([true], $this->dryRunsPassed($name, $method, $arguments));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('writeTools')]
    public function testHandler_DryRunFalse_Writes(string $name, string $method, array $arguments): void
    {
        self::assertSame([false], $this->dryRunsPassed($name, $method, $arguments + ['dry_run' => false]));
    }

    #[DataProvider('writeTools')]
    public function testGetTools_WriteTool_OffersDryRunAndSaysHowToConfirm(string $name): void
    {
        $tool = $this->orderTool($name);

        self::assertArrayHasKey('dry_run', $tool->properties);
        self::assertStringContainsString('dry_run=false', $tool->description);
    }

    public function testHandler_OrderCreateWithIdempotencyKey_PassesTheKey(): void
    {
        $writer = $this->createMock(OrderWriteService::class);
        $writer->expects(self::once())->method('create')
            ->with(self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), false, 'order-42')
            ->willReturn([]);

        ($this->orderTool('order_create', $writer)->handler)(new Args([
            'id_customer' => 3,
            'products' => [['id_product' => 12, 'quantity' => 2]],
            'payment_module' => 'ps_wirepayment',
            'id_order_state' => 10,
            'dry_run' => false,
            'idempotency_key' => 'order-42',
        ]), self::context());
    }

    public function testGetTools_OrderCancel_NamesTheRefundToolsAndTheConfirmation(): void
    {
        $cancel = $this->orderTool('order_cancel');

        self::assertArrayHasKey('confirm_paid', $cancel->properties);
        self::assertStringNotContainsString('Refunds are made in the back office', $cancel->description);
        foreach (['order_refund_standard', 'order_refund_partial', 'available_actions', 'order_cancel_products', 'confirm_paid'] as $name) {
            self::assertStringContainsString($name, $cancel->description);
        }
    }

    public function testGetTools_OrderUpdate_SendsCancellationsToOrderCancel(): void
    {
        $update = $this->orderTool('order_update');

        self::assertStringContainsString('order_cancel', $update->description);
        self::assertStringContainsString('order_cancel', json_encode($update->properties['id_order_state'], JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return list<bool> the dry_run each call passed to the service
     */
    private function dryRunsPassed(string $name, string $method, array $arguments): array
    {
        $passed = [];
        $writer = $this->createMock(OrderWriteService::class);
        $writer->expects(self::once())->method($method)->willReturnCallback(static function (mixed ...$args) use (&$passed, $method): array {
            // dry_run is the last argument of update and cancel, the one before the key for create.
            $passed[] = 'create' === $method ? $args[11] : end($args);

            return [];
        });

        ($this->orderTool($name, $writer)->handler)(new Args($arguments), self::context());

        return $passed;
    }

    private function orderTool(string $name, ?OrderWriteService $writer = null): ToolDefinition
    {
        return self::tool(new OrderTools($this->createMock(OrderService::class), $writer ?? $this->createMock(OrderWriteService::class)), $name);
    }
}
