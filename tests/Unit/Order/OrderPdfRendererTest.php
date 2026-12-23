<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Order\OrderPdfRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderPdfRendererTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedValues = [];
    private string $savedNumber = '';

    protected function setUp(): void
    {
        $this->savedValues = \Configuration::$values;
        $this->savedNumber = \OrderInvoice::$formatted;
    }

    protected function tearDown(): void
    {
        \Configuration::$values = $this->savedValues;
        \OrderInvoice::$formatted = $this->savedNumber;
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function documents(): iterable
    {
        yield 'invoice' => [OrderPdfRenderer::INVOICE, '#IN', 'invoice-IN000123.pdf'];
        yield 'invoice, year in the number' => [OrderPdfRenderer::INVOICE, '#FA2026/', 'invoice-FA2026-000123.pdf'];
        yield 'delivery slip' => [OrderPdfRenderer::DELIVERY_SLIP, 'DE', 'delivery-slip-DE000045.pdf'];
        yield 'delivery slip, slash in the prefix' => [OrderPdfRenderer::DELIVERY_SLIP, 'BL/2026/', 'delivery-slip-BL-2026-000045.pdf'];
        yield 'credit slip, slash in the prefix' => [OrderPdfRenderer::CREDIT_SLIP, 'AV/', 'credit-slip-AV-000006.pdf'];
        yield 'credit slip, backslash in the prefix' => [OrderPdfRenderer::CREDIT_SLIP, 'AV\\', 'credit-slip-AV-000006.pdf'];
    }

    #[DataProvider('documents')]
    public function testRender_NumberOrPrefix_GivesAFileNameWithoutSubFolder(string $type, string $prefix, string $name): void
    {
        \OrderInvoice::$formatted = $prefix . '000123';
        \Configuration::$values['PS_DELIVERY_PREFIX'] = $prefix;
        \Configuration::$values['PS_CREDIT_SLIP_PREFIX'] = $prefix;

        $result = (new OrderPdfRenderer())->render(7, $type);

        self::assertSame([$name], array_column($result['files'], 'name'));
        self::assertNull($result['missing']);
    }
}
