<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Combination;

use Mintfull\MintyMcpServer\Combination\CombinationGateway;
use Mintfull\MintyMcpServer\Combination\CombinationRepository;
use Mintfull\MintyMcpServer\Combination\GenerationFailed;
use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\ObjectRights;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\DryRun;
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
        'id_supplier' => 0,
        'price' => 30.0,
        'ecotax' => 0.0,
        'name' => 'Pull',
    ];

    /** @var array<int, array{attribute_ids: list<int>, shops: list<int>}> */
    private array $existing = [];

    /** @var list<array<string, mixed>> combinations of the product on shop 1 */
    private array $rows = [];

    /** @var list<string> gateway calls, in order */
    private array $calls = [];

    /** @var list<int> shops of the product */
    private array $productShops = [1];

    /** @var array<int, int> default combination by shop */
    private array $defaults = [];

    /** Run after each gateway delete, as the database would change. */
    private ?\Closure $afterDelete = null;

    /** @var array<int, string> suppliers of the product on shop 1, by id */
    private array $productSuppliers = [];

    private bool $ecotaxEnabled = true;
    /** The core takes a combination out of some shops only (PrestaShop 8.1+). */
    private bool $leavesShopsAlone = true;
    /** Supplier ids whose row the core refuses (ObjectModel validation). */
    private array $invalidSupplierRows = [];
    /** The multistore feature is on. */
    private bool $multistoreActive = true;
    /** @var array<int, list<int>> attribute values missing from a shop, by shop */
    private array $attributesOffShop = [];
    /** A gateway delete fails with this message. */
    private ?string $deleteFails = null;
    /** A gateway delete fails with an error that is not a ToolException (a hooked module). */
    private bool $deleteCrashes = false;

    /** @var list<array{id_specific_price: int, id_product_attribute: int, id_shop: int}> */
    private array $specificPrices = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = $this->createMock(CombinationRepository::class);
        $this->gateway = $this->createMock(CombinationGateway::class);
        $this->tools = new CombinationTools($this->repository, $this->gateway, $this->scope(), $this->languages(), $this->createStub(ModuleLogger::class), $this->priceGuard());

        $this->repository->method('product')->willReturnCallback(fn (int $id): ?array => 7 === $id ? $this->product : null);
        $this->repository->method('productOf')->willReturnCallback(fn (int $id): int => [] !== $this->rowsOf([$id]) ? 7 : 0);
        $this->repository->method('existingCombinations')->willReturnCallback(fn (): array => $this->existing);
        $this->repository->method('productShops')->willReturnCallback(fn (): array => $this->productShops);
        $this->repository->method('productImages')->willReturn([90, 91]);
        $this->repository->method('productSuppliers')->willReturnCallback(fn (): array => $this->productSuppliers);
        $this->repository->method('ecotaxEnabled')->willReturnCallback(fn (): bool => $this->ecotaxEnabled);
        $this->repository->method('currencyId')->willReturnCallback(static fn (string $iso): int => ['EUR' => 1, 'USD' => 2][strtoupper($iso)] ?? 0);
        $this->repository->method('specificPricesOf')->willReturnCallback(fn (int $idProduct, array $ids, int $limit = 100): array => array_slice($this->specificPrices, 0, $limit));
        $this->repository->method('countSpecificPricesOf')->willReturnCallback(fn (): int => count($this->specificPrices));
        $this->gateway->method('canLeaveSomeShops')->willReturnCallback(fn (): bool => $this->leavesShopsAlone);
        $this->gateway->method('multistoreActive')->willReturnCallback(fn (): bool => $this->multistoreActive);
        $this->repository->method('specificPriceShopsOf')->willReturnCallback(fn (): array => array_values(array_unique(array_column($this->specificPrices, 'id_shop'))));
        $this->repository->method('combinationShops')->willReturnCallback(fn (int $id): array => $this->shops['product_attribute:' . $id] ?? [1]);
        $this->repository->method('combinations')->willReturnCallback(
            fn (int $idProduct, int $idShop, int $idLang, int $limit, int $offset, ?array $only = null): array => null === $only ? $this->rows : $this->rowsOf($only)
        );
        $this->repository->method('defaultCombination')->willReturnCallback(fn (int $idProduct, int $idShop): int => $this->defaults[$idShop] ?? 0);
        $this->repository->method('combinationGroups')->willReturnCallback(function (): array {
            $groups = [];
            foreach ($this->existing as $combination) {
                foreach ($combination['attribute_ids'] as $value) {
                    $groups[] = in_array($value, [1, 2, 3], true) ? 1 : 2;
                }
            }
            $groups = array_values(array_unique($groups));
            sort($groups);

            return $groups;
        });
        $this->repository->method('combinationIdsOnShop')->willReturnCallback(fn (): array => array_column($this->rows, 'id_product_attribute'));
        $this->repository->method('attributeValues')->willReturnCallback(fn (array $ids, int $idShop = 1): array => array_map(
            fn (array $value): array => ['on_shop' => $value['on_shop'] && !in_array($value['id_attribute'], $this->attributesOffShop[$idShop] ?? [], true)] + $value,
            array_intersect_key([
            1 => ['id_attribute' => 1, 'id_attribute_group' => 1, 'name' => 'S', 'group_name' => 'Size', 'group_position' => 0, 'position' => 0, 'on_shop' => true],
            2 => ['id_attribute' => 2, 'id_attribute_group' => 1, 'name' => 'M', 'group_name' => 'Size', 'group_position' => 0, 'position' => 1, 'on_shop' => true],
            8 => ['id_attribute' => 8, 'id_attribute_group' => 2, 'name' => 'Red', 'group_name' => 'Colour', 'group_position' => 1, 'position' => 0, 'on_shop' => true],
            11 => ['id_attribute' => 11, 'id_attribute_group' => 2, 'name' => 'Blue', 'group_name' => 'Colour', 'group_position' => 1, 'position' => 1, 'on_shop' => true],
            12 => ['id_attribute' => 12, 'id_attribute_group' => 2, 'name' => 'Green', 'group_name' => 'Colour', 'group_position' => 1, 'position' => 2, 'on_shop' => false],
            ], array_flip($ids))
        ));

        foreach (['setProductType', 'generate', 'setDefault', 'assertValid', 'update', 'setImages', 'delete', 'syncDefaultCache', 'copyToShop', 'setSupplier', 'assertSupplierValid'] as $method) {
            $this->gateway->method($method)->willReturnCallback(function (mixed ...$args) use ($method): mixed {
                $this->calls[] = $method . '(' . implode(', ', array_map(static fn (mixed $arg): string => is_array($arg) ? (string) json_encode($arg) : (null === $arg ? 'null' : (string) $arg), $args)) . ')';
                if ('setDefault' === $method) {
                    $this->defaults[$args[2]] = $args[1];
                }
                if ('assertSupplierValid' === $method && in_array($args[2], $this->invalidSupplierRows, true)) {
                    throw new InvalidArgumentsException('Field "suppliers" is invalid.', 'Nothing was changed on this combination.');
                }
                if ('delete' === $method && $this->deleteCrashes) {
                    throw new \RuntimeException('SQL error in /var/www/html/modules/acme/acme.php');
                }
                if ('delete' === $method && null !== $this->deleteFails) {
                    throw new ToolException($this->deleteFails);
                }
                if ('delete' === $method) {
                    // The combination goes from the shops given, and with it their default flag.
                    $this->defaults = array_filter($this->defaults, static fn (int $id, int $shop): bool => $id !== $args[0] || !in_array($shop, $args[1], true), ARRAY_FILTER_USE_BOTH);
                    if (null !== $this->afterDelete) {
                        ($this->afterDelete)();
                    }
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
            'combinations_set_shops' => [Capability::PRODUCTS_UPDATE, false, true, true],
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
        $this->defaults = [1 => 40];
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
        $tools = new CombinationTools($this->repository, $gateway, $this->scope(), $this->languages(), $this->createStub(ModuleLogger::class), $this->priceGuard());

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
        self::assertSame(['assertValid(40, 1, {"price":2}, {"price":"price_impact_tax_excl"})'], $this->calls);
    }

    /**
     * @return iterable<string, array{float, float, int, bool}>
     */
    public static function impactLimitProvider(): iterable
    {
        // The product is 30 € tax excluded; the default limit is 50 %.
        yield 'rise below the limit' => [0.0, 10.0, 50, false];
        yield 'rise at the limit' => [0.0, 15.0, 50, false];
        yield 'rise above the limit' => [0.0, 16.0, 50, true];
        yield 'fall below the limit' => [10.0, -5.0, 50, false];
        yield 'fall above the limit' => [10.0, -11.0, 50, true];
        yield 'rise above, limit 0' => [0.0, 100.0, 0, false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('impactLimitProvider')]
    public function testUpdate_NewImpact_IsRefusedAboveTheMaximumPriceChange(float $impact, float $newImpact, int $limit, bool $refused): void
    {
        \Configuration::$values[ModuleSettings::KEY_MAX_PRICE_CHANGE_PERCENT] = $limit;
        $this->rows = [self::row(46, [1, 8], ['price_impact' => $impact])];

        try {
            $result = $this->call($this->tools, 'combination_update', ['combination_id' => 46, 'price_impact_tax_excl' => $newImpact]);
            self::assertFalse($refused, 'The change should be refused.');
            self::assertTrue($result['updated']);
        } catch (ConflictException $e) {
            self::assertTrue($refused, $e->getMessage());
            self::assertStringContainsString('combination #46 of product #7', $e->getMessage());
            self::assertStringContainsString('"Maximum price change (%)"', $e->getMessage());
            // Refused before anything was written.
            self::assertNotContains('update', array_map(static fn (string $call): string => strtok($call, '('), $this->calls));
        }
    }

    public function testUpdate_ImpactAboveTheLimitConfirmed_WritesItAndAudits(): void
    {
        $this->rows = [self::row(46, [1, 8])];
        $this->auditLog->expects(self::once())->method('add')->willReturn(3);

        $result = $this->call($this->tools, 'combination_update', ['combination_id' => 46, 'price_impact_tax_excl' => 30, 'confirm_over_limit' => true]);

        self::assertTrue($result['updated']);
        self::assertSame(100.0, $result['over_limit'][0]['value_percent']);
    }

    /**
     * @return iterable<string, array{bool, float, float, bool}>
     */
    public static function ecotaxLimitProvider(): iterable
    {
        // The product is 30 € tax excluded; the default limit is 50 %.
        yield 'ecotax on, above the limit' => [true, 0.0, 16.0, true];
        yield 'ecotax on, below the limit' => [true, 0.0, 10.0, false];
        yield 'ecotax on, the product ecotax already applies' => [true, 2.0, 2.0, false];
        yield 'ecotax off, not a price change' => [false, 0.0, 16.0, false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ecotaxLimitProvider')]
    public function testUpdate_NewEcotax_IsMeasuredWhenTheEcotaxIsOn(bool $enabled, float $productEcotax, float $ecotax, bool $refused): void
    {
        $this->ecotaxEnabled = $enabled;
        $this->product['ecotax'] = $productEcotax;
        $this->rows = [self::row(46, [1, 8])];

        try {
            $result = $this->call($this->tools, 'combination_update', ['combination_id' => 46, 'ecotax_tax_excl' => $ecotax]);
            self::assertFalse($refused, 'The change should be refused.');
            self::assertTrue($result['updated']);
            self::assertArrayNotHasKey('over_limit', $result);
        } catch (ConflictException $e) {
            self::assertTrue($refused, $e->getMessage());
            self::assertStringContainsString('combination #46 of product #7', $e->getMessage());
            self::assertNotContains('update', array_map(static fn (string $call): string => strtok($call, '('), $this->calls));
        }
    }

    public function testBulkUpdate_EcotaxAboveTheLimit_DryRunSaysItWouldBeRefused(): void
    {
        $this->rows = [self::row(40, [1, 8])];

        $dryRun = $this->call($this->tools, 'combinations_bulk_update', ['product_id' => 7, 'ecotax_tax_excl' => 20]);

        self::assertSame('combination #40 of product #7', $dryRun['combinations'][0]['over_limit']['subject']);
        self::assertTrue($dryRun['would_be_refused']);
    }

    public function testBulkUpdate_OneCombinationAboveTheLimit_DryRunMarksItAndTheRunIsRefused(): void
    {
        // 30 € → 33 € (+10 %) for 40, 18 € → 33 € (+83 %) for 41.
        $this->rows = [self::row(40, [1, 8]), self::row(41, [2, 8], ['price_impact' => -12.0])];

        $dryRun = $this->call($this->tools, 'combinations_bulk_update', ['product_id' => 7, 'price_impact_tax_excl' => 3]);

        self::assertArrayNotHasKey('over_limit', $dryRun['combinations'][0]);
        self::assertSame('combination #41 of product #7', $dryRun['combinations'][1]['over_limit']['subject']);
        self::assertTrue($dryRun['would_be_refused']);

        $this->expectException(ConflictException::class);
        $this->call($this->tools, 'combinations_bulk_update', ['product_id' => 7, 'price_impact_tax_excl' => 3, 'dry_run' => false]);
    }

    public function testBulkUpdate_AboveTheLimitConfirmed_UpdatesThemAll(): void
    {
        $this->rows = [self::row(40, [1, 8]), self::row(41, [2, 8], ['price_impact' => -12.0])];
        $this->auditLog->expects(self::once())->method('add')->willReturn(4);

        $result = $this->call($this->tools, 'combinations_bulk_update', ['product_id' => 7, 'price_impact_tax_excl' => 3, 'dry_run' => false, 'confirm_over_limit' => true]);

        self::assertSame(2, $result['updated']);
    }

    public function testBulkUpdate_Run_UpdatesEachCombinationThatChanges(): void
    {
        $this->rows = [self::row(40, [1, 8], ['low_stock_alert' => true]), self::row(41, [2, 8])];

        $result = $this->call($this->tools, 'combinations_bulk_update', ['product_id' => 7, 'low_stock_alert' => true, 'dry_run' => false]);

        self::assertSame(1, $result['updated']);
        self::assertSame([
            'assertValid(40, 1, {"low_stock_alert":true}, {"low_stock_alert":"low_stock_alert"})',
            'update(41, 1, {"low_stock_alert":true}, {"low_stock_alert":"low_stock_alert"})',
        ], $this->calls);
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
        self::assertSame('Nothing was deleted. ' . DryRun::IRREVERSIBLE, $result['note']);
        self::assertSame([], $this->calls);
    }

    public function testDelete_TheDefaultCombination_MakesTheFirstOneLeftTheDefault(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->rows = [self::row(40, [1, 8]), self::row(46, [2, 8], ['default' => true]), self::row(47, [2, 11])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1]], 46 => ['attribute_ids' => [2, 8], 'shops' => [1]], 47 => ['attribute_ids' => [2, 11], 'shops' => [1]]];
        $this->defaults = [1 => 46];

        $this->call($this->tools, 'combinations_delete', ['product_id' => 7, 'combination_ids' => [46], 'dry_run' => false]);

        self::assertSame(['delete(46, [1], [1], 1)', 'setDefault(7, 40, 1, 1)', 'syncDefaultCache(7, 1)'], $this->calls);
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

        self::assertSame(['delete(40, [1], [1], 1)', 'syncDefaultCache(7, 1)', 'setProductType(7, 1, standard)'], $this->calls);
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

        self::assertSame(['delete(40, [1,2], [1,2], 1)', 'syncDefaultCache(7, 1)'], $this->calls);
    }

    public function testGenerate_FailureAfterSomeWereCreated_GivesThemADefaultAndKeepsTheType(): void
    {
        $this->repository->method('productLevelStock')->willReturn([]);
        $gateway = $this->createMock(CombinationGateway::class);
        $gateway->method('generate')->willReturnCallback(function (): never {
            $this->existing = [50 => ['attribute_ids' => [1, 8], 'shops' => [1]]];

            throw new GenerationFailed('PrestaShop could not save combination 2 of 2 (database error).', null, [50]);
        });
        $gateway->expects(self::once())->method('setProductType')->with(7, 1, 'combinations');
        $gateway->expects(self::once())->method('setDefault')->with(7, 50, 1, 1);
        $tools = new CombinationTools($this->repository, $gateway, $this->scope(), $this->languages(), $this->createStub(ModuleLogger::class), $this->priceGuard());

        $this->expectException(GenerationFailed::class);

        $this->call($tools, 'combinations_generate', ['product_id' => 7, 'attribute_value_ids' => [1, 2, 8], 'dry_run' => false]);
    }

    public function testGenerate_ValuesOfSomeGroupsOnly_WarnsInTheDryRunAndTheRun(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1]]];
        $this->defaults = [1 => 40];

        $dryRun = $this->call($this->tools, 'combinations_generate', ['product_id' => 7, 'attribute_value_ids' => [2]]);
        $run = $this->call($this->tools, 'combinations_generate', ['product_id' => 7, 'attribute_value_ids' => [2], 'dry_run' => false]);
        $same = $this->call($this->tools, 'combinations_generate', ['product_id' => 7, 'attribute_value_ids' => [2, 11]]);

        self::assertStringContainsString('use the attribute groups #1, #2, these values the groups #1', (string) $dryRun['warning']);
        self::assertSame($dryRun['warning'], $run['warning']);
        self::assertArrayNotHasKey('warning', $same);
    }

    public function testGenerate_StandardTypedProductThatHasCombinations_FixesTheTypeWithoutLookingAtItsStock(): void
    {
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1]]];
        $this->defaults = [1 => 40];
        $this->repository->expects(self::never())->method('productLevelStock');

        $this->call($this->tools, 'combinations_generate', ['product_id' => 7, 'attribute_value_ids' => [1, 2, 8], 'dry_run' => false]);

        self::assertSame(['setProductType(7, 1, combinations)', 'generate(7, [[2,8]], [1])'], $this->calls);
    }

    public function testGenerate_TypeChangeOnAProductOfShopsNotManaged_IsForbidden(): void
    {
        \Shop::$multistore = true;
        $this->productShops = [1, 2];
        $this->repository->method('productLevelStock')->willReturn([]);

        $this->expectException(ForbiddenException::class);

        try {
            $this->call($this->tools, 'combinations_generate', ['product_id' => 7, 'attribute_value_ids' => [1, 8], 'dry_run' => false]);
        } finally {
            self::assertSame([], $this->calls);
        }
    }

    public function testUpdate_SameImagesInAnotherOrder_AreNotWritten(): void
    {
        $this->rows = [self::row(46, [1, 8], ['image_ids' => [90, 91]])];
        $this->shops['product_attribute:46'] = [1, 2];

        $result = $this->call($this->tools, 'combination_update', ['combination_id' => 46, 'image_ids' => [91, 90]]);

        self::assertSame(['assertValid(46, 1, [], [])', 'update(46, 1, [], [])'], $this->calls);
        self::assertSame([], $result['other_shops']);
    }

    public function testBulkUpdate_DryRunWithAValueTheCoreRefuses_IsRefused(): void
    {
        $this->rows = [self::row(40, [1, 8])];
        $gateway = $this->createMock(CombinationGateway::class);
        $gateway->method('assertValid')->willThrowException(new InvalidArgumentsException('Invalid value for "wholesale_price".'));
        $gateway->expects(self::never())->method('update');
        $tools = new CombinationTools($this->repository, $gateway, $this->scope(), $this->languages(), $this->createStub(ModuleLogger::class), $this->priceGuard());

        $this->expectException(InvalidArgumentsException::class);

        $this->call($tools, 'combinations_bulk_update', ['product_id' => 7, 'wholesale_price' => 5]);
    }

    public function testDelete_TheLastCombinationsOfAProductOfShopsNotManaged_IsForbiddenEvenInDryRun(): void
    {
        \Shop::$multistore = true;
        $this->product['product_type'] = 'combinations';
        $this->productShops = [1, 2];
        $this->rows = [self::row(40, [1, 8], ['default' => true])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1]]];
        $this->defaults = [1 => 40];

        try {
            $this->call($this->tools, 'combinations_delete', ['product_id' => 7, 'all' => true]);
            self::fail('Changing the type of a product of shops not managed should be refused.');
        } catch (ForbiddenException) {
        }

        // Some combinations left: the type does not change, the deletion goes on.
        $this->rows[] = self::row(41, [2, 8]);
        $this->existing[41] = ['attribute_ids' => [2, 8], 'shops' => [1]];
        $this->call($this->tools, 'combinations_delete', ['product_id' => 7, 'combination_ids' => [40], 'dry_run' => false]);

        self::assertSame(['delete(40, [1], [1], 1)', 'setDefault(7, 41, 1, 1)', 'syncDefaultCache(7, 1)'], $this->calls);
    }

    public function testDelete_AllShops_GivesEachShopThatLostItsDefaultTheFirstOneLeftThere(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->rows = [self::row(40, [1, 8], ['default' => true]), self::row(41, [2, 8])];
        $this->existing = [
            40 => ['attribute_ids' => [1, 8], 'shops' => [1, 2]],
            41 => ['attribute_ids' => [2, 8], 'shops' => [1]],
            42 => ['attribute_ids' => [1, 11], 'shops' => [2]],
            43 => ['attribute_ids' => [2, 11], 'shops' => [2]],
        ];
        $this->shops['product_attribute:40'] = [1, 2];
        // Shop 2 had 40 as default: it goes, 42 takes its place; shop 1 gets 41.
        $this->defaults = [1 => 40, 2 => 40];

        $this->call($this->tools, 'combinations_delete', ['product_id' => 7, 'combination_ids' => [40], 'all_shops' => true, 'dry_run' => false]);

        self::assertSame([
            'delete(40, [1,2], [1,2], 1)',
            'setDefault(7, 41, 1, 1)',
            'setDefault(7, 42, 2, 1)',
            'syncDefaultCache(7, 1)',
        ], $this->calls);
    }

    public function testList_Combination_ShowsEcotaxSuppliersAndShops(): void
    {
        $this->productShops = [1, 2];
        $this->rows = [self::row(40, [1, 8], [
            'ecotax' => 0.5,
            'supplier_reference' => 'ACME-40',
            'shop_ids' => [1, 2],
            'suppliers' => [['id_supplier' => 3, 'name' => 'Acme', 'reference' => 'ACME-40', 'price_tax_excl' => 12.345, 'currency' => 'EUR']],
        ])];
        $this->repository->method('countOnShop')->willReturn(1);

        $result = $this->call($this->tools, 'combinations_list', ['product_id' => 7]);

        $combination = $result['combinations'][0];
        self::assertSame(0.5, $combination['ecotax_tax_excl']);
        self::assertSame('ACME-40', $combination['supplier_reference']);
        self::assertSame([['supplier_id' => 3, 'name' => 'Acme', 'reference' => 'ACME-40', 'price_tax_excl' => 12.35, 'currency' => 'EUR']], $combination['suppliers']);
        self::assertSame([1, 2], $combination['shop_ids']);
        self::assertSame([['id_shop' => 1, 'name' => 'Main'], ['id_shop' => 2, 'name' => 'Outlet']], $result['product_shops']);
    }

    public function testUpdate_Ecotax_IsAShopValueAndIsNotedWhenTheEcotaxIsOff(): void
    {
        $this->rows = [self::row(46, [1, 8])];
        $this->shops['product_attribute:46'] = [1, 2];
        $this->ecotaxEnabled = false;

        $result = $this->call($this->tools, 'combination_update', ['combination_id' => 46, 'ecotax_tax_excl' => 0.83]);

        self::assertSame('update(46, 1, {"ecotax":0.83}, {"ecotax":"ecotax_tax_excl"})', $this->calls[1]);
        self::assertSame([], $result['other_shops']);
        self::assertStringContainsString('disabled on this shop', $result['note']);

        $this->ecotaxEnabled = true;
        self::assertArrayNotHasKey('note', $this->call($this->tools, 'combination_update', ['combination_id' => 46, 'ecotax_tax_excl' => 0.83]));
    }

    public function testBulkUpdate_Ecotax_ComparesTheRoundedValue(): void
    {
        $this->rows = [self::row(40, [1, 8], ['ecotax' => 0.5]), self::row(41, [2, 8])];

        $result = $this->call($this->tools, 'combinations_bulk_update', ['product_id' => 7, 'ecotax_tax_excl' => 0.5]);

        self::assertSame(1, $result['to_change']);
        self::assertSame(['ecotax_tax_excl' => ['now' => 0.0, 'new' => 0.5]], $result['combinations'][0]['changes']);
    }

    public function testBulkUpdate_EcotaxOffAndNothingToChange_HasNoEcotaxNote(): void
    {
        $this->rows = [self::row(40, [1, 8], ['ecotax' => 0.5])];
        $this->ecotaxEnabled = false;

        $unchanged = $this->call($this->tools, 'combinations_bulk_update', ['product_id' => 7, 'ecotax_tax_excl' => 0.5]);
        $changed = $this->call($this->tools, 'combinations_bulk_update', ['product_id' => 7, 'ecotax_tax_excl' => 0.7]);

        self::assertSame(0, $unchanged['to_change']);
        self::assertArrayNotHasKey('note', $unchanged);
        self::assertStringContainsString('disabled on this shop', $changed['note']);
    }

    public function testUpdate_Suppliers_WritesEachOneAndCopiesTheDefaultSupplierReference(): void
    {
        $this->rows = [self::row(46, [1, 8])];
        $this->productSuppliers = [3 => 'Acme', 4 => 'Globex'];
        $this->product['id_supplier'] = 3;

        $this->call($this->tools, 'combination_update', ['combination_id' => 46, 'suppliers' => [
            ['supplier_id' => 3, 'reference' => ' ACME-46 ', 'price_tax_excl' => 12.4, 'currency' => 'usd'],
            ['supplier_id' => 4, 'price_tax_excl' => 11],
        ]]);

        self::assertSame([
            'assertValid(46, 1, {"supplier_reference":"ACME-46"}, {"supplier_reference":"suppliers"})',
            'assertSupplierValid(7, 46, 3, ACME-46, 12.4, 2, suppliers)',
            'assertSupplierValid(7, 46, 4, null, 11, null, suppliers)',
            'update(46, 1, {"supplier_reference":"ACME-46"}, {"supplier_reference":"suppliers"})',
            'setSupplier(7, 46, 3, ACME-46, 12.4, 2, suppliers)',
            'setSupplier(7, 46, 4, null, 11, null, suppliers)',
        ], $this->calls);
    }

    public function testUpdate_SupplierRowTheCoreRefuses_WritesNothing(): void
    {
        $this->rows = [self::row(46, [1, 8])];
        $this->productSuppliers = [3 => 'Acme', 4 => 'Globex'];
        $this->product['id_supplier'] = 3;
        $this->invalidSupplierRows = [4];

        try {
            $this->call($this->tools, 'combination_update', ['combination_id' => 46, 'price_impact_tax_excl' => 5, 'suppliers' => [
                ['supplier_id' => 3, 'reference' => 'ACME-46'],
                ['supplier_id' => 4, 'reference' => 'A<B'],
            ]]);
            self::fail('The supplier row should be refused.');
        } catch (InvalidArgumentsException) {
        }

        // Checked, never written: neither the combination nor the first supplier.
        self::assertSame([], array_values(array_filter($this->calls, static fn (string $call): bool => !str_starts_with($call, 'assert'))));
    }

    public function testUndo_SupplierRowCreatedByAnUpdate_NeedsTheRightToUpdateProducts(): void
    {
        // Without it, the change would be hidden from the history and could not be undone over MCP.
        self::assertSame(Capability::PRODUCTS_UPDATE, ObjectRights::extraRightFor(new ChangeRecord(ChangeOperation::CREATE, 'ProductSupplier', 74, '', [])));
    }

    public function testUpdate_SupplierReferenceOfACombinationOnTwoShops_NeedsAllShops(): void
    {
        $this->rows = [self::row(46, [1, 8])];
        $this->shops['product_attribute:46'] = [1, 2];
        $this->productSuppliers = [4 => 'Globex'];

        $this->expectException(ConflictException::class);

        try {
            $this->call($this->tools, 'combination_update', ['combination_id' => 46, 'suppliers' => [['supplier_id' => 4, 'reference' => 'G-46']]]);
        } finally {
            self::assertSame([], $this->calls);
        }
    }

    /**
     * @param array<string, mixed> $supplier
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedSuppliers')]
    public function testUpdate_RefusedSuppliers_ChangeNothing(mixed $supplier, string $message): void
    {
        $this->rows = [self::row(46, [1, 8])];
        $this->productSuppliers = [3 => 'Acme'];

        try {
            $this->call($this->tools, 'combination_update', ['combination_id' => 46, 'suppliers' => $supplier]);
            self::fail('The suppliers should be refused.');
        } catch (InvalidArgumentsException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertSame([], $this->calls);
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function refusedSuppliers(): array
    {
        return [
            'not a supplier of the product' => [[['supplier_id' => 9, 'reference' => 'X']], 'Supplier #9 is not a supplier of product #7'],
            'unknown currency' => [[['supplier_id' => 3, 'currency' => 'XYZ']], 'No currency "XYZ" on this shop.'],
            'nothing to change' => [[['supplier_id' => 3]], 'Nothing to change for supplier #3'],
            'twice' => [[['supplier_id' => 3, 'reference' => 'A'], ['supplier_id' => 3, 'reference' => 'B']], 'given twice'],
            'unknown key' => [[['supplier_id' => 3, 'ref' => 'A']], 'Unknown key(s) in suppliers: ref.'],
            'not a list' => [['supplier_id' => 3], 'must be a list'],
            'negative price' => [[['supplier_id' => 3, 'price_tax_excl' => -1]], 'price_tax_excl'],
        ];
    }

    public function testSetShops_DryRun_ReportsWhatChangesAndWritesNothing(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->productShops = [1, 2];
        $this->rows = [self::row(40, [1, 8], ['shop_ids' => [1, 2]]), self::row(41, [2, 8])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1, 2]], 41 => ['attribute_ids' => [2, 8], 'shops' => [1]]];

        $result = $this->call($this->tools, 'combinations_set_shops', ['product_id' => 7, 'all' => true, 'add_shop_ids' => [2]]);

        self::assertSame(1, $result['to_change_count']);
        self::assertSame([], $result['combinations'][0]['added_to']);
        self::assertSame([2], $result['combinations'][1]['added_to']);
        self::assertSame([1, 2], $result['combinations'][1]['shop_ids_after']);
        self::assertFalse($result['undoable']);
        self::assertStringContainsString('stock of 0', $result['notes'][0]);
        self::assertSame('Nothing was changed. ' . DryRun::IRREVERSIBLE, $result['note']);
        self::assertSame([], $this->calls);
    }

    public function testSetShops_Add_CopiesFromThisShopAndGivesAShopWithoutCombinationsADefault(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->productShops = [1, 2];
        $this->rows = [self::row(40, [1, 8]), self::row(41, [2, 8])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1]], 41 => ['attribute_ids' => [2, 8], 'shops' => [1]]];
        $this->defaults = [1 => 40];

        $result = $this->call($this->tools, 'combinations_set_shops', ['product_id' => 7, 'combination_ids' => [41, 40], 'add_shop_ids' => [2], 'dry_run' => false]);

        self::assertSame([
            'copyToShop(7, 40, 1, 2)',
            'copyToShop(7, 41, 1, 2)',
            'setDefault(7, 40, 2, 1)',
            'syncDefaultCache(7, 1)',
        ], $this->calls);
        self::assertSame(2, $result['changed']);
    }

    public function testSetShops_Remove_GivesTheShopTheFirstCombinationLeftAndListsTheSpecificPricesLost(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->productShops = [1, 2];
        $this->rows = [self::row(40, [1, 8], ['shop_ids' => [1, 2]]), self::row(41, [2, 8], ['shop_ids' => [1, 2]])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1, 2]], 41 => ['attribute_ids' => [2, 8], 'shops' => [1, 2]]];
        $this->defaults = [1 => 40, 2 => 40];
        $this->specificPrices = [['id_specific_price' => 5, 'id_product_attribute' => 40, 'id_shop' => 0]];

        $result = $this->call($this->tools, 'combinations_set_shops', ['product_id' => 7, 'combination_ids' => [40], 'remove_shop_ids' => [2], 'dry_run' => false]);

        self::assertSame([
            'delete(40, [2], [1,2], 1)',
            'setDefault(7, 41, 2, 1)',
            'syncDefaultCache(7, 1)',
        ], $this->calls);
        self::assertSame($this->specificPrices, $result['specific_prices_deleted']);
        self::assertSame(1, $result['specific_prices_deleted_count']);
        self::assertStringContainsString('specific price', $result['notes'][0]);
    }

    public function testSetShops_MoveToAnotherShop_DeletesKnowingEveryShopTheCombinationIsOnByThen(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->productShops = [1, 2];
        $this->rows = [self::row(40, [1, 8]), self::row(41, [2, 8])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1]], 41 => ['attribute_ids' => [2, 8], 'shops' => [1]]];
        $this->defaults = [1 => 41];

        $result = $this->call($this->tools, 'combinations_set_shops', ['product_id' => 7, 'combination_ids' => [40], 'add_shop_ids' => [2], 'remove_shop_ids' => [1], 'dry_run' => false]);

        self::assertSame([
            'copyToShop(7, 40, 1, 2)',
            // [1,2]: on shop 2 since the copy, so not taken out of all its shops.
            'delete(40, [1], [1,2], 1)',
            'setDefault(7, 40, 2, 1)',
            'syncDefaultCache(7, 1)',
        ], $this->calls);
        self::assertSame([2], $result['combinations'][0]['shop_ids_after']);
    }

    public function testSetShops_RemoveBeforePrestaShop81_IsRefusedButAddStaysOffered(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->productShops = [1, 2];
        $this->rows = [self::row(40, [1, 8], ['shop_ids' => [1, 2]])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1, 2]]];
        $this->leavesShopsAlone = false;

        try {
            $this->call($this->tools, 'combinations_set_shops', ['product_id' => 7, 'all' => true, 'remove_shop_ids' => [2]]);
            self::fail('The removal should be refused.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('before 8.1', $e->getMessage());
        }
        self::assertSame([], $this->calls);

        $this->rows = [self::row(40, [1, 8])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1]]];
        self::assertSame(1, $this->call($this->tools, 'combinations_set_shops', ['product_id' => 7, 'all' => true, 'add_shop_ids' => [2]])['to_change_count']);
    }

    public function testSetShops_AllBeyondTheBatchLimit_IsRefused(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->productShops = [1, 2];
        $this->rows = array_map(static fn (int $id): array => self::row($id, [1, 8]), range(1, CombinationTools::MAX_BATCH + 1));

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage(sprintf('at most %d are taken in one call', CombinationTools::MAX_BATCH));

        $this->call($this->tools, 'combinations_set_shops', ['product_id' => 7, 'all' => true, 'add_shop_ids' => [2]]);
    }

    public function testSetShops_SpecificPriceOfAShopNotManaged_IsForbiddenEvenInDryRun(): void
    {
        \Shop::$multistore = true;
        $this->product['product_type'] = 'combinations';
        $this->productShops = [1, 2];
        $this->rows = [self::row(40, [1, 8], ['shop_ids' => [1, 2]])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1, 2]]];
        // The employee manages shop 1 only; Combination::delete() would also delete this price of shop 2.
        $this->specificPrices = [['id_specific_price' => 5, 'id_product_attribute' => 40, 'id_shop' => 2, 'id_specific_price_rule' => 0]];

        $this->expectException(ForbiddenException::class);

        $this->call($this->tools, 'combinations_set_shops', ['product_id' => 7, 'all' => true, 'remove_shop_ids' => [1]]);
    }

    public function testSetShops_RemoveWithTheMultistoreFeatureOff_IsRefused(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->productShops = [1, 2];
        $this->rows = [self::row(40, [1, 8], ['shop_ids' => [1, 2]])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1, 2]]];
        $this->multistoreActive = false;

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('The multistore feature is off');

        $this->call($this->tools, 'combinations_set_shops', ['product_id' => 7, 'all' => true, 'remove_shop_ids' => [2]]);
    }

    public function testSetShops_AttributeValueNotOnTheShopAdded_IsRefused(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->productShops = [1, 2];
        $this->rows = [self::row(40, [1, 8]), self::row(41, [2, 11])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1]], 41 => ['attribute_ids' => [2, 11], 'shops' => [1]]];
        $this->attributesOffShop = [2 => [11]];

        try {
            $this->call($this->tools, 'combinations_set_shops', ['product_id' => 7, 'all' => true, 'add_shop_ids' => [2], 'dry_run' => false]);
            self::fail('The addition should be refused.');
        } catch (InvalidArgumentsException $e) {
            self::assertStringContainsString('attribute value #11 (or its group) is not on shop #2', $e->getMessage());
        }
        self::assertSame([], $this->calls);
    }

    public function testSetShops_ErrorHalfWay_SaysWhatWasDoneAndLeavesTheShopsWithADefault(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->productShops = [1, 2, 3];
        $this->rows = [self::row(40, [1, 8]), self::row(41, [2, 8], ['shop_ids' => [1, 3]])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1]], 41 => ['attribute_ids' => [2, 8], 'shops' => [1, 3]]];
        $this->defaults = [1 => 40, 3 => 41];
        $this->deleteFails = 'PrestaShop refused to delete combination #41.';

        try {
            $this->call($this->tools, 'combinations_set_shops', [
                'product_id' => 7, 'all' => true, 'add_shop_ids' => [2], 'remove_shop_ids' => [3], 'dry_run' => false,
            ]);
            self::fail('The error should come back.');
        } catch (ToolException $e) {
            self::assertSame(
                'PrestaShop refused to delete combination #41. Already done before it: combination #40 added to shop #2, combination #41 added to shop #2.',
                $e->getMessage()
            );
        }
        self::assertSame([
            'copyToShop(7, 40, 1, 2)',
            'copyToShop(7, 41, 1, 2)',
            'delete(41, [3], [1,2,3], 1)',
            // Shop 2 had no combination: it gets a default even though the call stopped.
            'setDefault(7, 40, 2, 1)',
            'syncDefaultCache(7, 1)',
        ], $this->calls);
    }

    public function testSetShops_UnexpectedErrorHalfWay_HidesItsDetailsAndStillSaysWhatWasDone(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->productShops = [1, 2, 3];
        $this->rows = [self::row(40, [1, 8], ['shop_ids' => [1, 3]])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1, 3]]];
        $this->defaults = [1 => 40, 3 => 40];
        $this->deleteCrashes = true;

        try {
            $this->call($this->tools, 'combinations_set_shops', [
                'product_id' => 7, 'all' => true, 'add_shop_ids' => [2], 'remove_shop_ids' => [3], 'dry_run' => false,
            ]);
            self::fail('The error should come back.');
        } catch (ToolException $e) {
            self::assertStringStartsWith('PrestaShop stopped with an unexpected error (reference ', $e->getMessage());
            self::assertStringNotContainsString('/var/www', $e->getMessage());
            self::assertStringEndsWith('Already done before it: combination #40 added to shop #2.', $e->getMessage());
        }
    }

    public function testSetShops_RemoveFromTheLastShopsOfTheProduct_TellsTheShopKeepsNoCombination(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->productShops = [1, 2];
        $this->rows = [self::row(40, [1, 8], ['shop_ids' => [1, 2]])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1, 2]]];

        $result = $this->call($this->tools, 'combinations_set_shops', ['product_id' => 7, 'all' => true, 'remove_shop_ids' => [2]]);

        self::assertStringContainsString('keeps no combination on Outlet (2)', $result['notes'][0]);
    }

    public function testSetShops_RemoveFromAShopNoneOfThemIsOn_ChangesNothingAndWarnsOfNothing(): void
    {
        $this->product['product_type'] = 'combinations';
        $this->productShops = [1, 2];
        $this->rows = [self::row(40, [1, 8])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1]]];

        $result = $this->call($this->tools, 'combinations_set_shops', ['product_id' => 7, 'all' => true, 'remove_shop_ids' => [2], 'dry_run' => false]);

        self::assertSame(0, $result['to_change_count']);
        self::assertSame(0, $result['changed']);
        self::assertArrayNotHasKey('notes', $result);
        self::assertSame([], $this->calls);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedShopChanges')]
    public function testSetShops_RefusedChanges_ChangeNothing(array $arguments, string $message): void
    {
        $this->product['product_type'] = 'combinations';
        $this->productShops = [1, 2];
        $this->rows = [self::row(40, [1, 8])];
        $this->existing = [40 => ['attribute_ids' => [1, 8], 'shops' => [1]]];

        try {
            $this->call($this->tools, 'combinations_set_shops', $arguments + ['product_id' => 7, 'dry_run' => false]);
            self::fail('The change should be refused.');
        } catch (InvalidArgumentsException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertSame([], $this->calls);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function refusedShopChanges(): array
    {
        return [
            'no shop' => [['all' => true], 'Give add_shop_ids, remove_shop_ids or both.'],
            'same shop both ways' => [['all' => true, 'add_shop_ids' => [2], 'remove_shop_ids' => [2]], 'both in add_shop_ids and remove_shop_ids'],
            'this shop added' => [['all' => true, 'add_shop_ids' => [1]], 'add_shop_ids holds this shop'],
            'shop without the product' => [['all' => true, 'add_shop_ids' => [3]], 'Product #7 is not on shop #3.'],
            'left on no shop' => [['combination_ids' => [40], 'remove_shop_ids' => [1]], 'Combination #40 would be on no shop any more.'],
            'no selection' => [['add_shop_ids' => [2]], 'Give either combination_ids or all true.'],
        ];
    }

    public function testSetShops_ShopNotManaged_IsForbiddenEvenInDryRun(): void
    {
        \Shop::$multistore = true;
        $this->product['product_type'] = 'combinations';
        $this->productShops = [1, 2];
        $this->rows = [self::row(40, [1, 8])];

        $this->expectException(ForbiddenException::class);

        $this->call($this->tools, 'combinations_set_shops', ['product_id' => 7, 'all' => true, 'add_shop_ids' => [2]]);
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
            'shop_ids' => [1],
            'suppliers' => [],
        ];
    }
}
