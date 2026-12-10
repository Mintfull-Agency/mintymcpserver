<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Export\ExportStore;
use Mintfull\MintyMcpServer\Export\OrderDocuments;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Order\OrderDocumentExporter;
use Mintfull\MintyMcpServer\Order\OrderPdfRenderer;
use Mintfull\MintyMcpServer\Repository\OrderRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class OrderDocumentExporterTest extends TestCase
{
    private string $directory;
    private OrderRepository&MockObject $orders;
    private OrderPdfRenderer&MockObject $renderer;

    /** @var list<int> orders handed to the modules */
    private array $collected = [];

    private float $clock = 1000.0;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/mintymcpserver-exporter-test-' . bin2hex(random_bytes(4)) . '/';
        $this->orders = $this->createMock(OrderRepository::class);
        $this->renderer = $this->createMock(OrderPdfRenderer::class);
    }

    protected function tearDown(): void
    {
        (new ExportStore($this->directory))->removeDirectory();
    }

    public function testExport_MoreOrdersThanTheLimit_GivesTheCursorOfTheLastOrderExported(): void
    {
        $this->orders->expects(self::once())->method('forExport')
            ->with(['valid' => true], null, 1, 100, 3)
            ->willReturn([self::row(101), self::row(105), self::row(110)]);
        $this->renderer->method('render')->willReturnCallback(
            static fn (int $idOrder, string $type): array => ['files' => [['name' => 'invoice-' . $idOrder . '.pdf', 'contents' => '%PDF']], 'missing' => null]
        );

        $result = $this->exporter()->export(['valid' => true], null, ['invoice'], false, 100, 2, 1, 4);

        self::assertTrue($result['has_more']);
        self::assertSame(105, $result['next_cursor']);
        self::assertSame([101, 105], array_column($result['orders'], 'id_order'));
        self::assertSame(['orders' => 2, 'files' => 2, 'links' => 0, 'missing' => 0], $result['totals']);
        self::assertMatchesRegularExpression('#^https://shop\.test/export\?id=[a-f0-9]{32}$#', $result['download']['url']);
        self::assertSame('orders-101-105.zip', $result['download']['file_name']);
        self::assertStringContainsString('cursor=105', $result['hint']);
    }

    public function testExport_LastPage_HasNoCursor(): void
    {
        $this->orders->method('forExport')->willReturn([self::row(7)]);
        $this->renderer->method('render')->willReturn(['files' => [['name' => 'invoice.pdf', 'contents' => '%PDF']], 'missing' => null]);

        $result = $this->exporter()->export([], [7], ['invoice'], false, 0, 25, 1, 4);

        self::assertFalse($result['has_more']);
        self::assertNull($result['next_cursor']);
    }

    public function testExport_DocumentNotAvailableOrFailing_IsListedAsMissing(): void
    {
        $this->orders->method('forExport')->willReturn([self::row(7)]);
        $this->renderer->method('render')->willReturnCallback(static function (int $idOrder, string $type): array {
            if ('delivery_slip' === $type) {
                throw new \RuntimeException('TCPDF failure');
            }

            return ['files' => [], 'missing' => 'The order has no invoice yet.'];
        });

        $result = $this->exporter()->export([], null, ['invoice', 'delivery_slip'], false, 0, 25, 1, 4);

        self::assertNull($result['download']);
        self::assertSame(['invoice', 'delivery_slip'], array_column($result['orders'][0]['missing'], 'document'));
        self::assertStringNotContainsString('TCPDF', (string) json_encode($result));
    }

    public function testExport_WithModules_HandsEachOrderToTheModulesAndKeepsTheirFiles(): void
    {
        $this->orders->method('forExport')->willReturn([self::row(7), self::row(8)]);
        $this->renderer->expects(self::never())->method('render');

        $result = $this->exporter()->export([], null, [], true, 0, 25, 1, 4);

        self::assertSame([7, 8], $this->collected);
        self::assertSame([['name' => 'print.zip', 'source' => 'printmodule']], $result['orders'][0]['files']);
        self::assertNotNull($result['download']);
    }

    public function testExport_TimeBudgetSpent_StopsThePageAndGivesTheCursorOfTheLastOrderExported(): void
    {
        $this->orders->method('forExport')->willReturn([self::row(7), self::row(8), self::row(9)]);
        // Each PDF takes 6 seconds; the budget is 10.
        $this->renderer->method('render')->willReturnCallback(function (int $idOrder): array {
            $this->clock += 6.0;

            return ['files' => [['name' => 'invoice.pdf', 'contents' => '%PDF']], 'missing' => null];
        });

        $result = $this->exporter(10.0)->export([], null, ['invoice'], false, 0, 3, 1, 4);

        self::assertSame([7, 8], array_column($result['orders'], 'id_order'));
        self::assertTrue($result['has_more']);
        self::assertSame(8, $result['next_cursor']);
        self::assertStringContainsString('stopped at 2 orders', $result['hint']);
        self::assertStringContainsString('cursor=8', $result['hint']);
    }

    public function testExport_FirstOrderAlreadyOverTheBudget_IsStillExported(): void
    {
        $this->orders->method('forExport')->willReturn([self::row(7), self::row(8)]);
        $this->renderer->method('render')->willReturnCallback(function (): array {
            $this->clock += 60.0;

            return ['files' => [['name' => 'invoice.pdf', 'contents' => '%PDF']], 'missing' => null];
        });

        $result = $this->exporter(10.0)->export([], null, ['invoice'], false, 0, 2, 1, 4);

        self::assertSame([7], array_column($result['orders'], 'id_order'));
        self::assertSame(7, $result['next_cursor']);
        self::assertNotNull($result['download']);
    }

    public function testExport_AfterTheArchiveIsWritten_NoStagedFileIsLeft(): void
    {
        $this->orders->method('forExport')->willReturn([self::row(7)]);
        $this->renderer->method('render')->willReturn(['files' => [['name' => 'invoice.pdf', 'contents' => '%PDF']], 'missing' => null]);

        $this->exporter()->export([], null, ['invoice'], false, 0, 25, 1, 4);

        self::assertSame([], glob($this->directory . 'staging-*') ?: []);
    }

    /**
     * @return iterable<string, array{int, float}>
     */
    public static function timeLimits(): iterable
    {
        yield 'no limit' => [0, 40.0];
        yield '30 seconds' => [30, 15.0];
        yield '5 seconds' => [5, 5.0];
        yield '300 seconds' => [300, 40.0];
    }

    #[DataProvider('timeLimits')]
    public function testTimeBudget_MaxExecutionTime_KeepsAMargin(int $maxExecutionTime, float $expected): void
    {
        self::assertSame($expected, OrderDocumentExporter::timeBudget($maxExecutionTime));
    }

    public function testExport_NoOrder_SaysSoWithoutArchive(): void
    {
        $this->orders->method('forExport')->willReturn([]);

        $result = $this->exporter()->export([], null, ['invoice'], true, 0, 25, 1, 4);

        self::assertNull($result['download']);
        self::assertSame([], $result['orders']);
        self::assertSame('No order matches: nothing to export.', $result['hint']);
    }

    private function exporter(float $timeBudget = OrderDocumentExporter::MAX_TIME_BUDGET): OrderDocumentExporter
    {
        return new OrderDocumentExporter(
            $this->orders,
            $this->renderer,
            new ExportStore($this->directory),
            $this->createMock(ModuleLogger::class),
            static fn (int $idOrder): object => (object) ['id' => $idOrder],
            function (object $order, OrderDocuments $documents, int $idShop): void {
                $this->collected[] = $order->id;
                $documents->from('printmodule')->addFile('print.zip', 'PK');
                $documents->from('mintymcpserver');
            },
            static fn (string $id): string => 'https://shop.test/export?id=' . $id,
            $timeBudget,
            fn (): float => $this->clock
        );
    }

    /**
     * @return array{id_order: int, reference: string}
     */
    private static function row(int $idOrder): array
    {
        return ['id_order' => $idOrder, 'reference' => 'REF' . $idOrder];
    }
}
