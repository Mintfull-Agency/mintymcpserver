<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Order\OrderStateManager;
use Mintfull\MintyMcpServer\Order\OrderStateRepository;
use Mintfull\MintyMcpServer\Order\OrderStateStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class OrderStateManagerTest extends TestCase
{
    private OrderStateRepository&MockObject $repository;
    private OrderStateStore&MockObject $store;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(OrderStateRepository::class);
        $this->store = $this->createMock(OrderStateStore::class);
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('undeletableStates')]
    public function testDeleteOrderState_ProtectedOrUsedStatus_IsRefused(array $row, int $ordersInState, string $reason): void
    {
        $this->repository->method('orderState')->willReturn($row + self::state());
        $this->repository->method('ordersInState')->willReturn($ordersInState);
        $this->store->expects(self::never())->method('deleteOrderState');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage($reason);

        $this->manager()->deleteOrderState(20, false, new \Employee());
    }

    /**
     * @return array<string, array{array<string, mixed>, int, string}>
     */
    public static function undeletableStates(): array
    {
        return [
            'built-in' => [['unremovable' => 1], 0, 'built-in status'],
            'module status' => [['module_name' => 'ps_checkpayment'], 0, 'belongs to the module ps_checkpayment'],
            'current status of orders' => [[], 3, '3 order(s) currently have it'],
        ];
    }

    public function testDeleteOrderState_DryRunByDefault_DeletesNothing(): void
    {
        $this->repository->method('orderState')->willReturn(self::state());
        $this->store->expects(self::never())->method('deleteOrderState');

        self::assertTrue($this->manager()->deleteOrderState(20, true, new \Employee())['dry_run']);
    }

    public function testDeleteOrderState_Confirmed_SoftDeletes(): void
    {
        $this->repository->method('orderState')->willReturn(self::state());
        $this->store->expects(self::once())->method('deleteOrderState')->with(20);

        self::assertTrue($this->manager()->deleteOrderState(20, false, new \Employee())['deleted']);
    }

    public function testGetOrderState_UnknownStatus_IsNotFound(): void
    {
        $this->repository->method('orderState')->willReturn(null);

        $this->expectException(NotFoundException::class);

        $this->manager()->getOrderState(99);
    }

    public function testGetOrderState_Status_ExposesFlagsUnderToolNames(): void
    {
        $this->repository->method('orderState')->willReturn(['logable' => 1, 'delivery' => 1, 'send_email' => 1] + self::state());
        $this->repository->method('orderStateTranslations')->willReturn([
            ['id_lang' => 1, 'iso_code' => 'fr', 'name' => 'Livré', 'template' => 'delivered'],
            ['id_lang' => 2, 'iso_code' => 'en', 'name' => 'Delivered', 'template' => 'delivered'],
        ]);

        $state = $this->manager()->getOrderState(20);

        self::assertSame(['fr' => 'Livré', 'en' => 'Delivered'], $state['name']);
        self::assertTrue($state['counts_as_valid']);
        self::assertTrue($state['delivered']);
        self::assertSame(['fr' => 'delivered', 'en' => 'delivered'], $state['template']);
        self::assertTrue($state['deletable']);
    }

    public function testCreateOrderState_Flags_AreSavedUnderCoreNames(): void
    {
        $this->repository->method('orderState')->willReturn(self::state());
        $this->store->expects(self::once())->method('saveOrderState')
            ->with(null, ['name' => [1 => 'Prepared'], 'logable' => true, 'delivery' => false, 'color' => '#32CD32'])
            ->willReturn(20);

        $result = $this->manager()->createOrderState([1 => 'Prepared'], '#32CD32', ['counts_as_valid' => true, 'delivered' => false], null, new \Employee());

        self::assertSame(20, $result['id_order_state']);
    }

    public function testCreateOrderState_InvalidColor_IsRefused(): void
    {
        $this->store->expects(self::never())->method('saveOrderState');

        $this->expectException(InvalidArgumentsException::class);

        $this->manager()->createOrderState([1 => 'Prepared'], 'green', [], null, new \Employee());
    }

    public function testUpdateOrderState_NothingGiven_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Nothing to change');

        $this->manager()->updateOrderState(20, null, null, [], null, new \Employee());
    }

    #[DataProvider('builtInReturnStates')]
    public function testDeleteReturnState_BuiltIn_IsRefused(int $id): void
    {
        $this->repository->method('returnState')->willReturn(['id_order_return_state' => $id, 'color' => '#000000']);
        $this->store->expects(self::never())->method('deleteReturnState');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('built-in');

        $this->manager()->deleteReturnState($id, false, new \Employee());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function builtInReturnStates(): array
    {
        return ['first' => [1], 'last' => [5]];
    }

    public function testDeleteReturnState_UsedByReturns_IsRefused(): void
    {
        $this->repository->method('returnState')->willReturn(['id_order_return_state' => 6, 'color' => '#000000']);
        $this->repository->method('returnsInState')->willReturn(2);

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('2 merchandise return(s)');

        $this->manager()->deleteReturnState(6, false, new \Employee());
    }

    public function testDeleteReturnState_Confirmed_Deletes(): void
    {
        $this->repository->method('returnState')->willReturn(['id_order_return_state' => 6, 'color' => '#000000']);
        $this->store->expects(self::once())->method('deleteReturnState')->with(6);

        self::assertTrue($this->manager()->deleteReturnState(6, false, new \Employee())['deleted']);
    }

    public function testUpdateReturnState_CancellingOnOldVersion_WarnsItWasIgnored(): void
    {
        $this->repository->method('returnState')->willReturn(['id_order_return_state' => 6, 'color' => '#000000']);
        $this->store->method('supportsCancellingReturn')->willReturn(false);

        $result = $this->manager()->updateReturnState(6, null, null, true, new \Employee());

        self::assertArrayHasKey('warning', $result);
    }

    public function testListReturnStates_BuiltInOnes_AreFlagged(): void
    {
        $this->repository->method('returnStates')->willReturn([
            ['id_order_return_state' => 1, 'name' => 'Waiting', 'color' => '#4169E1'],
            ['id_order_return_state' => 6, 'name' => 'Custom', 'color' => '#000000'],
        ]);

        $states = $this->manager()->listReturnStates(1)['return_states'];

        self::assertTrue($states[0]['built_in']);
        self::assertFalse($states[1]['built_in']);
    }

    private function manager(): OrderStateManager
    {
        return new OrderStateManager($this->repository, $this->store);
    }

    /**
     * @return array<string, mixed>
     */
    private static function state(): array
    {
        return [
            'id_order_state' => 20, 'invoice' => 0, 'send_email' => 0, 'module_name' => null, 'color' => '#32CD32', 'unremovable' => 0,
            'hidden' => 0, 'logable' => 0, 'delivery' => 0, 'shipped' => 0, 'paid' => 0, 'pdf_invoice' => 0, 'pdf_delivery' => 0, 'deleted' => 0,
        ];
    }
}
