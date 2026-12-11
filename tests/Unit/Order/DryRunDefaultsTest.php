<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Order\OrderDetailsReader;
use Mintfull\MintyMcpServer\Order\OrderEditor;
use Mintfull\MintyMcpServer\Service\AddressService;
use Mintfull\MintyMcpServer\Service\CartRuleService;
use Mintfull\MintyMcpServer\Service\CategoryService;
use Mintfull\MintyMcpServer\Service\CustomerService;
use Mintfull\MintyMcpServer\Service\OrderService;
use Mintfull\MintyMcpServer\Service\OrderWriteService;
use Mintfull\MintyMcpServer\Service\ProductService;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\AddressTools;
use Mintfull\MintyMcpServer\Tool\CartRuleTools;
use Mintfull\MintyMcpServer\Tool\CategoryTools;
use Mintfull\MintyMcpServer\Tool\CustomerTools;
use Mintfull\MintyMcpServer\Tool\OrderEditTools;
use Mintfull\MintyMcpServer\Tool\OrderTools;
use Mintfull\MintyMcpServer\Tool\ProductTools;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Issue #9: the irreversible tools run as a dry run unless dry_run=false is passed; the order
 * writes that are not irreversible only preview when asked to.
 */
final class DryRunDefaultsTest extends OrderTestCase
{
    /**
     * tool => [service class, service method, arguments of the call, position of $dryRun, default]
     *
     * @return iterable<string, array{string, class-string, string, array<string, mixed>, int, bool}>
     */
    public static function tools(): iterable
    {
        yield 'product_delete' => ['product_delete', ProductService::class, 'delete', ['id_product' => 3], 3, true];
        yield 'category_delete' => ['category_delete', CategoryService::class, 'delete', ['id_category' => 3], 3, true];
        yield 'customer_delete' => ['customer_delete', CustomerService::class, 'delete', ['id_customer' => 3], 4, true];
        yield 'cart_rule_delete' => ['cart_rule_delete', CartRuleService::class, 'delete', ['id_cart_rule' => 3], 4, true];
        yield 'address_delete' => ['address_delete', AddressService::class, 'delete', ['id_address' => 3], 4, true];
        yield 'order_cancel' => ['order_cancel', OrderWriteService::class, 'cancel', ['id_order' => 3], 4, true];
        yield 'order_update' => ['order_update', OrderWriteService::class, 'update', ['id_order' => 3, 'internal_note' => 'x'], 7, false];
        yield 'order_add_payment' => ['order_add_payment', OrderEditor::class, 'addPayment', ['id_order' => 3, 'amount' => 10, 'payment_method' => 'Bank transfer'], 9, false];
        yield 'order_add_discount' => ['order_add_discount', OrderEditor::class, 'addDiscount', ['id_order' => 3, 'name' => 'Gesture', 'type' => 'free_shipping'], 7, false];
        yield 'order_create' => ['order_create', OrderWriteService::class, 'create', [
            'id_customer' => 3,
            'products' => [['id_product' => 1, 'quantity' => 1]],
            'payment_module' => 'ps_wirepayment',
            'id_order_state' => 1,
        ], 11, false];
    }

    /**
     * @param class-string $service
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('tools')]
    public function testHandler_WithoutDryRun_UsesTheDefaultOfTheTool(string $name, string $service, string $method, array $arguments, int $position, bool $default): void
    {
        self::assertSame([$default], $this->dryRunsPassed($name, $service, $method, [$arguments], $position));
    }

    /**
     * @param class-string $service
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('tools')]
    public function testHandler_ExplicitDryRun_IsPassedThrough(string $name, string $service, string $method, array $arguments, int $position, bool $default): void
    {
        self::assertSame(
            [true, false],
            $this->dryRunsPassed($name, $service, $method, [$arguments + ['dry_run' => true], $arguments + ['dry_run' => false]], $position)
        );
    }

    /**
     * @param class-string $service
     */
    #[DataProvider('tools')]
    public function testGetTools_DryRun_IsDeclaredWithItsDefault(string $name, string $service, string $method, array $arguments, int $position, bool $default): void
    {
        $tool = $this->tool_($name, $this->createMock($service));

        self::assertArrayHasKey('dry_run', $tool->properties);
        self::assertStringContainsString($default ? 'true (default)' : '(default false)', (string) $tool->properties['dry_run']['description']);
        self::assertNotContains('dry_run', $tool->required);
    }

    public function testGetTools_OrderCreate_DeclaresAnOptionalIdempotencyKey(): void
    {
        $tool = $this->tool_('order_create', $this->createMock(OrderWriteService::class));

        self::assertArrayHasKey('idempotency_key', $tool->properties);
        self::assertNotContains('idempotency_key', $tool->required);
        self::assertStringContainsString('idempotency_key', $tool->description);
    }

    public function testHandler_OrderCreate_PassesTheIdempotencyKey(): void
    {
        $writer = $this->createMock(OrderWriteService::class);
        $writer->expects(self::once())->method('create')
            ->with(self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), false, 'order-2026-0001')
            ->willReturn([]);

        ($this->tool_('order_create', $writer)->handler)(new Args([
            'id_customer' => 3,
            'products' => [['id_product' => 1, 'quantity' => 1]],
            'payment_module' => 'ps_wirepayment',
            'id_order_state' => 1,
            'idempotency_key' => 'order-2026-0001',
        ]), self::context());
    }

    /**
     * @param class-string $service
     * @param list<array<string, mixed>> $calls
     *
     * @return list<bool>
     */
    private function dryRunsPassed(string $name, string $service, string $method, array $calls, int $position): array
    {
        $passed = [];
        $mock = $this->createMock($service);
        $mock->expects(self::exactly(count($calls)))->method($method)->willReturnCallback(
            static function (mixed ...$arguments) use (&$passed, $position): array {
                $passed[] = $arguments[$position];

                return [];
            }
        );

        $tool = $this->tool_($name, $mock);
        foreach ($calls as $arguments) {
            ($tool->handler)(new Args($arguments), self::context());
        }

        return $passed;
    }

    private function tool_(string $name, object $service): ToolDefinition
    {
        $languages = $this->createStub(LanguageResolver::class);
        $provider = match (true) {
            $service instanceof ProductService => new ProductTools($service, $languages),
            $service instanceof CategoryService => new CategoryTools($service, $languages),
            $service instanceof CustomerService => new CustomerTools($service, $languages),
            $service instanceof CartRuleService => new CartRuleTools($service, $languages),
            $service instanceof AddressService => new AddressTools($service),
            $service instanceof OrderWriteService => new OrderTools($this->createMock(OrderService::class), $service),
            $service instanceof OrderEditor => new OrderEditTools($this->createMock(OrderDetailsReader::class), $service),
            default => self::fail('No tool provider for ' . $service::class),
        };

        return self::tool($provider, $name);
    }
}
