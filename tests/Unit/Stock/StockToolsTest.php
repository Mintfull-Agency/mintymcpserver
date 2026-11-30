<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Stock;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Stock\MovementFilter;
use Mintfull\MintyMcpServer\Stock\StockService;
use Mintfull\MintyMcpServer\Stock\StockWriter;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\StockTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class StockToolsTest extends TestCase
{
    private StockService&MockObject $service;
    private StockWriter&MockObject $writer;

    protected function setUp(): void
    {
        $this->service = $this->createMock(StockService::class);
        $this->writer = $this->createMock(StockWriter::class);
    }

    /**
     * @param array{0: Capability, 1: bool, 2: bool, 3: bool} $expected capability, readOnly, destructive, idempotent
     */
    #[DataProvider('expectedTools')]
    public function testGetTools_EachTool_HasItsCapabilityAndAnnotations(string $name, array $expected): void
    {
        $tool = $this->tool($name);

        self::assertSame($expected, [$tool->capability, $tool->readOnly, $tool->destructive, $tool->idempotent]);
    }

    /**
     * @return array<string, array{string, array{Capability, bool, bool, bool}}>
     */
    public static function expectedTools(): array
    {
        return [
            'stock_get' => ['stock_get', [Capability::STOCK_READ, true, false, true]],
            'stock_list_low' => ['stock_list_low', [Capability::STOCK_READ, true, false, true]],
            'stock_list_movements' => ['stock_list_movements', [Capability::STOCK_READ, true, false, true]],
            'stock_set_quantity' => ['stock_set_quantity', [Capability::STOCK_UPDATE, false, false, false]],
        ];
    }

    public function testGetTools_Arguments_AreSnakeCase(): void
    {
        foreach ($this->tools()->getTools() as $tool) {
            foreach (array_keys($tool->properties) as $property) {
                self::assertMatchesRegularExpression('/^[a-z]+(_[a-z]+)*$/', $property, $tool->name);
            }
        }
    }

    public function testSetQuantity_NoDryRunGiven_RunsADryRun(): void
    {
        $this->writer->expects(self::once())->method('setQuantity')
            ->with(5, null, 10, null, false, true)
            ->willReturn(['dry_run' => true]);

        $this->call('stock_set_quantity', ['product_id' => 5, 'quantity' => 10]);
    }

    public function testSetQuantity_NegativeQuantity_IsRefused(): void
    {
        $this->writer->expects(self::never())->method('setQuantity');

        $this->expectException(InvalidArgumentsException::class);

        $this->call('stock_set_quantity', ['product_id' => 5, 'quantity' => -1]);
    }

    public function testListMovements_Dates_CoverWholeDays(): void
    {
        $this->service->expects(self::once())->method('movements')
            ->with(self::callback(static fn (MovementFilter $filter): bool => '2026-11-01 00:00:00' === $filter->from
                && '2026-11-02 23:59:59' === $filter->to && 5 === $filter->idProduct))
            ->willReturn(['movements' => []]);

        $result = $this->call('stock_list_movements', ['product_id' => 5, 'date_from' => '2026-11-01', 'date_to' => '2026-11-02']);

        self::assertSame('fr', $result['language']);
    }

    public function testListLow_BadThreshold_IsRefused(): void
    {
        $this->service->expects(self::never())->method('lowStock');

        $this->expectException(InvalidArgumentsException::class);

        $this->call('stock_list_low', ['threshold' => 'low']);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function call(string $name, array $arguments): array
    {
        $result = ($this->tool($name)->handler)(new Args($arguments), $this->context());
        self::assertIsArray($result);

        return $result;
    }

    private function tool(string $name): ToolDefinition
    {
        foreach ($this->tools()->getTools() as $tool) {
            if ($name === $tool->name) {
                return $tool;
            }
        }

        self::fail($name . ' not registered');
    }

    private function tools(): StockTools
    {
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('resolveIdLang')->willReturn(1);
        $languages->method('isoCode')->willReturn('fr');

        return new StockTools($this->service, $this->writer, $languages);
    }

    private function context(): AuthContext
    {
        $effective = [Capability::STOCK_READ, Capability::STOCK_UPDATE];

        return new AuthContext(
            new Token(1, 1, 1, 'test', 'mcp_test', $effective, [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(),
            1,
            1,
            new AccessReport($effective, []),
            '127.0.0.1'
        );
    }
}
