<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Order\OrderInspector;
use Mintfull\MintyMcpServer\Order\OrderLocator;
use Mintfull\MintyMcpServer\Repository\OrderRepository;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Shared helpers of the order tests: an order of shop 1 described by OrderInspector::facts().
 */
abstract class OrderTestCase extends TestCase
{
    protected OrderRepository&MockObject $orders;
    protected OrderInspector&MockObject $inspector;

    /** @var array<string, mixed> */
    private static array $configurationBackup = [];

    protected function setUp(): void
    {
        $this->orders = $this->createMock(OrderRepository::class);
        $this->orders->method('isVisibleInShop')->willReturn(true);
        $this->inspector = $this->createMock(OrderInspector::class);
        self::$configurationBackup = \Configuration::$values;
        \Configuration::$values['PS_ORDER_RETURN'] = 1;
        \Configuration::$values['PS_INVOICE'] = 1;
        \Configuration::$values['PS_OS_CANCELED'] = 6;
    }

    protected function tearDown(): void
    {
        \Shop::$multistore = false;
        \Configuration::$values = self::$configurationBackup;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    protected function givenOrder(array $overrides = []): void
    {
        $this->inspector->method('facts')->willReturn(self::facts($overrides));
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    protected static function facts(array $overrides = []): array
    {
        return $overrides + [
            'id_order' => 7,
            'reference' => 'XKBKNABJK',
            'id_shop' => 1,
            'id_lang' => 1,
            'id_customer' => 3,
            'id_currency' => 1,
            'currency' => 'EUR',
            'id_carrier' => 2,
            'id_address_delivery' => 10,
            'id_address_invoice' => 10,
            'current_state' => 2,
            'state_name' => 'Payment accepted',
            'valid' => true,
            'paid' => true,
            'has_payments' => true,
            'shipped' => false,
            'delivered' => false,
            'has_invoice' => false,
            'refund_tax_included' => true,
            'total_discounts' => 0.0,
            'total_paid_real' => 60.0,
            'totals' => [
                'products_tax_excl' => 41.67,
                'products_tax_incl' => 50.0,
                'discounts_tax_incl' => 0.0,
                'shipping_tax_excl' => 8.33,
                'shipping_tax_incl' => 10.0,
                'paid_tax_excl' => 50.0,
                'paid_tax_incl' => 60.0,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    protected static function line(int $id, array $overrides = []): array
    {
        return $overrides + [
            'id_order_detail' => $id,
            'id_order_invoice' => 0,
            'product_id' => 100 + $id,
            'product_attribute_id' => 0,
            'id_customization' => 0,
            'product_name' => 'Product ' . $id,
            'product_reference' => 'REF' . $id,
            'product_quantity' => 2,
            'product_quantity_refunded' => 0,
            'product_quantity_return' => 0,
            'unit_price_tax_excl' => 20.833333,
            'unit_price_tax_incl' => 25.0,
            'total_price_tax_excl' => 41.666667,
            'total_price_tax_incl' => 50.0,
            'total_refunded_tax_excl' => 0,
            'total_refunded_tax_incl' => 0,
        ];
    }

    protected function locator(): OrderLocator
    {
        return new OrderLocator($this->orders, $this->inspector);
    }

    protected static function employee(): \Employee
    {
        $employee = new \Employee();
        $employee->id = 5;

        return $employee;
    }

    protected static function tool(ToolProviderInterface $provider, string $name): ToolDefinition
    {
        foreach ($provider->getTools() as $tool) {
            if ($name === $tool->name) {
                return $tool;
            }
        }

        self::fail($name . ' not registered');
    }

    /**
     * @param list<Capability> $without capabilities the connection does not hold
     */
    protected static function context(array $without = []): AuthContext
    {
        $effective = array_values(array_filter(Capability::cases(), static fn (Capability $c): bool => !in_array($c, $without, true)));

        return new AuthContext(
            new Token(1, 5, 1, 'test', 'mcp_test', $effective, [], null, null, null, null, new \DateTimeImmutable()),
            self::employee(),
            1,
            1,
            new AccessReport($effective, []),
            '127.0.0.1'
        );
    }

    /**
     * @param list<ToolDefinition> $tools
     */
    protected static function assertSnakeCaseArguments(array $tools): void
    {
        foreach ($tools as $tool) {
            self::assertMatchesRegularExpression('/^[a-z]+(_[a-z]+)*$/', $tool->name);
            self::assertLessThanOrEqual(64, strlen($tool->name));
            foreach (array_keys($tool->properties) as $property) {
                self::assertMatchesRegularExpression('/^[a-z]+(_[a-z]+)*$/', $property, $tool->name);
            }
        }
    }
}
