<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Combination;

use Mintfull\MintyMcpServer\Combination\CombinationGateway;
use Mintfull\MintyMcpServer\Combination\CombinationRepository;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure\CatalogStructureTestCase;
use Mintfull\MintyMcpServer\Tool\CombinationTools;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Product 7 "Pull" (standard, 30.00 tax excluded) on shop 1, sizes S (1) and M (2) of group 1,
 * colours Red (8) and Blue (11) of group 2.
 */
final class CombinationToolsTest extends CatalogStructureTestCase
{
    private CombinationRepository&MockObject $repository;
    private CombinationGateway&MockObject $gateway;
    private CombinationTools $tools;

    /** @var array<string, mixed> */
    private array $product = [
        'id_product' => 7,
        'product_type' => 'standard',
        'is_virtual' => false,
        'cache_is_pack' => false,
        'id_shop_default' => 1,
        'price' => 30.0,
        'name' => 'Pull',
    ];

    /** @var array<int, array{attribute_ids: list<int>, shops: list<int>}> */
    private array $existing = [];

    /** @var list<array<string, mixed>> combinations of the product on shop 1 */
    private array $rows = [];

    /** @var list<string> gateway calls, in order */
    private array $calls = [];

    /** Run after each gateway delete, as the database would change. */
    private ?\Closure $afterDelete = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = $this->createMock(CombinationRepository::class);
        $this->gateway = $this->createMock(CombinationGateway::class);
        $this->tools = new CombinationTools($this->repository, $this->gateway, $this->scope(), $this->languages(), $this->createStub(ModuleLogger::class));

        $this->repository->method('product')->willReturnCallback(fn (int $id): ?array => 7 === $id ? $this->product : null);
        $this->repository->method('productOf')->willReturnCallback(fn (int $id): int => [] !== $this->rowsOf([$id]) ? 7 : 0);
        $this->repository->method('existingCombinations')->willReturnCallback(fn (): array => $this->existing);
        $this->repository->method('productShops')->willReturn([1]);
        $this->repository->method('productImages')->willReturn([90, 91]);
        $this->repository->method('combinationShops')->willReturnCallback(fn (int $id): array => $this->shops['product_attribute:' . $id] ?? [1]);
        $this->repository->method('combinations')->willReturnCallback(
            fn (int $idProduct, int $idShop, int $idLang, int $limit, int $offset, ?array $only = null): array => null === $only ? $this->rows : $this->rowsOf($only)
        );
        $this->repository->method('combinationIdsOnShop')->willReturnCallback(fn (): array => array_column($this->rows, 'id_product_attribute'));
        $this->repository->method('attributeValues')->willReturnCallback(static fn (array $ids): array => array_intersect_key([
            1 => ['id_attribute' => 1, 'id_attribute_group' => 1, 'name' => 'S', 'group_name' => 'Size', 'group_position' => 0, 'position' => 0, 'on_shop' => true],
            2 => ['id_attribute' => 2, 'id_attribute_group' => 1, 'name' => 'M', 'group_name' => 'Size', 'group_position' => 0, 'position' => 1, 'on_shop' => true],
            8 => ['id_attribute' => 8, 'id_attribute_group' => 2, 'name' => 'Red', 'group_name' => 'Colour', 'group_position' => 1, 'position' => 0, 'on_shop' => true],
            11 => ['id_attribute' => 11, 'id_attribute_group' => 2, 'name' => 'Blue', 'group_name' => 'Colour', 'group_position' => 1, 'position' => 1, 'on_shop' => true],
            12 => ['id_attribute' => 12, 'id_attribute_group' => 2, 'name' => 'Green', 'group_name' => 'Colour', 'group_position' => 1, 'position' => 2, 'on_shop' => false],
        ], array_flip($ids)));

        foreach (['setProductType', 'generate', 'setDefault', 'assertValid', 'update', 'setImages', 'delete'] as $method) {
            $this->gateway->method($method)->willReturnCallback(function (mixed ...$args) use ($method): mixed {
                $this->calls[] = $method . '(' . implode(', ', array_map(static fn (mixed $arg): string => is_array($arg) ? (string) json_encode($arg) : (string) $arg, $args)) . ')';
                if ('delete' === $method && null !== $this->afterDelete) {
                    ($this->afterDelete)();
                }

                return 'generate' === $method ? [50, 51] : null;
            });
        }
    }

    public function testGetTools_EachTool_HasItsCapabilityAndAnnotations(): void
    {
        $this->assertToolContracts($this->tools, [
            'combinations_list' => [Capability::PRODUCTS_READ, true, false, true],
            'combinations_generate' => [Capability::PRODUCTS_UPDATE, false, false, true],
            'combination_update' => [Capability::PRODUCTS_UPDATE, false, false, true],
            'combinations_bulk_update' => [Capability::PRODUCTS_UPDATE, false, false, true],
            'combinations_delete' => [Capability::PRODUCTS_UPDATE, false, true, false],
        ]);
    }

    public function testList_Combinations_ShowsNamesPricesAndImages(): void
    {
        $this->rows = [self::row(40, [1, 8], ['price_impact' => 2.5, 'default' => true, 'image_ids' => [90]])];
        $this->repository->method('countOnShop')->willReturn(1);

        $result = $this->call($this->tools, 'combinations_list', ['product_id' => 7]);

        self::assertSame(1, $result['total']);
        self::assertSame('Size: S, Colour: Red', $result['combinations'][0]['name']);
        self::assertSame(32.5, $result['combinations'][0]['price_tax_excl']);
        self::assertSame([90], $result['combinations'][0]['image_ids']);
        self::assertSame([90, 91], $result['product_image_ids']);
        self::assertSame('fr', $result['language']);
    }

    public function testList_UnknownProduct_IsNotFound(): void
    {
        $this->expectException(NotFoundException::class);

        $this->call($this->tools, 'combinations_list', ['product_id' => 8]);
    }

    public function testGenerate_DryRun_ReportsTheMissingCombinationsAndWritesNothing(): void
    {
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1]]];
        $this->repository->method('productLevelStock')->willReturn([]);

        $result = $this->call($this->tools, 'combinations_generate', ['product_id' => 7, 'attribute_value_ids' => [8, 1, 2]]);

        self::assertTrue($result['dry_run']);
        self::assertSame('combinations', $result['product_type_after']);
        self::assertSame(1, $result['to_create_count']);
        self::assertSame([['attribute_value_ids' => [2, 8], 'name' => 'Size: M, Colour: Red']], $result['to_create']);
        self::assertSame([40], $result['already_there_ids']);
        self::assertSame([['attribute_group_id' => 1, 'group' => 'Size', 'values' => ['S', 'M']], ['attribute_group_id' => 2, 'group' => 'Colour', 'values' => ['Red']]], $result['groups']);
        self::assertSame([], $this->calls);
    }

    public function testGenerate_StandardProduct_SetsTheTypeFirstThenCreatesAndSetsTheDefault(): void
    {
        $this->repository->method('productLevelStock')->willReturn([]);
        $this->repository->method('defaultCombination')->willReturnOnConsecutiveCalls(0, 50);

        $result = $this->call($this->tools, 'combinations_generate', ['product_id' => 7, 'attribute_value_ids' => [1, 2, 8], 'dry_run' => false]);

        self::assertSame([
            'setProductType(7, 1, combinations)',
            'generate(7, [[1,8],[2,8]], [1])',
            'setDefault(7, 50, 1, 1)',
        ], $this->calls);
        self::assertSame([['combination_id' => 50, 'name' => 'Size: S, Colour: Red'], ['combination_id' => 51, 'name' => 'Size: M, Colour: Red']], $result['created']);
        self::assertSame(50, $result['default_combination_id']);
    }

    public function testGenerate_ProductWithCombinationsAndADefault_KeepsItsTypeAndDefault(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1]]];
        $this->repository->method('defaultCombination')->willReturn(40);
        $this->repository->expects(self::never())->method('productLevelStock');

        $this->call($this->tools, 'combinations_generate', ['product_id' => 7, 'attribute_value_ids' => [1, 2, 8, 11], 'dry_run' => false]);

        self::assertSame(['generate(7, [[1,11],[2,8],[2,11]], [1])'], $this->calls);
    }

    public function testGenerate_NothingCreated_PutsTheProductTypeBack(): void
    {
        $this->repository->method('productLevelStock')->willReturn([]);
        $gateway = $this->createMock(CombinationGateway::class);
        $gateway->method('generate')->willThrowException(new ToolException('PrestaShop could not save combination 1 of 2 (database error).'));
        $gateway->expects(self::exactly(2))->method('setProductType')->willReturnCallback(function (int $id, int $shop, string $type): void {
            $this->calls[] = $type;
        });
        $tools = new CombinationTools($this->repository, $gateway, $this->scope(), $this->languages(), $this->createStub(ModuleLogger::class));

        try {
            $this->call($tools, 'combinations_generate', ['product_id' => 7, 'attribute_value_ids' => [1, 2, 8], 'dry_run' => false]);
            self::fail('The error should go up.');
        } catch (ToolException $e) {
            self::assertStringContainsString('could not save combination 1 of 2', $e->getMessage());
        }
        self::assertSame(['combinations', 'standard'], $this->calls);
    }

    public function testGenerate_StandardProductWithStock_IsRefused(): void
    {
        $this->repository->method('productLevelStock')->willReturn([['id_shop' => 1, 'quantity' => 12]]);

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('Product #7 still holds 12 in stock');

        try {
            $this->call($this->tools, 'combinations_generate', ['product_id' => 7, 'attribute_value_ids' => [1, 8]]);
        } finally {
            self::assertSame([], $this->calls);
        }
    }

    /**
     * @param array<string, mixed> $product
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('typesWithoutCombinations')]
    public function testGenerate_PackOrVirtualProduct_IsRefused(array $product, string $message): void
    {
        $this->product = $product + $this->product;

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        $this->call($this->tools, 'combinations_generate', ['product_id' => 7, 'attribute_value_ids' => [1, 8]]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function typesWithoutCombinations(): iterable
    {
        yield 'pack' => [['product_type' => 'pack', 'cache_is_pack' => true], 'Product #7 is a pack product'];
        yield 'virtual' => [['product_type' => 'virtual', 'is_virtual' => true], 'Product #7 is a virtual product'];
    }

    public function testGenerate_UnknownOrOffShopValue_IsRefused(): void
    {
        try {
            $this->call($this->tools, 'combinations_generate', ['product_id' => 7, 'attribute_value_ids' => [1, 99]]);
            self::fail('An unknown value should be refused.');
        } catch (InvalidArgumentsException $e) {
            self::assertSame('No attribute value #99.', $e->getMessage());
        }

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('The attribute value #12 (or its group) is not on this shop.');

        $this->call($this->tools, 'combinations_generate', ['product_id' => 7, 'attribute_value_ids' => [1, 12]]);
    }

    public function testGenerate_NoValue_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);

        $this->call($this->tools, 'combinations_generate', ['product_id' => 7, 'attribute_value_ids' => []]);
    }

    public function testUpdate_DefaultAndImages_SetsTheDefaultBeforeTheValues(): void
    {
        // An undo goes in reverse order: the default must be recorded before the update of the fields.
        $this->rows = [self::row(46, [1, 8], ['default' => false, 'image_ids' => [90]])];

        $result = $this->call($this->tools, 'combination_update', [
            'combination_id' => 46,
            'reference' => ' REF-46 ',
            'price_impact_tax_excl' => 2.5,
            'available_date' => '',
            'default' => true,
            'image_ids' => [91],
        ]);

        self::assertSame([
            'assertValid(46, 1, {"reference":"REF-46","price":2.5,"available_date":"0000-00-00"}, {"reference":"reference","price":"price_impact_tax_excl","available_date":"available_date"})',
            'setDefault(7, 46, 1, 1)',
            'update(46, 1, {"reference":"REF-46","price":2.5,"available_date":"0000-00-00"}, {"reference":"reference","price":"price_impact_tax_excl","available_date":"available_date"})',
            'setImages(7, 46, [91])',
        ], $this->calls);
        self::assertTrue($result['updated']);
    }

    public function testUpdate_SameImages_AreNotWritten(): void
    {
        $this->rows = [self::row(46, [1, 8], ['image_ids' => [90]])];

        $this->call($this->tools, 'combination_update', ['combination_id' => 46, 'image_ids' => [90]]);

        self::assertSame(['assertValid(46, 1, [], [])', 'update(46, 1, [], [])'], $this->calls);
    }

    public function testUpdate_ImageOfAnotherProduct_IsRefused(): void
    {
        $this->rows = [self::row(46, [1, 8])];

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Image #95 is not an image of product #7 on this shop.');

        $this->call($this->tools, 'combination_update', ['combination_id' => 46, 'image_ids' => [90, 95]]);
    }

    public function testUpdate_ReferenceOfACombinationOnTwoShops_NeedsAllShops(): void
    {
        $this->rows = [self::row(46, [1, 8])];
        $this->shops['product_attribute:46'] = [1, 2];

        try {
            $this->call($this->tools, 'combination_update', ['combination_id' => 46, 'reference' => 'X']);
            self::fail('The change should be refused without all_shops.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('is also on Outlet (2)', $e->getMessage());
        }
        self::assertSame([], $this->calls);

        $result = $this->call($this->tools, 'combination_update', ['combination_id' => 46, 'reference' => 'X', 'all_shops' => true]);

        self::assertSame([['id_shop' => 2, 'name' => 'Outlet']], $result['other_shops']);
    }

    public function testUpdate_ShopValueOfACombinationOnTwoShops_IsAllowed(): void
    {
        $this->rows = [self::row(46, [1, 8])];
        $this->shops['product_attribute:46'] = [1, 2];

        $result = $this->call($this->tools, 'combination_update', ['combination_id' => 46, 'minimal_quantity' => 3]);

        self::assertSame([], $result['other_shops']);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedUpdates')]
    public function testUpdate_RefusedArguments_ChangeNothing(array $arguments, string $exception): void
    {
        $this->rows = [self::row(46, [1, 8])];

        $this->expectException($exception);

        try {
            $this->call($this->tools, 'combination_update', $arguments);
        } finally {
            self::assertSame([], $this->calls);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, class-string<\Throwable>}>
     */
    public static function refusedUpdates(): iterable
    {
        yield 'nothing to change' => [['combination_id' => 46], InvalidArgumentsException::class];
        yield 'default false' => [['combination_id' => 46, 'default' => false], InvalidArgumentsException::class];
        yield 'unknown combination' => [['combination_id' => 47, 'reference' => 'X'], NotFoundException::class];
        yield 'minimal quantity 0' => [['combination_id' => 46, 'minimal_quantity' => 0], InvalidArgumentsException::class];
        yield 'reference too long' => [['combination_id' => 46, 'reference' => str_repeat('x', 65)], InvalidArgumentsException::class];
        yield 'bad date' => [['combination_id' => 46, 'available_date' => '31/12/2026'], InvalidArgumentsException::class];
    }

    public function testBulkUpdate_DryRun_ReportsOnlyTheCombinationsThatChange(): void
    {
        $this->rows = [self::row(40, [1, 8], ['price_impact' => 2.0]), self::row(41, [2, 8])];
        $this->repository->method('combinationsWithValues')->with(7, 1, [8])->willReturn([40, 41]);

        $result = $this->call($this->tools, 'combinations_bulk_update', ['product_id' => 7, 'attribute_value_ids' => [8], 'price_impact_tax_excl' => 2]);

        self::assertSame(2, $result['matched']);
        self::assertSame(1, $result['to_change']);
        self::assertSame([['combination_id' => 41, 'name' => 'Size: M, Colour: Red', 'changes' => ['price_impact_tax_excl' => ['now' => 0.0, 'new' => 2.0]]]], $result['combinations']);
        self::assertSame([], $this->calls);
    }

    public function testBulkUpdate_Run_UpdatesEachCombinationThatChanges(): void
    {
        $this->rows = [self::row(40, [1, 8], ['low_stock_alert' => true]), self::row(41, [2, 8])];

        $result = $this->call($this->tools, 'combinations_bulk_update', ['product_id' => 7, 'low_stock_alert' => true, 'dry_run' => false]);

        self::assertSame(1, $result['updated']);
        self::assertSame(['update(41, 1, {"low_stock_alert":true}, {"low_stock_alert":"low_stock_alert"})'], $this->calls);
    }

    public function testBulkUpdate_BothSelections_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Give combination_ids or attribute_value_ids, not both.');

        $this->call($this->tools, 'combinations_bulk_update', ['product_id' => 7, 'combination_ids' => [40], 'attribute_value_ids' => [8], 'weight_impact' => 1]);
    }

    public function testDelete_NeitherIdsNorAll_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);

        $this->call($this->tools, 'combinations_delete', ['product_id' => 7]);
    }

    public function testDelete_DryRun_ReportsStockPacksAndTheTypeAfter(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->rows = [self::row(40, [1, 8], ['quantity' => 4, 'default' => true]), self::row(41, [2, 8], ['quantity' => 3])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1]], 41 => ['attribute_ids' => [2, 8], 'shops' => [1]]];
        $this->repository->method('packsHolding')->willReturn([['id_product' => 15, 'name' => 'Lot']]);

        $result = $this->call($this->tools, 'combinations_delete', ['product_id' => 7, 'all' => true]);

        self::assertSame(2, $result['to_delete_count']);
        self::assertSame(7, $result['stock_lost']);
        self::assertSame([['id_product' => 15, 'name' => 'Lot']], $result['packs_losing_them']);
        self::assertSame('standard', $result['product_type_after']);
        self::assertFalse($result['undoable']);
        self::assertSame([], $this->calls);
    }

    public function testDelete_TheDefaultCombination_MakesTheFirstOneLeftTheDefault(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->rows = [self::row(40, [1, 8]), self::row(46, [2, 8], ['default' => true]), self::row(47, [2, 11])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1]], 46 => ['attribute_ids' => [2, 8], 'shops' => [1]], 47 => ['attribute_ids' => [2, 11], 'shops' => [1]]];
        $this->repository->method('defaultCombination')->willReturn(0);

        $this->call($this->tools, 'combinations_delete', ['product_id' => 7, 'combination_ids' => [46], 'dry_run' => false]);

        self::assertSame(['delete(46, [1], [1], 1)', 'setDefault(7, 40, 1, 1)'], $this->calls);
    }

    public function testDelete_TheLastCombinations_MakesTheProductStandard(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->rows = [self::row(40, [1, 8], ['default' => true])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1]]];
        $this->afterDelete = function (): void {
            $this->existing = [];
        };

        $result = $this->call($this->tools, 'combinations_delete', ['product_id' => 7, 'all' => true, 'dry_run' => false]);

        self::assertSame(['delete(40, [1], [1], 1)', 'setProductType(7, 1, standard)'], $this->calls);
        self::assertSame(1, $result['deleted']);
    }

    public function testDelete_CombinationOnAnotherShop_NeedsAllShopsAndDeletesItEverywhere(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->rows = [self::row(40, [1, 8]), self::row(41, [2, 8], ['default' => true])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1, 2]], 41 => ['attribute_ids' => [2, 8], 'shops' => [1]]];
        $this->shops['product_attribute:40'] = [1, 2];

        try {
            $this->call($this->tools, 'combinations_delete', ['product_id' => 7, 'combination_ids' => [40], 'dry_run' => false]);
            self::fail('The deletion should be refused without all_shops.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('Outlet (2)', $e->getMessage());
        }
        self::assertSame([], $this->calls);

        $this->call($this->tools, 'combinations_delete', ['product_id' => 7, 'combination_ids' => [40], 'all_shops' => true, 'dry_run' => false]);

        self::assertSame(['delete(40, [1,2], [1,2], 1)'], $this->calls);
    }

    /**
     * @param list<int> $ids
     *
     * @return list<array<string, mixed>>
     */
    private function rowsOf(array $ids): array
    {
        return array_values(array_filter($this->rows, static fn (array $row): bool => in_array($row['id_product_attribute'], $ids, true)));
    }

    /**
     * @param list<int> $values
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function row(int $id, array $values, array $overrides = []): array
    {
        $names = [1 => ['Size', 'S'], 2 => ['Size', 'M'], 8 => ['Colour', 'Red'], 11 => ['Colour', 'Blue']];

        return $overrides + [
            'id_product_attribute' => $id,
            'attributes' => array_map(static fn (int $value): array => [
                'id_attribute_group' => 'Size' === $names[$value][0] ? 1 : 2,
                'group' => $names[$value][0],
                'id_attribute' => $value,
                'value' => $names[$value][1],
            ], $values),
            'reference' => '',
            'ean13' => '',
            'upc' => '',
            'mpn' => '',
            'isbn' => '',
            'supplier_reference' => '',
            'price_impact' => 0.0,
            'weight_impact' => 0.0,
            'wholesale_price' => 0.0,
            'unit_price_impact' => 0.0,
            'ecotax' => 0.0,
            'minimal_quantity' => 1,
            'low_stock_threshold' => null,
            'low_stock_alert' => false,
            'available_date' => null,
            'default' => false,
            'quantity' => 0,
            'image_ids' => [],
        ];
    }
}
