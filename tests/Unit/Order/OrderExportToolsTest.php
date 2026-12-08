<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Order\OrderDocumentExporter;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Tool\OrderExportTools;
use PHPUnit\Framework\MockObject\MockObject;

final class OrderExportToolsTest extends OrderTestCase
{
    private OrderDocumentExporter&MockObject $exporter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exporter = $this->createMock(OrderDocumentExporter::class);
    }

    public function testDefinition_ReadOnly_NeedsOrdersAndPersonalData(): void
    {
        $tool = self::tool($this->tools(), 'orders_export_documents');

        self::assertTrue($tool->readOnly);
        self::assertEqualsCanonicalizing([Capability::ORDERS_READ, Capability::PERSONAL_DATA_READ], $tool->requiredCapabilities());
        self::assertSnakeCaseArguments([$tool]);
    }

    public function testCall_ByDate_ExportsValidOrdersWithTheInvoiceByDefault(): void
    {
        $this->exporter->expects(self::once())->method('export')
            ->with(
                ['date_from' => '2026-12-08 00:00:00', 'date_to' => null, 'valid' => true],
                null,
                ['invoice'],
                true,
                0,
                OrderDocumentExporter::DEFAULT_ORDERS,
                1,
                1
            )
            ->willReturn(['orders' => []]);

        $this->call(['date_from' => '2026-12-08']);
    }

    public function testCall_ByOrderIds_KeepsInvalidOrdersAndTheCursor(): void
    {
        $this->exporter->expects(self::once())->method('export')
            ->with(['date_from' => null, 'date_to' => null, 'valid' => null], [7, 9], ['delivery_slip', 'invoice'], false, 9, 50, 1, 1)
            ->willReturn([]);

        $this->call([
            'order_ids' => [7, 9],
            'documents' => ['delivery_slip', 'invoice', 'invoice'],
            'include_module_documents' => false,
            'cursor' => 9,
            'limit' => 50,
        ]);
    }

    public function testCall_UnknownDocument_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);

        $this->call(['documents' => ['quote']]);
    }

    public function testCall_TooManyOrders_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);

        $this->call(['order_ids' => range(1, 51)]);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function call(array $arguments): void
    {
        $tool = self::tool($this->tools(), 'orders_export_documents');
        ($tool->handler)(new Args($arguments), self::context());
    }

    private function tools(): OrderExportTools
    {
        return new OrderExportTools(fn (AuthContext $ctx): OrderDocumentExporter => $this->exporter);
    }
}
