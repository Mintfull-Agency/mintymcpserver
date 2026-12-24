<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure;

use Mintfull\MintyMcpServer\CatalogStructure\ShopContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ShopContextTest extends TestCase
{
    /** @var array{0: int, 1: int|null} */
    private array $saved;

    protected function setUp(): void
    {
        $this->saved = \Shop::$context;
    }

    protected function tearDown(): void
    {
        \Shop::$context = $this->saved;
    }

    /**
     * The context of the token on the MCP endpoint, or any the employee picked in the back office.
     *
     * @return iterable<string, array{0: int, 1: int|null}>
     */
    public static function previousContexts(): iterable
    {
        yield 'one shop' => [\Shop::CONTEXT_SHOP, 3];
        yield 'one shop group' => [\Shop::CONTEXT_GROUP, 2];
        yield 'all shops' => [\Shop::CONTEXT_ALL, null];
    }

    #[DataProvider('previousContexts')]
    public function testRun_InAnotherShop_RunsThereThenPutsThePreviousContextBack(int $context, ?int $id): void
    {
        \Shop::setContext($context, $id);

        $seen = ShopContext::run(\Shop::CONTEXT_SHOP, 5, static fn (): array => \Shop::$context);

        self::assertSame([\Shop::CONTEXT_SHOP, 5], $seen);
        self::assertSame([$context, $id], \Shop::$context);
    }

    public function testRun_CallThrows_PutsThePreviousContextBack(): void
    {
        \Shop::setContext(\Shop::CONTEXT_ALL);

        try {
            ShopContext::run(\Shop::CONTEXT_SHOP, 5, static function (): void {
                throw new \RuntimeException('refused');
            });
            self::fail('The exception of the call should go through.');
        } catch (\RuntimeException $e) {
            self::assertSame('refused', $e->getMessage());
        }

        self::assertSame([\Shop::CONTEXT_ALL, null], \Shop::$context);
    }
}
