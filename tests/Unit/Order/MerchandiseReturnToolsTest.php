<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\History\UndoPolicy;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Order\MerchandiseReturnService;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Tool\MerchandiseReturnTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class MerchandiseReturnToolsTest extends OrderTestCase
{
    private MerchandiseReturnService&MockObject $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = $this->createMock(MerchandiseReturnService::class);
    }

    /**
     * @param array{list<Capability>, bool, bool} $expected required rights, readOnly, destructive
     */
    #[DataProvider('expectedTools')]
    public function testGetTools_EachTool_HasTheRightsOfTheBackOfficePage(string $name, array $expected): void
    {
        $tool = self::tool($this->tools(), $name);

        self::assertSame($expected, [$tool->requiredCapabilities(), $tool->readOnly, $tool->destructive]);
        self::assertSame('AdminReturn', $tool->capability?->tabClassName());
    }

    /**
     * @return array<string, array{string, array{list<Capability>, bool, bool}}>
     */
    public static function expectedTools(): array
    {
        return [
            'list' => ['merchandise_returns_list', [[Capability::MERCHANDISE_RETURNS_READ], true, false]],
            'get' => ['merchandise_return_get', [[Capability::MERCHANDISE_RETURNS_READ], true, false]],
            'settings' => ['merchandise_return_settings', [[Capability::MERCHANDISE_RETURNS_READ], true, false]],
            'status' => ['merchandise_return_set_status', [[Capability::MERCHANDISE_RETURNS_UPDATE, Capability::MERCHANDISE_RETURNS_READ], false, false]],
            'remove' => ['merchandise_return_remove_product', [[Capability::MERCHANDISE_RETURNS_DELETE, Capability::MERCHANDISE_RETURNS_READ], false, true]],
        ];
    }

    public function testGetTools_NamesAndArguments_AreSnakeCase(): void
    {
        self::assertSnakeCaseArguments($this->tools()->getTools());
    }

    public function testGetTools_Writes_AreNeverRecordedInTheHistoryAndOfferADryRun(): void
    {
        foreach (['merchandise_return_set_status', 'merchandise_return_remove_product'] as $name) {
            $tool = self::tool($this->tools(), $name);
            self::assertFalse(UndoPolicy::records($tool), $name);
            self::assertArrayHasKey('dry_run', $tool->properties, $name);
        }
        // Setting the status the return already has is a no-op (no save, no e-mail).
        self::assertTrue(self::tool($this->tools(), 'merchandise_return_set_status')->idempotent);
        self::assertFalse(self::tool($this->tools(), 'merchandise_return_remove_product')->idempotent);
    }

    public function testRights_AreInTheOrdersGroupOnTheReturnsTab(): void
    {
        self::assertSame('orders', Capability::MERCHANDISE_RETURNS_READ->group());
        self::assertSame('ROLE_MOD_TAB_ADMINRETURN_READ', Capability::MERCHANDISE_RETURNS_READ->psRole());
        self::assertSame('ROLE_MOD_TAB_ADMINRETURN_UPDATE', Capability::MERCHANDISE_RETURNS_UPDATE->psRole());
        self::assertSame('ROLE_MOD_TAB_ADMINRETURN_DELETE', Capability::MERCHANDISE_RETURNS_DELETE->psRole());
        self::assertFalse(Capability::MERCHANDISE_RETURNS_READ->isWrite());
        self::assertNotContains(Capability::MERCHANDISE_RETURNS_UPDATE, Capability::presets()['catalog']);
    }

    public function testRegistry_ReadOnlyConnection_SeesNoWriteTool(): void
    {
        $registry = new ToolRegistry();
        $registry->addProvider($this->tools());
        $readOnly = self::context(array_values(array_filter(Capability::cases(), static fn (Capability $c): bool => $c->isWrite())));

        $visible = array_map(static fn (ToolDefinition $tool): string => $tool->name, $registry->visibleFor($readOnly));

        self::assertSame(['merchandise_returns_list', 'merchandise_return_get', 'merchandise_return_settings'], $visible);
    }

    public function testRegistry_UpdateWithoutRead_HidesTheStatusChange(): void
    {
        $registry = new ToolRegistry();
        $registry->addProvider($this->tools());

        $visible = array_map(static fn (ToolDefinition $tool): string => $tool->name, $registry->visibleFor(self::context([Capability::MERCHANDISE_RETURNS_READ])));

        self::assertSame([], $visible);
    }

    public function testList_Filters_ArePassedWithTheConnectionShopAndMaskingFlag(): void
    {
        $this->service->expects(self::once())->method('search')
            ->with(
                [
                    'states' => [1, 2],
                    'date_from' => '2026-11-01 00:00:00',
                    'date_to' => '2026-11-30 23:59:59',
                    'id_order' => 7,
                    'id_customer' => 3,
                    'reference' => 'XKBKNABJK',
                ],
                1,
                1,
                10,
                20,
                false
            )
            ->willReturn([]);

        $this->call('merchandise_returns_list', [
            'id_order_return_state' => [1, 2, 2],
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-30',
            'id_order' => 7,
            'id_customer' => 3,
            'reference' => 'XKBKNABJK',
            'limit' => 10,
            'offset' => 20,
        ], [Capability::PERSONAL_DATA_READ]);
    }

    public function testList_NoFilter_ListsEverythingNewestFirst(): void
    {
        $this->service->expects(self::once())->method('search')
            ->with(['states' => [], 'date_from' => null, 'date_to' => null, 'id_order' => null, 'id_customer' => null, 'reference' => null], 1, 1, 20, 0, true)
            ->willReturn([]);

        $this->call('merchandise_returns_list', []);
    }

    public function testList_InvalidStatus_IsRefusedBeforeTheService(): void
    {
        $this->service->expects(self::never())->method('search');

        $this->expectException(InvalidArgumentsException::class);

        $this->call('merchandise_returns_list', ['id_order_return_state' => [0]]);
    }

    public function testSetStatus_DefaultArguments_AreADryRun(): void
    {
        $this->service->expects(self::once())->method('setStatus')
            ->with(12, 3, true, 1, 1, self::anything(), true)
            ->willReturn([]);

        $this->call('merchandise_return_set_status', ['id_order_return' => 12, 'id_order_return_state' => 3]);
    }

    public function testSetStatus_WithoutPersonalData_PassesTheMaskingFlag(): void
    {
        $this->service->expects(self::once())->method('setStatus')
            ->with(12, 3, false, 1, 1, self::anything(), false)
            ->willReturn([]);

        $this->call('merchandise_return_set_status', ['id_order_return' => 12, 'id_order_return_state' => 3, 'dry_run' => false], [Capability::PERSONAL_DATA_READ]);
    }

    public function testRemoveProduct_DefaultArguments_AreADryRunWithoutCustomization(): void
    {
        $this->service->expects(self::once())->method('removeProduct')
            ->with(12, 40, 0, true, 1, 1, self::anything())
            ->willReturn([]);

        $this->call('merchandise_return_remove_product', ['id_order_return' => 12, 'id_order_detail' => 40]);
    }

    public function testSettings_OrderIsOptional(): void
    {
        $this->service->expects(self::exactly(2))->method('settings')
            ->willReturnCallback(static fn (?int $idOrder): array => ['id_order' => $idOrder]);

        $this->call('merchandise_return_settings', []);
        $this->call('merchandise_return_settings', ['id_order' => 7]);
    }

    private function tools(): MerchandiseReturnTools
    {
        return new MerchandiseReturnTools($this->service);
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<Capability> $without
     */
    private function call(string $name, array $arguments, array $without = []): void
    {
        (self::tool($this->tools(), $name)->handler)(new Args($arguments), self::context($without));
    }
}
