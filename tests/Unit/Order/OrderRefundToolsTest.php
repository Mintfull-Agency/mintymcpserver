<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Order\OrderRefunder;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Tool\OrderRefundTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class OrderRefundToolsTest extends OrderTestCase
{
    private OrderRefunder&MockObject $refunder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->refunder = $this->createMock(OrderRefunder::class);
    }

    public function testGetTools_EveryTool_NeedsTheRefundAndDeleteRightsAndIsDestructive(): void
    {
        $tools = (new OrderRefundTools($this->refunder))->getTools();

        self::assertSame(['order_refund_partial', 'order_refund_standard', 'order_return_products', 'order_cancel_products'], array_map(static fn ($tool): string => $tool->name, $tools));
        foreach ($tools as $tool) {
            self::assertSame(Capability::ORDERS_REFUND, $tool->capability, $tool->name);
            // The order page requires "update" AND "delete" on Orders for these actions.
            self::assertSame([Capability::ORDERS_DELETE], $tool->alsoRequires, $tool->name);
            self::assertSame([Capability::ORDERS_REFUND, Capability::ORDERS_DELETE], $tool->requiredCapabilities(), $tool->name);
            self::assertTrue($tool->destructive, $tool->name);
            self::assertFalse($tool->idempotent, $tool->name);
            self::assertArrayHasKey('dry_run', $tool->properties, $tool->name);
        }
        self::assertSnakeCaseArguments($tools);
    }

    public function testRefundPartial_DefaultArguments_AreADryRunWithACreditSlip(): void
    {
        $this->refunder->expects(self::once())->method('refundPartial')
            ->with(7, [['id_order_detail' => 3, 'quantity' => 1, 'amount' => 9.9]], 0.0, false, true, false, null, true)
            ->willReturn(['dry_run' => true]);

        $this->call('order_refund_partial', ['id_order' => 7, 'lines' => [['id_order_detail' => 3, 'quantity' => 1, 'amount' => 9.9]]]);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidArguments')]
    public function testRefund_InvalidArguments_AreRefusedBeforeTheService(string $tool, array $arguments, string $message): void
    {
        $this->refunder->expects(self::never())->method(self::anything());

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        $this->call($tool, $arguments);
    }

    /**
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function invalidArguments(): array
    {
        return [
            'line with an unknown field' => ['order_refund_standard', ['id_order' => 7, 'lines' => [['id_order_detail' => 3, 'quantity' => 1, 'amount' => 5]]], 'unknown field(s) amount'],
            'line without amount' => ['order_refund_partial', ['id_order' => 7, 'lines' => [['id_order_detail' => 3, 'quantity' => 1]]], '"amount" is required'],
            'no lines' => ['order_cancel_products', ['id_order' => 7, 'lines' => []], 'list of 1 to'],
            'zero quantity' => ['order_refund_standard', ['id_order' => 7, 'lines' => [['id_order_detail' => 3, 'quantity' => 0]]], '"quantity" must be between'],
            'return without restock' => ['order_return_products', ['id_order' => 7, 'lines' => [['id_order_detail' => 3, 'quantity' => 1]]], '"restock" is required'],
            'unknown voucher type' => ['order_refund_standard', ['id_order' => 7, 'lines' => [['id_order_detail' => 3, 'quantity' => 1]], 'voucher_refund_type' => 'all'], 'voucher_refund_type'],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function call(string $name, array $arguments): void
    {
        (self::tool(new OrderRefundTools($this->refunder), $name)->handler)(new Args($arguments), self::context());
    }
}
