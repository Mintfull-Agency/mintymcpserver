<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Order\OrderStateManager;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\OrderStatusTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class OrderStatusToolsTest extends OrderTestCase
{
    private OrderStateManager&MockObject $manager;
    private LanguageResolver&MockObject $languages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = $this->createMock(OrderStateManager::class);
        $this->languages = $this->createMock(LanguageResolver::class);
        $this->languages->method('resolveIdLang')->willReturn(1);
        $this->languages->method('toLangValues')->willReturnCallback(static fn (mixed $value): array => is_string($value) ? [1 => $value, 2 => $value] : [1 => 'x']);
    }

    /**
     * @param array{Capability, bool, bool} $expected capability, readOnly, destructive
     */
    #[DataProvider('expectedTools')]
    public function testGetTools_EachTool_HasItsCapability(string $name, array $expected): void
    {
        $tool = self::tool($this->tools(), $name);

        self::assertSame($expected, [$tool->capability, $tool->readOnly, $tool->destructive]);
    }

    /**
     * @return array<string, array{string, array{Capability, bool, bool}}>
     */
    public static function expectedTools(): array
    {
        return [
            'order_state_get' => ['order_state_get', [Capability::ORDER_STATUSES_READ, true, false]],
            'order_state_create' => ['order_state_create', [Capability::ORDER_STATUSES_CREATE, false, false]],
            'order_state_update' => ['order_state_update', [Capability::ORDER_STATUSES_UPDATE, false, false]],
            'order_state_delete' => ['order_state_delete', [Capability::ORDER_STATUSES_DELETE, false, true]],
            'order_return_states_list' => ['order_return_states_list', [Capability::ORDER_STATUSES_READ, true, false]],
            'order_return_state_create' => ['order_return_state_create', [Capability::ORDER_STATUSES_CREATE, false, false]],
            'order_return_state_update' => ['order_return_state_update', [Capability::ORDER_STATUSES_UPDATE, false, false]],
            'order_return_state_delete' => ['order_return_state_delete', [Capability::ORDER_STATUSES_DELETE, false, true]],
        ];
    }

    public function testGetTools_NamesAndArguments_AreSnakeCase(): void
    {
        self::assertSnakeCaseArguments($this->tools()->getTools());
    }

    public function testCreate_NameAndFlags_FillEveryLanguageAndKeepOnlyGivenFlags(): void
    {
        $this->manager->expects(self::once())->method('createOrderState')
            ->with([1 => 'Prepared', 2 => 'Prepared'], null, ['shipped' => true], null)
            ->willReturn([]);

        $this->call('order_state_create', ['name' => 'Prepared', 'shipped' => true]);
    }

    public function testCreate_WithoutName_IsRefused(): void
    {
        $this->manager->expects(self::never())->method('createOrderState');

        $this->expectException(InvalidArgumentsException::class);

        $this->call('order_state_create', ['paid' => true]);
    }

    public function testDelete_WithoutDryRun_DefaultsToADryRun(): void
    {
        $this->manager->expects(self::once())->method('deleteOrderState')->with(20, true)->willReturn([]);

        $this->call('order_state_delete', ['id_order_state' => 20]);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function call(string $name, array $arguments): void
    {
        (self::tool($this->tools(), $name)->handler)(new Args($arguments), self::context());
    }

    private function tools(): OrderStatusTools
    {
        return new OrderStatusTools($this->manager, $this->languages);
    }
}
