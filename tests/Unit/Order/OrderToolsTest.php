<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Service\OrderService;
use Mintfull\MintyMcpServer\Service\OrderWriteService;
use Mintfull\MintyMcpServer\Tool\OrderTools;
use PHPUnit\Framework\TestCase;

final class OrderToolsTest extends TestCase
{
    public function testGetTools_OrderCancel_NamesTheRefundToolsAndTheConfirmation(): void
    {
        $cancel = $this->tool('order_cancel');

        self::assertArrayHasKey('confirm_paid', $cancel->properties);
        self::assertStringNotContainsString('Refunds are made in the back office', $cancel->description);
        foreach (['order_refund_standard', 'order_refund_partial', 'available_actions', 'order_cancel_products', 'confirm_paid'] as $name) {
            self::assertStringContainsString($name, $cancel->description);
        }
    }

    public function testGetTools_OrderUpdate_SendsCancellationsToOrderCancel(): void
    {
        $update = $this->tool('order_update');

        self::assertStringContainsString('order_cancel', $update->description);
        self::assertStringContainsString('order_cancel', json_encode($update->properties['id_order_state'], JSON_THROW_ON_ERROR));
    }

    private function tool(string $name): ToolDefinition
    {
        $tools = (new OrderTools($this->createMock(OrderService::class), $this->createMock(OrderWriteService::class)))->getTools();

        return array_values(array_filter($tools, static fn (ToolDefinition $tool): bool => $name === $tool->name))[0];
    }
}
