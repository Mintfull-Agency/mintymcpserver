<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Service\AddressService;
use Mintfull\MintyMcpServer\Service\CartRuleService;
use Mintfull\MintyMcpServer\Service\CategoryService;
use Mintfull\MintyMcpServer\Service\CustomerService;
use Mintfull\MintyMcpServer\Service\ProductService;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\AddressTools;
use Mintfull\MintyMcpServer\Tool\CartRuleTools;
use Mintfull\MintyMcpServer\Tool\CategoryTools;
use Mintfull\MintyMcpServer\Tool\CustomerTools;
use Mintfull\MintyMcpServer\Tool\ProductTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The delete tools only describe the deletion unless dry_run=false is passed (issue #9).
 */
final class DeleteToolsDryRunTest extends TestCase
{
    /**
     * @return iterable<string, array{string, class-string, string, int}>
     */
    public static function deleteTools(): iterable
    {
        // tool, service, argument, position of dry_run among the service arguments
        yield 'product_delete' => ['product_delete', ProductService::class, 'id_product', 3];
        yield 'customer_delete' => ['customer_delete', CustomerService::class, 'id_customer', 4];
        yield 'category_delete' => ['category_delete', CategoryService::class, 'id_category', 3];
        yield 'address_delete' => ['address_delete', AddressService::class, 'id_address', 4];
        yield 'cart_rule_delete' => ['cart_rule_delete', CartRuleService::class, 'id_cart_rule', 4];
    }

    /**
     * @param class-string $service
     */
    #[DataProvider('deleteTools')]
    public function testHandler_DryRunDefaultOrFalse_ReachesTheService(string $name, string $service, string $argument, int $position): void
    {
        $passed = [];
        $mock = $this->createMock($service);
        $mock->expects(self::exactly(2))->method('delete')->willReturnCallback(static function (mixed ...$args) use (&$passed, $position): array {
            $passed[] = $args[$position];

            return [];
        });
        $tool = $this->tool($name, $mock);

        ($tool->handler)(new Args([$argument => 5]), $this->context());
        ($tool->handler)(new Args([$argument => 5, 'dry_run' => false]), $this->context());

        self::assertSame([true, false], $passed, 'Without dry_run nothing is deleted.');
    }

    /**
     * @param class-string $service
     */
    #[DataProvider('deleteTools')]
    public function testGetTools_DeleteTool_OffersDryRunAndSaysHowToConfirm(string $name, string $service): void
    {
        $tool = $this->tool($name, $this->createMock($service));

        self::assertArrayHasKey('dry_run', $tool->properties);
        self::assertStringContainsString('dry_run=false', $tool->description);
        self::assertTrue($tool->destructive);
    }

    private function tool(string $name, object $service): ToolDefinition
    {
        $languages = $this->createStub(LanguageResolver::class);
        $provider = match (true) {
            $service instanceof ProductService => new ProductTools($service, $languages),
            $service instanceof CustomerService => new CustomerTools($service, $languages),
            $service instanceof CategoryService => new CategoryTools($service, $languages),
            $service instanceof AddressService => new AddressTools($service),
            $service instanceof CartRuleService => new CartRuleTools($service, $languages),
            default => self::fail('Unknown service ' . $service::class),
        };
        self::assertInstanceOf(ToolProviderInterface::class, $provider);
        foreach ($provider->getTools() as $tool) {
            if ($name === $tool->name) {
                return $tool;
            }
        }

        self::fail($name . ' not registered');
    }

    private function context(): AuthContext
    {
        return new AuthContext(
            new Token(1, 1, 1, 'test', 'mcp_test', [], [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(),
            1,
            1,
            new AccessReport([], []),
            '127.0.0.1'
        );
    }
}
