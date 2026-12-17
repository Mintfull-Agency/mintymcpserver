<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Pricing;

use Mintfull\MintyMcpServer\Catalog\ProductFinder;
use Mintfull\MintyMcpServer\CatalogStructure\PriceRuleRepository;
use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\ObjectRights;
use Mintfull\MintyMcpServer\History\UndoPolicy;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\Compact\ToolSearch;
use Mintfull\MintyMcpServer\Pricing\PriceReader;
use Mintfull\MintyMcpServer\Pricing\SpecificPriceParser;
use Mintfull\MintyMcpServer\Pricing\SpecificPriceRepository;
use Mintfull\MintyMcpServer\Pricing\SpecificPriceTerms;
use Mintfull\MintyMcpServer\Pricing\SpecificPriceWriter;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure\CatalogStructureTestCase;
use Mintfull\MintyMcpServer\Tool\SpecificPriceTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Shop 1, products 3 (29 € tax excluded, combinations 13 default +0 € and 14 +20 €) and 7 (11.90 €),
 * 20 % VAT. Specific price 30 is written by hand on product 3, 31 by the catalog price rule 2,
 * 32 is of every shop, 33 of shop 2, 34 of a cart.
 */
final class SpecificPriceToolsTest extends CatalogStructureTestCase
{
    private SpecificPriceRepository&MockObject $prices;
    private SpecificPriceWriter&MockObject $writer;
    private ProductFinder&MockObject $finder;
    private SpecificPriceTools $tools;

    private const NOW = '2026-12-08 12:00:00';

    /** @var array<int, list<array<string, mixed>>> */
    private array $sameTarget = [];

    /** @var array<int, array{min: float, max: float}> */
    private array $impactRanges = [3 => ['min' => 0.0, 'max' => 20.0]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->prices = $this->createMock(SpecificPriceRepository::class);
        $this->prices->method('products')->willReturnCallback(static fn (array $ids): array => array_intersect_key([
            3 => ['name' => 'Poster', 'reference' => 'demo_6', 'price' => 29.0, 'id_tax_rules_group' => 1],
            7 => ['name' => 'Mug', 'reference' => 'demo_12', 'price' => 11.9, 'id_tax_rules_group' => 1],
        ], array_flip($ids)));
        $this->prices->method('defaultCombinations')->willReturnCallback(static fn (array $ids): array => array_intersect_key([3 => ['id' => 13, 'impact' => 0.0]], array_flip($ids)));
        $this->prices->method('impactRanges')->willReturnCallback(fn (array $ids): array => array_intersect_key($this->impactRanges, array_flip($ids)));
        $this->prices->method('impacts')->willReturnCallback(static fn (array $ids, int $idShop, ?int $idProduct = null): array => array_intersect_key(
            null === $idProduct || 3 === $idProduct ? [13 => 0.0, 14 => 20.0] : [],
            array_flip($ids)
        ));
        $this->prices->method('find')->willReturnCallback(static fn (int $id): ?array => match ($id) {
            30 => self::row(30, 3),
            31 => self::row(31, 3, ['id_specific_price_rule' => '2']),
            32 => self::row(32, 3, ['id_shop' => '0']),
            33 => self::row(33, 3, ['id_shop' => '2']),
            34 => self::row(34, 3, ['id_cart' => '9']),
            default => null,
        });
        $this->prices->method('sameTarget')->willReturnCallback(fn (array $ids): array => array_intersect_key($this->sameTarget, array_flip($ids)));
        $this->writer = $this->createMock(SpecificPriceWriter::class);
        $reader = $this->createStub(PriceReader::class);
        $reader->method('taxRate')->willReturn(20.0);
        $reader->method('currentPrice')->willReturn(['tax_excl' => 29.0, 'tax_incl' => 34.8]);
        $reader->method('priorities')->willReturn(['id_customer', 'id_group', 'id_currency', 'id_country', 'id_shop']);
        $reader->method('defaultCurrency')->willReturn(1);
        // 1 EUR (default) = 1.10 USD; GBP has no rate on the shop.
        $reader->method('conversionRate')->willReturnCallback(static fn (int $id): ?float => [0 => 1.0, 1 => 1.0, 2 => 1.1][$id] ?? null);
        $reader->method('now')->willReturn(self::NOW);
        $lookups = $this->createStub(PriceRuleRepository::class);
        $lookups->method('groupOnShop')->willReturn(true);
        $lookups->method('currencyId')->willReturnCallback(static fn (string $iso): ?int => ['EUR' => 1, 'USD' => 2, 'GBP' => 3][$iso] ?? null);
        $this->finder = $this->createMock(ProductFinder::class);
        $this->tools = new SpecificPriceTools(
            $this->prices,
            new SpecificPriceParser($lookups, $this->prices),
            $this->writer,
            $reader,
            $this->finder,
            $this->scope(),
            $this->languages(),
            $this->createStub(ModuleLogger::class),
            $this->priceGuard()
        );
    }

    public function testGetTools_EachTool_HasItsCapabilityAndAnnotations(): void
    {
        $this->assertToolContracts($this->tools, [
            'specific_prices_list' => [Capability::PRODUCTS_READ, true, false, true],
            'specific_price_create' => [Capability::PRODUCTS_UPDATE, false, false, false],
            'specific_price_update' => [Capability::PRODUCTS_UPDATE, false, false, true],
            'specific_price_delete' => [Capability::PRODUCTS_UPDATE, false, true, false],
            'specific_prices_bulk_create' => [Capability::PRODUCTS_UPDATE, false, false, false],
        ]);
    }

    public function testGetTools_EveryWrite_IsRecordedAndItsUndoNeedsTheSameRight(): void
    {
        foreach ($this->tools->getTools() as $tool) {
            self::assertSame(!$tool->readOnly, UndoPolicy::records($tool), $tool->name);
        }
        foreach ([ChangeOperation::CREATE, ChangeOperation::DELETE_UNDOABLE] as $operation) {
            $record = new ChangeRecord($operation, 'SpecificPrice', 30, '', []);
            self::assertSame(Capability::PRODUCTS_UPDATE, ObjectRights::extraRightFor($record));
        }
    }

    public function testCreate_DryRun_ShowsTheFinalPriceAndWritesNothing(): void
    {
        $this->writer->expects(self::never())->method('create');

        $result = $this->call($this->tools, 'specific_price_create', [
            'product_id' => 3, 'reduction_type' => 'percentage', 'reduction' => 15, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'dry_run' => true,
        ]);

        self::assertTrue($result['dry_run']);
        self::assertSame(13, $result['prices']['shown_for_combination_id']);
        self::assertEqualsWithDelta(['tax_excl' => 24.65, 'tax_incl' => 29.58], $result['prices']['price_with_this_specific_price'], 0.001);
        self::assertEqualsWithDelta(['tax_excl' => 29.0, 'tax_incl' => 34.8], $result['prices']['regular_price'], 0.001);
        self::assertSame(1, $result['specific_price']['id_shop']);
    }

    public function testCreate_OnACombination_WritesItAndShowsThatCombination(): void
    {
        $this->writer->expects(self::once())->method('create')
            ->with(3, 14, self::callback(static fn (SpecificPriceTerms $terms): bool => 20.0 === $terms->price && 10.0 === $terms->reduction))
            ->willReturn(40);
        // 18 € instead of 49 € is 63 % off: above the default "Maximum discount (%)", switched off here.
        \Configuration::$values[ModuleSettings::KEY_MAX_DISCOUNT_PERCENT] = 0;

        $result = $this->call($this->tools, 'specific_price_create', ['product_id' => 3, 'combination_id' => 14, 'price' => 20, 'reduction_type' => 'percentage', 'reduction' => 10, 'dry_run' => false]);

        self::assertTrue($result['created']);
        self::assertSame(40, $result['id_specific_price']);
        self::assertEqualsWithDelta(['tax_excl' => 18.0, 'tax_incl' => 21.6], $result['prices']['price_with_this_specific_price'], 0.001);
        self::assertArrayHasKey('price_before', $result['prices']);
    }

    public function testCreate_WithoutDryRun_OnlyPreviews(): void
    {
        $this->writer->expects(self::never())->method('create');

        $result = $this->call($this->tools, 'specific_price_create', ['product_id' => 3, 'reduction_type' => 'percentage', 'reduction' => 10]);

        self::assertTrue($result['dry_run']);
        self::assertArrayNotHasKey('created', $result);
    }

    public function testCreate_DateToAlreadyPast_IsWarned(): void
    {
        $result = $this->call($this->tools, 'specific_price_create', ['product_id' => 3, 'reduction_type' => 'percentage', 'reduction' => 10, 'date_to' => '2026-12-07']);

        self::assertStringContainsString('date_to (2026-12-07 23:59:59) is already past', $result['date_warning']);
    }

    public function testCreate_DateToToCome_IsNotWarned(): void
    {
        $result = $this->call($this->tools, 'specific_price_create', ['product_id' => 3, 'reduction_type' => 'percentage', 'reduction' => 10, 'date_to' => '2026-12-08']);

        self::assertArrayNotHasKey('date_warning', $result);
    }

    public function testCreate_CombinationOfAnotherProduct_IsNotFound(): void
    {
        $this->writer->expects(self::never())->method('create');

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('Product #7 has no combination #14');

        $this->call($this->tools, 'specific_price_create', ['product_id' => 7, 'combination_id' => 14, 'price' => 5]);
    }

    public function testCreate_ProductNotOnTheShop_IsNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('No product #99 on this shop.');

        $this->call($this->tools, 'specific_price_create', ['product_id' => 99, 'price' => 5]);
    }

    public function testCreate_OverlappingSpecificPrice_IsRefusedAndNamed(): void
    {
        $this->sameTarget = [3 => [self::row(30, 3, ['from' => '2026-12-10 00:00:00', 'to' => '2027-01-10 23:59:59'])]];
        $this->writer->expects(self::never())->method('create');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('(#30)');

        $this->call($this->tools, 'specific_price_create', ['product_id' => 3, 'reduction_type' => 'amount', 'reduction' => 5, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'dry_run' => false]);
    }

    public function testCreate_OverlapInDryRun_IsReported(): void
    {
        $this->sameTarget = [3 => [self::row(30, 3)]];

        $result = $this->call($this->tools, 'specific_price_create', ['product_id' => 3, 'reduction_type' => 'amount', 'reduction' => 5, 'dry_run' => true]);

        self::assertTrue($result['would_be_refused']);
        self::assertSame(30, $result['conflicts'][0]['id_specific_price']);
    }

    public function testCreate_PriceRuleOnTheSameProduct_IsANoteNotAConflict(): void
    {
        $this->sameTarget = [3 => [self::row(31, 3, ['id_specific_price_rule' => '2'])]];
        $this->writer->expects(self::once())->method('create')->willReturn(41);

        $result = $this->call($this->tools, 'specific_price_create', ['product_id' => 3, 'reduction_type' => 'amount', 'reduction' => 5, 'dry_run' => false]);

        self::assertTrue($result['created']);
        self::assertStringContainsString('#2', $result['price_rules']);
    }

    public function testCreate_AllShopsWithoutAuthorityOnEachShop_IsForbidden(): void
    {
        \Shop::$multistore = true;
        $this->writer->expects(self::never())->method('create');

        $this->expectException(ForbiddenException::class);

        $this->call($this->tools, 'specific_price_create', ['product_id' => 3, 'price' => 5, 'all_shops' => true]);
    }

    public function testUpdate_PriceRuleSpecificPrice_IsRefused(): void
    {
        $this->writer->expects(self::never())->method('update');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('generated by the catalog price rule #2');

        $this->call($this->tools, 'specific_price_update', ['specific_price_id' => 31, 'reduction' => 10]);
    }

    public function testUpdate_OfEveryShopWithoutAllShops_IsRefused(): void
    {
        $this->writer->expects(self::never())->method('update');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('applies on every shop');

        $this->call($this->tools, 'specific_price_update', ['specific_price_id' => 32, 'reduction' => 10]);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideHidden(): iterable
    {
        yield 'another shop' => [33];
        yield 'a cart' => [34];
        yield 'missing' => [35];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideHidden')]
    public function testUpdate_SpecificPriceOutOfReach_IsNotFound(int $id): void
    {
        $this->expectException(NotFoundException::class);

        $this->call($this->tools, 'specific_price_update', ['specific_price_id' => $id, 'reduction' => 10]);
    }

    public function testUpdate_KeepsTheOtherFieldsAndIgnoresItselfAsAnOverlap(): void
    {
        $this->sameTarget = [3 => [self::row(30, 3)]];
        $this->writer->expects(self::once())->method('update')
            ->with(30, self::callback(static fn (SpecificPriceTerms $terms): bool => 25.0 === $terms->reduction && 'percentage' === $terms->reductionType && 1 === $terms->idShop));

        $result = $this->call($this->tools, 'specific_price_update', ['specific_price_id' => 30, 'reduction' => 25, 'dry_run' => false]);

        self::assertTrue($result['updated']);
        self::assertSame(20.0, $result['previous']['reduction']);
        self::assertEqualsWithDelta(['tax_excl' => 21.75, 'tax_incl' => 26.1], $result['prices']['price_with_this_specific_price'], 0.001);
    }

    public function testUpdate_WithoutDryRun_OnlyPreviews(): void
    {
        $this->writer->expects(self::never())->method('update');

        $result = $this->call($this->tools, 'specific_price_update', ['specific_price_id' => 30, 'reduction' => 25]);

        self::assertTrue($result['dry_run']);
        self::assertArrayNotHasKey('updated', $result);
    }

    public function testDelete_DefaultsToDryRun(): void
    {
        $this->writer->expects(self::never())->method('delete');

        $result = $this->call($this->tools, 'specific_price_delete', ['specific_price_id' => 30]);

        self::assertTrue($result['dry_run']);
        self::assertSame(30, $result['specific_price']['id_specific_price']);
    }

    public function testDelete_Confirmed_Deletes(): void
    {
        $this->writer->expects(self::once())->method('delete')->with(30);

        $result = $this->call($this->tools, 'specific_price_delete', ['specific_price_id' => 30, 'dry_run' => false]);

        self::assertTrue($result['deleted']);
    }

    public function testDelete_PriceRuleSpecificPrice_IsRefused(): void
    {
        $this->writer->expects(self::never())->method('delete');

        $this->expectException(ConflictException::class);

        $this->call($this->tools, 'specific_price_delete', ['specific_price_id' => 31, 'dry_run' => false]);
    }

    public function testBulk_EmptyFilter_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('never applies to the whole catalogue');

        $this->call($this->tools, 'specific_prices_bulk_create', ['filter' => [], 'reduction_type' => 'percentage', 'reduction' => 20]);
    }

    public function testBulk_MoreProductsThanTheCap_IsRefusedBeforeAnyWrite(): void
    {
        $this->finder->method('page')->willReturn(range(1, SpecificPriceTools::MAX_BULK + 1));
        $this->writer->expects(self::never())->method('create');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage(sprintf('More than %d products match', SpecificPriceTools::MAX_BULK));

        $this->call($this->tools, 'specific_prices_bulk_create', ['filter' => ['category_ids' => [9]], 'reduction_type' => 'percentage', 'reduction' => 20, 'dry_run' => false]);
    }

    public function testBulk_DryRun_PreviewsOldAndNewPricesAndSkipsOverlaps(): void
    {
        $this->finder->method('page')->willReturn([3, 7]);
        $this->sameTarget = [3 => [self::row(30, 3, ['from' => '2026-12-01 00:00:00', 'to' => '2026-12-24 23:59:59'])]];
        $this->writer->expects(self::never())->method('create');

        $result = $this->call($this->tools, 'specific_prices_bulk_create', [
            'filter' => ['references' => ['demo_6', 'demo_12']], 'reduction_type' => 'percentage', 'reduction' => 20, 'date_from' => '2026-12-01', 'date_to' => '2026-12-15',
        ]);

        self::assertTrue($result['dry_run']);
        self::assertSame(2, $result['matched']);
        self::assertSame(1, $result['would_create']);
        self::assertSame(3, $result['skipped_conflicts'][0]['product_id']);
        self::assertSame(7, $result['preview'][0]['product_id']);
        self::assertEqualsWithDelta(['tax_excl' => 9.52, 'tax_incl' => 11.42], $result['preview'][0]['price_with_this_specific_price'], 0.001);
        self::assertEqualsWithDelta(['tax_excl' => 11.9, 'tax_incl' => 14.28], $result['preview'][0]['regular_price'], 0.001);
    }

    public function testBulk_Confirmed_CreatesOneSpecificPricePerProduct(): void
    {
        $this->finder->method('page')->willReturn([3, 7]);
        $this->writer->expects(self::exactly(2))->method('create')->willReturnOnConsecutiveCalls(50, 51);

        $result = $this->call($this->tools, 'specific_prices_bulk_create', ['filter' => ['product_ids' => [3, 7]], 'reduction_type' => 'percentage', 'reduction' => 20, 'dry_run' => false]);

        self::assertSame(2, $result['created']);
        self::assertSame([['product_id' => 3, 'id_specific_price' => 50], ['product_id' => 7, 'id_specific_price' => 51]], $result['created_specific_prices']);
    }

    public function testBulk_WriteFails_StopsAndNamesWhatWasCreated(): void
    {
        $this->finder->method('page')->willReturn([3, 7]);
        $this->writer->method('create')->willReturnCallback(static fn (int $idProduct): int => 3 === $idProduct ? 50 : throw new \RuntimeException('refused'));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Stopped at product #7 after 1 specific prices were created (products 3)');

        $this->call($this->tools, 'specific_prices_bulk_create', ['filter' => ['product_ids' => [3, 7]], 'reduction_type' => 'percentage', 'reduction' => 20, 'dry_run' => false]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int, float|null}>
     */
    public static function discountLimitProvider(): iterable
    {
        // Product 3: 29 € tax excluded, 34.80 € tax included; default limit 50 %.
        yield 'percentage below' => [['reduction_type' => 'percentage', 'reduction' => 40], 50, null];
        yield 'percentage at the limit' => [['reduction_type' => 'percentage', 'reduction' => 50], 50, null];
        yield 'percentage above' => [['reduction_type' => 'percentage', 'reduction' => 60], 50, 60.0];
        yield 'percentage above, limit 0' => [['reduction_type' => 'percentage', 'reduction' => 90], 0, null];
        yield 'amount tax included below' => [['reduction_type' => 'amount', 'reduction' => 10, 'reduction_tax' => true], 50, null];
        yield 'amount tax included above' => [['reduction_type' => 'amount', 'reduction' => 20.88, 'reduction_tax' => true], 50, 60.0];
        yield 'amount tax excluded above' => [['reduction_type' => 'amount', 'reduction' => 17.4, 'reduction_tax' => false], 50, 60.0];
        yield 'fixed price below the regular one' => [['price' => 8.7], 50, 70.0];
        yield 'fixed price above the regular one' => [['price' => 40], 50, null];
        // In USD the regular price is 29 x 1.10 = 31.90.
        yield 'amount in another currency, below once converted' => [['reduction_type' => 'amount', 'reduction' => 15, 'reduction_tax' => false, 'currency' => 'USD'], 50, null];
        yield 'amount in another currency, above once converted' => [['reduction_type' => 'amount', 'reduction' => 25, 'reduction_tax' => false, 'currency' => 'USD'], 50, 78.37];
        yield 'fixed price in another currency, converted' => [['price' => 9.57, 'currency' => 'USD'], 50, 70.0];
        yield 'fixed price of 0 in another currency' => [['price' => 0, 'currency' => 'USD'], 50, 100.0];
        yield 'fixed price of 0 in a currency without a rate' => [['price' => 0, 'currency' => 'GBP'], 50, 100.0];
    }

    public function testCreate_AmountInACurrencyWithoutRate_NeedsConfirmation(): void
    {
        $this->writer->expects(self::never())->method('create');

        $result = $this->call($this->tools, 'specific_price_create', ['product_id' => 3, 'reduction_type' => 'amount', 'reduction' => 1, 'currency' => 'GBP']);

        self::assertNull($result['over_limit'][0]['value_percent']);
        self::assertStringContainsString('no conversion rate', $result['over_limit'][0]['not_measured']);
        self::assertTrue($result['would_be_refused']);
    }

    /**
     * @param array<string, mixed> $terms
     */
    #[DataProvider('discountLimitProvider')]
    public function testCreate_DryRun_ReportsADiscountAboveTheLimit(array $terms, int $limit, ?float $expected): void
    {
        \Configuration::$values[ModuleSettings::KEY_MAX_DISCOUNT_PERCENT] = $limit;
        $this->writer->expects(self::never())->method('create');

        $result = $this->call($this->tools, 'specific_price_create', ['product_id' => 3] + $terms);

        if (null === $expected) {
            self::assertArrayNotHasKey('over_limit', $result);
            self::assertArrayNotHasKey('would_be_refused', $result);

            return;
        }
        self::assertEqualsWithDelta($expected, $result['over_limit'][0]['value_percent'], 0.01);
        self::assertSame($limit, $result['over_limit'][0]['limit_percent']);
        self::assertSame('Maximum discount (%)', $result['over_limit'][0]['setting']);
        self::assertTrue($result['would_be_refused']);
    }

    public function testCreate_AboveTheLimitWithoutConfirmation_IsRefusedAndWritesNothing(): void
    {
        $this->writer->expects(self::never())->method('create');
        $this->auditLog->expects(self::never())->method('add');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('The discount of 60 % on product #3 is above the limit of 50 % (setting "Maximum discount (%)")');

        $this->call($this->tools, 'specific_price_create', ['product_id' => 3, 'reduction_type' => 'percentage', 'reduction' => 60, 'dry_run' => false]);
    }

    public function testCreate_AboveTheLimitConfirmed_WritesItAndAudits(): void
    {
        $this->auditLog->expects(self::once())->method('add')->willReturn(77);
        $this->writer->expects(self::once())->method('create')->willReturn(41);

        $result = $this->call($this->tools, 'specific_price_create', [
            'product_id' => 3, 'reduction_type' => 'percentage', 'reduction' => 60, 'dry_run' => false, 'confirm_over_limit' => true,
        ]);

        self::assertTrue($result['created']);
        self::assertSame(60.0, $result['over_limit'][0]['value_percent']);
    }

    public function testUpdate_NewReductionAboveTheLimit_IsRefused(): void
    {
        $this->writer->expects(self::never())->method('update');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('above the limit of 50 %');

        $this->call($this->tools, 'specific_price_update', ['specific_price_id' => 30, 'reduction_type' => 'percentage', 'reduction' => 75, 'dry_run' => false]);
    }

    public function testBulk_SomeProductsAboveTheLimit_SkipsAndListsThemOnly(): void
    {
        // 10 € off: 34 % of product 3 (29 €), 84 % of product 7 (11.90 €).
        $this->finder->method('page')->willReturn([3, 7]);
        $this->auditLog->expects(self::never())->method('add');
        $this->writer->expects(self::once())->method('create')->with(3)->willReturn(50);

        $result = $this->call($this->tools, 'specific_prices_bulk_create', [
            'filter' => ['product_ids' => [3, 7]], 'reduction_type' => 'amount', 'reduction' => 10, 'reduction_tax' => false, 'dry_run' => false,
        ]);

        self::assertSame(1, $result['created']);
        self::assertSame([7], $result['skipped_over_limit']);
        self::assertSame('product #7', $result['over_limit'][0]['subject']);
        self::assertEqualsWithDelta(84.03, $result['over_limit'][0]['value_percent'], 0.01);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array{min: float, max: float}, float|null, string}>
     */
    public static function combinationImpactProvider(): iterable
    {
        // The product costs 29 tax excluded, its default combination too.
        $amount = ['reduction_type' => 'amount', 'reduction' => 10, 'reduction_tax' => false];
        yield 'amount, cheaper combination at 9: free' => [$amount, ['min' => -20.0, 'max' => 0.0], 100.0, 'product #3 (on its cheapest combination)'];
        yield 'amount, no cheaper combination: 34 %' => [$amount, ['min' => 0.0, 'max' => 20.0], null, ''];
        // 20 instead of 29, impact added: 0 instead of 9 on the cheapest one.
        yield 'fixed price, weighs the most on the cheapest one' => [['price' => 20], ['min' => -20.0, 'max' => 50.0], 100.0, 'product #3 (on its cheapest combination)'];
        // 40 (raised) - 90 %: 4 of 29 is 86 %, 14 of 129 is 89 %.
        yield 'fixed price above the price with a percentage, weighs the most on the dearest one' => [
            ['price' => 40, 'reduction_type' => 'percentage', 'reduction' => 90], ['min' => 0.0, 'max' => 100.0], 89.15, 'product #3 (on its most expensive combination)',
        ];
    }

    /**
     * @param array<string, mixed> $terms
     * @param array{min: float, max: float} $range
     */
    #[DataProvider('combinationImpactProvider')]
    public function testCreate_WholeProduct_IsMeasuredOnTheCombinationWithTheLargestDiscount(array $terms, array $range, ?float $expected, string $subject): void
    {
        $this->impactRanges = [3 => $range];

        $result = $this->call($this->tools, 'specific_price_create', ['product_id' => 3] + $terms);

        if (null === $expected) {
            self::assertArrayNotHasKey('over_limit', $result);

            return;
        }
        self::assertEqualsWithDelta($expected, $result['over_limit'][0]['value_percent'], 0.01);
        self::assertSame($subject, $result['over_limit'][0]['subject']);
    }

    public function testBulk_ProductWithoutPriceOnTheShop_IsNotMeasuredButSkipped(): void
    {
        $this->finder->method('page')->willReturn([3, 9]);
        $this->writer->expects(self::once())->method('create')->with(3)->willReturn(50);

        $result = $this->call($this->tools, 'specific_prices_bulk_create', [
            'filter' => ['product_ids' => [3, 9]], 'reduction_type' => 'amount', 'reduction' => 1, 'reduction_tax' => false, 'dry_run' => false,
        ]);

        self::assertSame([9], $result['skipped_over_limit']);
        self::assertSame('the product has no price on this shop', $result['over_limit'][0]['not_measured']);
    }

    public function testBulk_SomeProductsAboveTheLimitConfirmed_WritesThemAllAndAuditsOnce(): void
    {
        $this->finder->method('page')->willReturn([3, 7]);
        $this->auditLog->expects(self::once())->method('add')->willReturn(78);
        $this->writer->expects(self::exactly(2))->method('create')->willReturnOnConsecutiveCalls(50, 51);

        $result = $this->call($this->tools, 'specific_prices_bulk_create', [
            'filter' => ['product_ids' => [3, 7]], 'reduction_type' => 'amount', 'reduction' => 10, 'reduction_tax' => false, 'dry_run' => false, 'confirm_over_limit' => true,
        ]);

        self::assertSame(2, $result['created']);
        self::assertArrayNotHasKey('skipped_over_limit', $result);
        self::assertCount(1, $result['over_limit']);
    }

    public function testList_FlagsPriceRuleRowsAndComputesFinalPrices(): void
    {
        $this->prices->method('search')->willReturn([
            self::row(30, 3) + ['product_name' => 'Poster', 'product_reference' => 'demo_6', 'running_now' => '1'],
            // A rule without condition: one row for every product.
            self::row(31, 0, ['id_specific_price_rule' => '2', 'reduction' => '0.050000']) + ['running_now' => '1'],
        ]);
        $this->prices->method('searchCount')->willReturn(2);

        $result = $this->call($this->tools, 'specific_prices_list', ['product_id' => 3, 'combination_id' => 14]);

        [$manual, $rule] = $result['specific_prices'];
        self::assertSame(['manual', false], [$manual['source'], $manual['read_only']]);
        self::assertSame(['price_rule', true, 2], [$rule['source'], $rule['read_only'], $rule['id_specific_price_rule']]);
        // Shown on combination 14 (29 + 20 €): -20 % and -5 %.
        self::assertEqualsWithDelta(['tax_excl' => 39.2, 'tax_incl' => 47.04], $manual['final_price'], 0.001);
        self::assertEqualsWithDelta(['tax_excl' => 46.55, 'tax_incl' => 55.86], $rule['final_price'], 0.001);
        self::assertEqualsWithDelta(['tax_excl' => 49.0, 'tax_incl' => 58.8], $result['product']['regular_price'], 0.001);
        self::assertSame('id_customer', $result['product']['priorities'][0]);
        self::assertNull($result['next_offset']);
    }

    public function testList_CombinationOfAnotherProduct_IsNotFound(): void
    {
        $this->prices->expects(self::never())->method('search');

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('Product #7 has no combination #14');

        $this->call($this->tools, 'specific_prices_list', ['product_id' => 7, 'combination_id' => 14]);
    }

    public function testList_RunningNow_ComparesWithThePhpTimeOfTheShop(): void
    {
        $this->prices->expects(self::once())->method('search')
            ->with(1, self::anything(), self::callback(static fn (array $filter): bool => true === $filter['running_now'] && self::NOW === $filter['now']))
            ->willReturn([]);
        $this->prices->method('searchCount')->willReturn(0);

        $this->call($this->tools, 'specific_prices_list', ['running_now' => true]);
    }

    public function testList_CombinationWithoutProduct_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);

        $this->call($this->tools, 'specific_prices_list', ['combination_id' => 14]);
    }

    public function testSearch_FrenchSaleQuery_FindsTheSpecificPriceTools(): void
    {
        $results = (new ToolSearch())->search('mettre des produits en solde', $this->tools->getTools(), 2);

        self::assertStringStartsWith('specific_price', $results[0]['tool']->name);
    }

    /**
     * @param array<string, string> $changes
     *
     * @return array<string, string>
     */
    private static function row(int $id, int $idProduct, array $changes = []): array
    {
        return $changes + [
            'id_specific_price' => (string) $id, 'id_product' => (string) $idProduct, 'id_product_attribute' => '0', 'id_shop' => '1', 'id_shop_group' => '0',
            'id_currency' => '0', 'id_country' => '0', 'id_group' => '0', 'id_customer' => '0', 'from_quantity' => '1', 'price' => '-1.000000',
            'reduction' => '0.200000', 'reduction_type' => 'percentage', 'reduction_tax' => '1', 'from' => '0000-00-00 00:00:00',
            'to' => '0000-00-00 00:00:00', 'id_specific_price_rule' => '0', 'id_cart' => '0',
        ];
    }
}
