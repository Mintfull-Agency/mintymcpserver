<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Stock;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Stock\MovementFilter;
use Mintfull\MintyMcpServer\Stock\StockRepository;
use Mintfull\MintyMcpServer\Stock\StockService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class StockServiceTest extends TestCase
{
    private StockRepository&MockObject $repository;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(StockRepository::class);
        $this->repository->method('shopNames')->willReturn([1 => 'Main', 2 => 'Outlet']);
    }

    public function testProductStock_UnknownProduct_IsNotFound(): void
    {
        $this->repository->method('product')->willReturn(null);

        $this->expectException(NotFoundException::class);

        (new StockService($this->repository))->productStock(5, 1, 1);
    }

    public function testProductStock_WithCombinations_ListsEachOneWithItsAttributesAndThreshold(): void
    {
        $this->givenProduct(threshold: null);
        $this->repository->method('combinations')->willReturn([
            ['id_product_attribute' => '11', 'reference' => 'MUG-S', 'low_stock_threshold' => '3', 'low_stock_alert' => '1', 'default_on' => '1'],
            ['id_product_attribute' => '12', 'reference' => 'MUG-L', 'low_stock_threshold' => null, 'low_stock_alert' => '0', 'default_on' => null],
        ]);
        $this->repository->method('attributeLabels')->with([11, 12], 1)->willReturn([11 => 'Size - S', 12 => 'Size - L']);
        $this->repository->method('stockRows')->willReturn([
            0 => ['quantity' => '7', 'physical_quantity' => '9', 'reserved_quantity' => '2', 'location' => '', 'out_of_stock' => '2'],
            11 => ['quantity' => '2', 'physical_quantity' => '3', 'reserved_quantity' => '1', 'location' => 'A1', 'out_of_stock' => '0'],
        ]);
        $this->repository->method('stockShopIds')->willReturn([1]);

        $result = (new StockService($this->repository))->productStock(5, 1, 1);

        self::assertTrue($result['has_combinations']);
        self::assertSame(7, $result['quantity']);
        self::assertSame(['combination_id' => 11, 'attributes' => 'Size - S', 'reference' => 'MUG-S', 'default' => true], array_slice($result['combinations'][0], 0, 4));
        self::assertTrue($result['combinations'][0]['below_threshold']);
        self::assertSame('deny_orders', $result['combinations'][0]['when_out_of_stock']);
        // A combination without a stock row reads as zero; without a level, no verdict.
        self::assertSame(0, $result['combinations'][1]['quantity']);
        self::assertNull($result['combinations'][1]['below_threshold']);
        self::assertArrayNotHasKey('stock_shared_with_shops', $result);
    }

    #[DataProvider('simpleProducts')]
    public function testProductStock_ProductWithoutCombinations_ComparesWithItsOwnLevel(?string $threshold, int $quantity, ?bool $expected): void
    {
        $this->givenProduct(threshold: $threshold);
        $this->repository->method('combinations')->willReturn([]);
        $this->repository->method('stockRows')->willReturn([0 => ['quantity' => (string) $quantity]]);
        $this->repository->method('stockShopIds')->willReturn([1]);

        $result = (new StockService($this->repository))->productStock(5, 1, 1);

        self::assertSame($expected, $result['below_threshold']);
        self::assertArrayNotHasKey('combinations', $result);
    }

    /**
     * @return array<string, array{?string, int, ?bool}>
     */
    public static function simpleProducts(): array
    {
        return [
            'under' => ['5', 2, true],
            'at the level' => ['5', 5, true],
            'above' => ['5', 6, false],
            'no level' => [null, 0, null],
        ];
    }

    public function testProductStock_SharedStock_NamesTheOtherShops(): void
    {
        $this->givenProduct(threshold: null);
        $this->repository->method('combinations')->willReturn([]);
        $this->repository->method('stockRows')->willReturn([]);
        $this->repository->method('stockShopIds')->willReturn([1, 2]);

        $result = (new StockService($this->repository))->productStock(5, 1, 1);

        self::assertSame([['id' => 2, 'name' => 'Outlet']], $result['stock_shared_with_shops']);
    }

    public function testLowStock_Rows_AreMappedWithTheirAttributes(): void
    {
        $this->repository->method('lowStock')->willReturn(['rows' => [
            ['id_product' => '5', 'id_product_attribute' => '11', 'name' => 'Mug', 'reference' => 'MUG-S', 'quantity' => '-1',
                'threshold_used' => '3', 'own_threshold' => '3', 'active' => '1', 'supplier' => null],
        ], 'total' => 4]);
        $this->repository->method('attributeLabels')->with([11], 1)->willReturn([11 => 'Size - S']);

        $result = (new StockService($this->repository))->lowStock(null, false, null, null, 1, 1, 20, 0);

        self::assertSame(-1, $result['items'][0]['quantity']);
        self::assertSame('Size - S', $result['items'][0]['attributes']);
        self::assertSame([1, 4], [$result['returned'], $result['total_count']]);
        self::assertIsString($result['threshold']);
    }

    public function testMovements_CombinationWithoutProduct_IsRefused(): void
    {
        $this->repository->expects(self::never())->method('movements');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('combination_id needs product_id');

        (new StockService($this->repository))->movements(new MovementFilter(null, 11), 1, 1, 20, 0);
    }

    public function testMovements_ReversedPeriod_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);

        (new StockService($this->repository))->movements(new MovementFilter(from: '2026-11-20 00:00:00', to: '2026-11-01 23:59:59'), 1, 1, 20, 0);
    }

    public function testMovements_Rows_AreSignedAndNamed(): void
    {
        $this->repository->method('movements')->willReturn(['rows' => [
            ['id_stock_mvt' => '8', 'date_add' => '2026-11-19 10:00:00', 'id_product' => '5', 'id_product_attribute' => '0', 'name' => 'Mug',
                'reference' => 'MUG', 'sign' => '-1', 'physical_quantity' => '2', 'id_stock_mvt_reason' => '3', 'reason' => 'Customer order',
                'id_order' => '42', 'id_employee' => '0', 'employee_firstname' => null, 'employee_lastname' => null],
            ['id_stock_mvt' => '7', 'date_add' => '2026-11-18 10:00:00', 'id_product' => '5', 'id_product_attribute' => '0', 'name' => 'Mug',
                'reference' => 'MUG', 'sign' => '1', 'physical_quantity' => '10', 'id_stock_mvt_reason' => '11', 'reason' => 'Employee edition',
                'id_order' => null, 'id_employee' => '1', 'employee_firstname' => 'Ada', 'employee_lastname' => 'Admin'],
        ], 'total' => 2]);
        $this->repository->method('movementReasons')->willReturn([['id_stock_mvt_reason' => '3', 'name' => 'Customer order', 'sign' => '-1']]);

        $result = (new StockService($this->repository))->movements(new MovementFilter(5), 1, 1, 20, 0);

        self::assertSame([-2, 10], array_column($result['movements'], 'quantity'));
        self::assertSame([42, null], array_column($result['movements'], 'order_id'));
        self::assertSame(['', 'Ada Admin'], array_column($result['movements'], 'employee'));
        self::assertSame([['reason_id' => 3, 'name' => 'Customer order', 'sign' => -1]], $result['reasons']);
    }

    private function givenProduct(?string $threshold): void
    {
        $this->repository->method('product')->willReturn([
            'id_product' => '5', 'name' => 'Mug', 'reference' => 'MUG', 'id_supplier' => '0', 'supplier' => null, 'active' => '1',
            'low_stock_threshold' => $threshold, 'low_stock_alert' => '0', 'cache_is_pack' => '0', 'pack_stock_type' => '3',
        ]);
    }
}
