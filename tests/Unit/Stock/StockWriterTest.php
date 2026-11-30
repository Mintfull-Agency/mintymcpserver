<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Stock;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Stock\StockGateway;
use Mintfull\MintyMcpServer\Stock\StockRepository;
use Mintfull\MintyMcpServer\Stock\StockService;
use Mintfull\MintyMcpServer\Stock\StockWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class StockWriterTest extends TestCase
{
    private StockRepository&MockObject $repository;
    private StockGateway&MockObject $gateway;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(StockRepository::class);
        $this->gateway = $this->createMock(StockGateway::class);
        $this->repository->method('shopNames')->willReturn([1 => 'Main', 2 => 'Outlet']);
    }

    protected function tearDown(): void
    {
        \Shop::$multistore = false;
    }

    /**
     * @param array{0: ?int, 1: ?int} $values quantity, delta
     */
    #[DataProvider('quantityAndDelta')]
    public function testSetQuantity_NotExactlyOneOfQuantityAndDelta_IsRefused(array $values): void
    {
        $this->repository->expects(self::never())->method('product');
        $this->gateway->expects(self::never())->method('applyDelta');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('either quantity');

        $this->writer()->setQuantity(5, null, $values[0], $values[1], false, false, new \Employee(), 1, 1);
    }

    /**
     * @return array<string, array{array{0: ?int, 1: ?int}}>
     */
    public static function quantityAndDelta(): array
    {
        return [
            'neither' => [[null, null]],
            'both' => [[10, 2]],
        ];
    }

    public function testSetQuantity_UnknownProduct_IsNotFound(): void
    {
        $this->repository->method('product')->willReturn(null);

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('Product 5 does not exist on this shop.');

        $this->writer()->setQuantity(5, null, 3, null, false, false, new \Employee(), 1, 1);
    }

    public function testSetQuantity_ProductWithCombinationsWithoutCombination_IsRefused(): void
    {
        $this->givenProduct(combinations: [11, 12]);
        $this->gateway->expects(self::never())->method('applyDelta');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('has combinations');

        $this->writer()->setQuantity(5, null, 3, null, false, false, new \Employee(), 1, 1);
    }

    public function testSetQuantity_CombinationOfAnotherProduct_IsNotFound(): void
    {
        $this->givenProduct(combinations: [11, 12]);

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('Combination 99 is not one of product 5');

        $this->writer()->setQuantity(5, 99, 3, null, false, false, new \Employee(), 1, 1);
    }

    #[DataProvider('packsFromProducts')]
    public function testSetQuantity_PackCountedFromItsProducts_IsRefused(int $packStockType, int $shopDefault): void
    {
        $this->givenProduct(pack: true, packStockType: $packStockType);
        $this->gateway->method('defaultPackStockType')->willReturn($shopDefault);
        $this->gateway->expects(self::never())->method('applyDelta');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('takes its quantity from the products');

        $this->writer()->setQuantity(5, null, 3, null, false, false, new \Employee(), 1, 1);
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function packsFromProducts(): array
    {
        return [
            'products only' => [1, 0],
            'shop default is products only' => [3, 1],
        ];
    }

    public function testSetQuantity_PackCountingBoth_SaysItsProductsMoveToo(): void
    {
        $this->givenProduct(pack: true, packStockType: 2, quantity: 4);

        $result = $this->writer()->setQuantity(5, null, 6, null, false, true, new \Employee(), 1, 1);

        self::assertStringContainsString('stock of its products', (string) $result['note']);
    }

    public function testSetQuantity_DryRun_WritesNothingAndDescribesTheChange(): void
    {
        $this->givenProduct(quantity: 4);
        $this->gateway->expects(self::never())->method('applyDelta');

        $result = $this->writer()->setQuantity(5, null, 10, null, false, true, new \Employee(), 1, 1);

        self::assertTrue($result['dry_run']);
        self::assertTrue($result['would_change']);
        self::assertFalse($result['changed']);
        self::assertSame([4, 6, 10], [$result['previous_quantity'], $result['delta'], $result['quantity']]);
        self::assertFalse($result['all_shops_required']);
    }

    public function testSetQuantity_SameQuantity_ChangesNothing(): void
    {
        $this->givenProduct(quantity: 4);
        $this->gateway->expects(self::never())->method('applyDelta');

        $result = $this->writer()->setQuantity(5, null, 4, null, false, false, new \Employee(), 1, 1);

        self::assertFalse($result['changed']);
        self::assertSame(0, $result['delta']);
    }

    public function testSetQuantity_Quantity_AppliesTheDeltaAndReadsTheQuantityBack(): void
    {
        $this->givenProduct(combinations: [11], quantity: 4, combination: 11, after: 9);
        $employee = new \Employee();
        $this->gateway->expects(self::once())->method('applyDelta')->with(5, 11, 5, 1, $employee)->willReturn(true);

        $result = $this->writer()->setQuantity(5, 11, 9, null, false, false, $employee, 1, 1);

        self::assertTrue($result['changed']);
        self::assertFalse($result['dry_run']);
        self::assertSame(9, $result['quantity']);
        self::assertTrue($result['movement_saved']);
        self::assertArrayNotHasKey('warning', $result);
    }

    public function testSetQuantity_MovementNotSaved_ReportsTheChangeWithAWarning(): void
    {
        $this->givenProduct(quantity: 4, after: 9);
        $this->gateway->method('applyDelta')->willReturn(false);

        $result = $this->writer()->setQuantity(5, null, 9, null, false, false, new \Employee(), 1, 1);

        self::assertTrue($result['changed']);
        self::assertFalse($result['movement_saved']);
        self::assertStringContainsString('stock movement could not be saved', (string) $result['warning']);
    }

    public function testSetQuantity_NegativeDelta_IsAppliedAsIs(): void
    {
        $this->givenProduct(quantity: 4, after: 1);
        $this->gateway->expects(self::once())->method('applyDelta')->with(5, 0, -3, 1);

        $result = $this->writer()->setQuantity(5, null, null, -3, false, false, new \Employee(), 1, 1);

        self::assertSame([4, -3, 1], [$result['previous_quantity'], $result['delta'], $result['quantity']]);
    }

    public function testSetQuantity_SharedStockWithoutAllShops_IsRefusedNamingTheShops(): void
    {
        $this->givenProduct(quantity: 4, shops: [1, 2]);
        $this->gateway->expects(self::never())->method('applyDelta');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('shared with Outlet (2)');

        $this->writer()->setQuantity(5, null, 10, null, false, false, new \Employee(), 1, 1);
    }

    public function testSetQuantity_SharedStockDryRun_SaysAllShopsIsRequired(): void
    {
        $this->givenProduct(quantity: 4, shops: [1, 2]);

        $result = $this->writer()->setQuantity(5, null, 10, null, false, true, new \Employee(), 1, 1);

        self::assertTrue($result['all_shops_required']);
        self::assertSame([['id' => 2, 'name' => 'Outlet']], $result['stock_shared_with_shops']);
    }

    public function testSetQuantity_SharedStockWithAllShops_Writes(): void
    {
        $this->givenProduct(quantity: 4, shops: [1, 2], after: 10);
        $this->gateway->expects(self::once())->method('applyDelta');

        $result = $this->writer()->setQuantity(5, null, 10, null, true, false, new \Employee(), 1, 1);

        self::assertTrue($result['changed']);
    }

    #[DataProvider('dryRunValues')]
    public function testSetQuantity_SharedStockOnAShopTheEmployeeCannotManage_IsForbidden(bool $dryRun): void
    {
        \Shop::$multistore = true;
        $this->givenProduct(quantity: 4, shops: [1, 2]);
        $this->gateway->expects(self::never())->method('applyDelta');

        $this->expectException(ForbiddenException::class);

        $this->writer()->setQuantity(5, null, 10, null, true, $dryRun, new \Employee(), 1, 1);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function dryRunValues(): array
    {
        return ['dry run' => [true], 'write' => [false]];
    }

    /**
     * @param list<int> $combinations
     * @param list<int> $shops
     */
    private function givenProduct(
        array $combinations = [],
        bool $pack = false,
        int $packStockType = 3,
        int $quantity = 0,
        int $combination = 0,
        ?int $after = null,
        array $shops = [1],
    ): void {
        $this->repository->method('product')->willReturn([
            'id_product' => 5,
            'name' => 'Mug',
            'cache_is_pack' => $pack ? '1' : '0',
            'pack_stock_type' => (string) $packStockType,
        ]);
        $this->repository->method('combinations')->willReturn(array_map(
            static fn (int $id): array => ['id_product_attribute' => (string) $id],
            $combinations
        ));
        $this->repository->method('stockRows')->willReturnOnConsecutiveCalls(
            [$combination => ['quantity' => (string) $quantity]],
            [$combination => ['quantity' => (string) ($after ?? $quantity)]]
        );
        $this->repository->method('stockShopIds')->willReturn($shops);
    }

    private function writer(): StockWriter
    {
        return new StockWriter($this->repository, new StockService($this->repository), $this->gateway, $this->createStub(ModuleLogger::class));
    }
}
