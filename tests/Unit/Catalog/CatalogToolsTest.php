<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\CatalogWriter;
use Mintfull\MintyMcpServer\Catalog\PartialWrite;
use Mintfull\MintyMcpServer\Catalog\ProductCarrierRepository;
use Mintfull\MintyMcpServer\Catalog\ProductFilter;
use Mintfull\MintyMcpServer\Catalog\ProductFinder;
use Mintfull\MintyMcpServer\Catalog\ProductRedirect;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Tool\CatalogTools;
use PHPUnit\Framework\Attributes\DataProvider;

final class CatalogToolsTest extends CatalogToolsTestCase
{
    public function testGetTools_Registration_MatchesCapabilitiesAndAnnotations(): void
    {
        $provider = $this->provider($this->createStub(ProductFinder::class), $this->createStub(CatalogWriter::class));

        $find = $this->tool($provider, 'catalog_find_products');
        self::assertSame(Capability::PRODUCTS_READ, $find->capability);
        self::assertTrue($find->readOnly);

        $update = $this->tool($provider, 'catalog_update_products');
        self::assertSame(Capability::PRODUCTS_UPDATE, $update->capability);
        self::assertFalse($update->readOnly);
        self::assertTrue($update->destructive);
        self::assertSame(
            ['filter', 'action', 'category_id', 'manufacturer_id', 'supplier_id', 'overwrite_mpn', 'carriers', 'redirect_type', 'redirect_target_id', 'max_changes', 'dry_run'],
            array_keys($update->properties)
        );
        // The two PrestaShop rules the agent must tell the merchant before a carrier change.
        self::assertStringContainsString('a product with no enabled carrier ticked (none, or only disabled ones) accepts every carrier of the shop', $update->description);
        self::assertStringContainsString('a disabled carrier is offered nowhere, even on the products where it is ticked', $update->description);

        $create = $this->tool($provider, 'catalog_create_category');
        self::assertSame(Capability::CATEGORIES_CREATE, $create->capability);
        self::assertFalse($create->destructive);
        self::assertSame(['name', 'parent_id', 'active'], array_keys($create->properties));
    }

    public function testFilter_SnakeCaseCriteria_AreMapped(): void
    {
        $filter = CatalogTools::filter(new Args(['filter' => ['category_ids' => [12], 'has_images' => false, 'name_contains' => 'SPF']]), true);

        self::assertSame([12], $filter->categoryIds);
        self::assertFalse($filter->hasImages);
        self::assertSame('SPF', $filter->nameContains);
    }

    public function testFilter_Absent_IsEmptyWhenOptional(): void
    {
        self::assertTrue(CatalogTools::filter(new Args([]), false)->isEmpty());
    }

    /**
     * @dataProvider invalidFilterArguments
     *
     * @param array<string, mixed> $arguments
     */
    public function testFilter_InvalidArgument_Throws(array $arguments): void
    {
        $this->expectException(InvalidArgumentsException::class);
        CatalogTools::filter(new Args($arguments), true);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidFilterArguments(): array
    {
        return [
            'missing' => [[]],
            'list instead of object' => [['filter' => [12, 13]]],
            'text' => [['filter' => 'category 12']],
            'former camelCase name' => [['filter' => ['categoryIds' => [12]]]],
        ];
    }

    public function testUpdateProducts_EmptySelection_IsRefusedBeforeAnyQuery(): void
    {
        $finder = $this->createMock(ProductFinder::class);
        $finder->expects(self::never())->method('page');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('whole catalogue');

        ($this->tool($this->provider($finder, $this->createStub(CatalogWriter::class)), 'catalog_update_products')->handler)(
            new Args(['filter' => [], 'action' => 'activate']),
            $this->context()
        );
    }

    public function testUpdateProducts_CategoryActionWithoutCategory_Throws(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('category_id');

        ($this->tool($this->provider($this->createStub(ProductFinder::class), $this->createStub(CatalogWriter::class)), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [1]], 'action' => 'add_to_category']),
            $this->context()
        );
    }

    public function testUpdateProducts_DryRunByDefault_WritesNothing(): void
    {
        $writer = $this->writer([1], [10, 11]);
        $writer->expects(self::never())->method('addToCategory');

        $result = ($this->tool($this->provider($this->finder([10, 11]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['category_ids' => [3]], 'action' => 'add_to_category', 'category_id' => 7]),
            $this->context()
        );

        self::assertTrue($result['dry_run']);
        self::assertSame(2, $result['would_change']);
        self::assertSame([], $result['notes']);
    }

    public function testUpdateProducts_ProductsOfShopsNotManaged_DryRunWarnsAndRealRunIsRefused(): void
    {
        \Shop::$multistore = true;
        $writer = $this->writer([1, 2], [10]);
        $writer->expects(self::never())->method('addToCategory');
        $tool = $this->tool($this->provider($this->finder([10]), $writer), 'catalog_update_products');
        $arguments = ['filter' => ['product_ids' => [10]], 'action' => 'add_to_category', 'category_id' => 7];

        $dryRun = ($tool->handler)(new Args($arguments), $this->context());
        self::assertStringContainsString('Not allowed for your account', $dryRun['notes'][0]);

        $this->expectException(ForbiddenException::class);
        ($tool->handler)(new Args($arguments + ['dry_run' => false]), $this->context());
    }

    public function testUpdateProducts_SuperAdminOnSeveralShops_Writes(): void
    {
        \Shop::$multistore = true;
        $writer = $this->writer([1, 2], [10]);
        $writer->expects(self::once())->method('addToCategory')->with(7, [10]);

        $result = ($this->tool($this->provider($this->finder([10]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [10]], 'action' => 'add_to_category', 'category_id' => 7, 'dry_run' => false]),
            $this->context(true)
        );

        self::assertSame([10], $result['changed_product_ids']);
    }

    public function testUpdateProducts_StatusChange_DoesNotNeedOtherShops(): void
    {
        \Shop::$multistore = true;
        $finder = $this->finder([10]);
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('withStatus')->willReturn([10]);
        $writer->expects(self::once())->method('productShops')->with([])->willReturn([]);
        $writer->expects(self::once())->method('setActive')->with(1, [10], true);

        $result = ($this->tool($this->provider($finder, $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [10]], 'action' => 'activate', 'dry_run' => false]),
            $this->context()
        );

        self::assertSame(1, $result['changed']);
    }

    public function testFindProducts_PageAfterTheEnd_CountsWithoutLoadingIds(): void
    {
        $finder = $this->createMock(ProductFinder::class);
        $finder->method('count')->willReturn(3);
        $finder->expects(self::never())->method('page');
        $finder->expects(self::never())->method('ids');
        $finder->method('describe')->willReturn([]);

        $result = ($this->tool($this->provider($finder, $this->createStub(CatalogWriter::class)), 'catalog_find_products')->handler)(
            new Args(['offset' => 10]),
            $this->context()
        );

        self::assertSame(['total' => 3, 'products' => [], 'next_offset' => null], $result);
    }

    public function testUpdateProducts_SelectionAboveTheMaximum_IsRefusedBeforePlanning(): void
    {
        $finder = $this->createMock(ProductFinder::class);
        $finder->expects(self::once())->method('page')->with(1, 1, self::anything(), 1001)->willReturn(range(1, 1001));
        $writer = $this->createMock(CatalogWriter::class);
        $writer->expects(self::never())->method('withStatus');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('More than 1000 products match');

        ($this->tool($this->provider($finder, $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['active' => false], 'action' => 'activate']),
            $this->context()
        );
    }

    public function testUpdateProducts_RemoveFromMainCategoryOfAnotherShop_KeepsTheProduct(): void
    {
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('category')->willReturn(['id' => 7, 'name' => 'Sale']);
        $writer->method('inCategory')->willReturn([10, 11]);
        // 11 has category 7 as main category on another shop only: the context shop's defaults are not asked.
        $writer->expects(self::never())->method('defaults');
        $writer->method('mainOnAnyShop')->with(7, [10, 11])->willReturn([11]);
        $writer->method('productShops')->willReturn([1]);
        $writer->expects(self::once())->method('removeFromCategory')->with(7, [10]);

        $result = ($this->tool($this->provider($this->finder([10, 11]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['category_ids' => [7]], 'action' => 'remove_from_category', 'category_id' => 7, 'dry_run' => false]),
            $this->context()
        );

        self::assertSame([10], $result['changed_product_ids']);
        self::assertStringContainsString('on another shop (ids 11)', $result['notes'][0]);
    }

    public function testUpdateProducts_SetDefaultCategory_GivesTheUndoDataEvenWhenAHookFails(): void
    {
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('category')->willReturn(['id' => 7, 'name' => 'Sale']);
        $writer->method('defaults')->willReturn([10 => 2, 11 => 5]);
        $writer->method('inCategory')->willReturn([11]);
        $writer->method('productShops')->willReturn([1]);
        $writer->method('setDefaultCategory')->willReturn([10]);
        $writer->method('notify')->willThrowException(new \RuntimeException('search module crashed'));

        $result = ($this->tool($this->provider($this->finder([10, 11]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [10, 11]], 'action' => 'set_default_category', 'category_id' => 7, 'dry_run' => false]),
            $this->context()
        );

        self::assertSame([2 => [10], 5 => [11]], $result['previous_default_categories']);
        self::assertSame([10], $result['added_to_category']);
        self::assertStringContainsString('Everything above was saved', (string) end($result['notes']));
    }

    public function testUpdateProducts_PartialWrite_SaysWhatWasWritten(): void
    {
        $writer = $this->writer([1], [10, 11]);
        $writer->method('addToCategory')->willThrowException(
            new PartialWrite('Products added to category 7 before the failure: 10; the others were not added.', new \RuntimeException('SQL error near ...'))
        );

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('add_to_category stopped half-way. Products added to category 7 before the failure: 10;');

        ($this->tool($this->provider($this->finder([10, 11]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [10, 11]], 'action' => 'add_to_category', 'category_id' => 7, 'dry_run' => false]),
            $this->context()
        );
    }

    public function testUpdateProducts_SetBrandWithoutManufacturer_Throws(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('manufacturer_id');

        ($this->tool($this->provider($this->finder([10]), $this->createStub(CatalogWriter::class)), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [10]], 'action' => 'set_brand']),
            $this->context()
        );
    }

    public function testUpdateProducts_SetBrand_ChangesOnlyOtherBrandsAndGivesThePreviousOnes(): void
    {
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('manufacturer')->with(1, 4)->willReturn(['id' => 4, 'name' => 'Acme']);
        $writer->method('manufacturers')->willReturnCallback(
            static fn (array $ids): array => array_intersect_key([10 => 4, 11 => 0, 12 => 9], array_flip($ids))
        );
        // Brand is in the product table: shared by every shop of the product.
        $writer->expects(self::once())->method('productShops')->with([11, 12])->willReturn([1]);
        $writer->expects(self::once())->method('setManufacturer')->with([11, 12], 4);

        $result = ($this->tool($this->provider($this->finder([10, 11, 12]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['supplier_ids' => [3]], 'action' => 'set_brand', 'manufacturer_id' => 4, 'dry_run' => false]),
            $this->context()
        );

        self::assertSame(['id' => 4, 'name' => 'Acme'], $result['brand']);
        self::assertSame(1, $result['unchanged']);
        self::assertSame([11, 12], $result['changed_product_ids']);
        self::assertSame([
            ['manufacturer_id' => 0, 'product_ids' => [11]],
            ['manufacturer_id' => 9, 'product_ids' => [12]],
        ], $result['previous_brands']);
    }

    public function testUpdateProducts_SetBrandOnProductsOfShopsNotManaged_IsRefused(): void
    {
        \Shop::$multistore = true;
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('manufacturers')->willReturn([10 => 0]);
        $writer->method('productShops')->willReturn([1, 2]);
        $writer->expects(self::never())->method('setManufacturer');

        $this->expectException(ForbiddenException::class);
        ($this->tool($this->provider($this->finder([10]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [10]], 'action' => 'set_brand', 'manufacturer_id' => 0, 'dry_run' => false]),
            $this->context()
        );
    }

    public function testUpdateProducts_CopySupplierReferenceWithoutSupplier_Throws(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('supplier_id');

        ($this->tool($this->provider($this->finder([10]), $this->createStub(CatalogWriter::class)), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [10]], 'action' => 'copy_supplier_reference_to_mpn']),
            $this->context()
        );
    }

    public function testUpdateProducts_CopySupplierReferenceDryRun_ExplainsSkippedProducts(): void
    {
        $writer = $this->mpnWriter();
        $writer->expects(self::never())->method('setMpns');

        $result = ($this->tool($this->provider($this->finder([10, 11, 12, 13, 14]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['supplier_ids' => [3]], 'action' => 'copy_supplier_reference_to_mpn', 'supplier_id' => 3]),
            $this->context()
        );

        self::assertSame(['id' => 3, 'name' => 'Parts Co'], $result['supplier']);
        self::assertSame(1, $result['would_change']);
        self::assertSame(4, $result['unchanged']);
        self::assertSame([['id' => 10, 'from' => '', 'to' => 'REF-10']], $result['sample_mpns']);
        self::assertCount(3, $result['notes']);
        self::assertStringContainsString('ids 11', $result['notes'][0]);
        self::assertStringContainsString('longer than 40', $result['notes'][1]);
        self::assertStringContainsString('overwrite_mpn', $result['notes'][2]);
    }

    public function testUpdateProducts_CopySupplierReferenceWithOverwrite_ReplacesExistingMpn(): void
    {
        $writer = $this->mpnWriter();
        $writer->expects(self::once())->method('productShops')->with([10, 13])->willReturn([1]);
        $writer->expects(self::once())->method('setMpns')->with([10 => 'REF-10', 13 => 'REF-13']);

        $result = ($this->tool($this->provider($this->finder([10, 11, 12, 13, 14]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['supplier_ids' => [3]], 'action' => 'copy_supplier_reference_to_mpn', 'supplier_id' => 3, 'overwrite_mpn' => true, 'dry_run' => false]),
            $this->context()
        );

        self::assertSame([10, 13], $result['changed_product_ids']);
        // Product 10 had no MPN: kept, so that writing previous_mpns back undoes the call.
        self::assertSame([10 => '', 13 => 'OLD-13'], $result['previous_mpns']);
        self::assertCount(2, $result['notes']);
    }

    public function testUpdateProducts_CopySupplierReferenceStoppedHalfWay_SaysWhatWasWritten(): void
    {
        $writer = $this->mpnWriter();
        $writer->method('productShops')->willReturn([1]);
        $writer->method('setMpns')->willThrowException(new PartialWrite('The MPN of 1 products was written before product 13 failed.', new \RuntimeException('SQL')));
        $logger = $this->createMock(ModuleLogger::class);
        $logger->expects(self::once())->method('error')->with(
            self::stringContains('stopped half-way'),
            self::callback(static fn (array $context): bool => 3 === $context['id_supplier'] && array_key_exists('id_manufacturer', $context)),
            5
        );

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('product 13 failed');
        ($this->tool(new CatalogTools($this->finder([10, 13]), $writer, $logger), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [10, 13]], 'action' => 'copy_supplier_reference_to_mpn', 'supplier_id' => 3, 'overwrite_mpn' => true, 'dry_run' => false]),
            $this->context()
        );
    }

    public function testUpdateProducts_CopySupplierReferenceChangingNothing_GivesAnEmptyObjectOfPreviousMpns(): void
    {
        $writer = $this->mpnWriter();
        $writer->method('productShops')->willReturn([]);

        $result = ($this->tool($this->provider($this->finder([14]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [14]], 'action' => 'copy_supplier_reference_to_mpn', 'supplier_id' => 3, 'dry_run' => false]),
            $this->context()
        );

        self::assertSame(0, $result['changed']);
        self::assertSame('{}', json_encode($result['previous_mpns']));
    }

    /**
     * @return iterable<string, array{string, array<string, int>}>
     */
    public static function recordedActions(): iterable
    {
        yield 'set_brand' => ['set_brand', ['manufacturer_id' => 4]];
        yield 'copy_supplier_reference_to_mpn' => ['copy_supplier_reference_to_mpn', ['supplier_id' => 3]];
    }

    /**
     * @dataProvider recordedActions
     *
     * @param array<string, int> $target
     */
    public function testUpdateProducts_RecordedActionOverHistoryLimit_IsRefused(string $action, array $target): void
    {
        $ids = range(1, ChangeRecording::MAX_OBJECTS + 1);
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('manufacturer')->willReturn(['id' => 4, 'name' => 'Acme']);
        $writer->method('supplier')->willReturn(['id' => 3, 'name' => 'Parts Co']);
        $writer->method('manufacturers')->willReturn(array_fill_keys($ids, 0));
        $writer->method('mpns')->willReturn(array_fill_keys($ids, ''));
        $writer->method('supplierReferences')->willReturn(array_combine($ids, array_map(static fn (int $id): string => 'REF-' . $id, $ids)));
        $writer->expects(self::never())->method('setManufacturer');
        $writer->expects(self::never())->method('setMpns');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage(sprintf('would change %d products: at most %d', ChangeRecording::MAX_OBJECTS + 1, ChangeRecording::MAX_OBJECTS));
        ($this->tool($this->provider($this->finder($ids), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['category_ids' => [3]], 'action' => $action, 'dry_run' => false] + $target),
            $this->context()
        );
    }

    public function testUpdateProducts_CopySupplierReferenceWithManySkipped_CountsTheIdsNotListed(): void
    {
        $ids = range(1, 60);
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('supplier')->willReturn(['id' => 3, 'name' => 'Parts Co']);
        $writer->method('supplierReferences')->willReturn([]);
        $writer->method('mpns')->willReturn([]);

        $result = ($this->tool($this->provider($this->finder($ids), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['category_ids' => [3]], 'action' => 'copy_supplier_reference_to_mpn', 'supplier_id' => 3]),
            $this->context()
        );

        self::assertCount(1, $result['notes']);
        self::assertStringContainsString('60 products have no reference', $result['notes'][0]);
        self::assertStringContainsString(',50 and 10 more)', $result['notes'][0]);
    }

    public function testUpdateProducts_SetCarriersDryRun_ShowsEachChangeAndWritesNothing(): void
    {
        $carriers = $this->carriers([10 => [], 11 => [2], 12 => [1]]);
        $carriers->expects(self::never())->method('set');

        $result = ($this->tool($this->carrierProvider($this->finder([10, 11, 12]), $this->createStub(CatalogWriter::class), $carriers), 'catalog_update_products')->handler)(
            new Args(['filter' => ['category_ids' => [3]], 'action' => 'set_carriers', 'carriers' => ['home delivery']]),
            $this->context()
        );

        self::assertTrue($result['dry_run']);
        self::assertSame([['id' => 1, 'name' => 'Home delivery', 'active' => true]], $result['carriers']);
        self::assertSame(2, $result['would_change']);
        self::assertSame(1, $result['unchanged']);
        self::assertArrayNotHasKey('remaining', $result);
        self::assertSame([
            ['id' => 10, 'from' => [], 'to' => ['Home delivery']],
            ['id' => 11, 'from' => ['Colissimo'], 'to' => ['Home delivery']],
        ], $result['sample_carriers']);
        self::assertCount(1, $result['notes']);
        self::assertStringContainsString('1 products had no enabled carrier ticked', $result['notes'][0]);
    }

    public function testUpdateProducts_SetCarriers_WritesOnTheContextShopOnlyAndGivesThePreviousCarriers(): void
    {
        // A product of several shops: carriers are per shop, so the other shops need not be managed.
        \Shop::$multistore = true;
        $writer = $this->createMock(CatalogWriter::class);
        $writer->expects(self::once())->method('productShops')->with([])->willReturn([]);
        $carriers = $this->carriers([10 => [], 11 => [2], 12 => [1]]);
        $carriers->expects(self::once())->method('set')->with(1, [10, 11], [1]);

        $result = ($this->tool($this->carrierProvider($this->finder([10, 11, 12]), $writer, $carriers), 'catalog_update_products')->handler)(
            new Args(['filter' => ['category_ids' => [3]], 'action' => 'set_carriers', 'carriers' => [1], 'dry_run' => false]),
            $this->context()
        );

        self::assertSame(2, $result['changed']);
        self::assertSame([10, 11], $result['changed_product_ids']);
        self::assertSame([
            ['carrier_ids' => [], 'product_ids' => [10]],
            ['carrier_ids' => [12], 'product_ids' => [11]],
        ], $result['previous_carriers']);
    }

    public function testUpdateProducts_RemoveCarriers_NeverUnticksTheLastCarrier(): void
    {
        $carriers = $this->carriers([10 => [1, 2], 11 => [2]]);
        $carriers->expects(self::once())->method('remove')->with(1, [10], [2]);

        $result = ($this->tool($this->carrierProvider($this->finder([10, 11]), $this->createStub(CatalogWriter::class), $carriers), 'catalog_update_products')->handler)(
            new Args(['filter' => ['carrier_ids' => [12]], 'action' => 'remove_carriers', 'carriers' => ['Colissimo'], 'dry_run' => false]),
            $this->context()
        );

        self::assertSame([10], $result['changed_product_ids']);
        self::assertStringContainsString('(ids 11)', $result['notes'][0]);
    }

    public function testUpdateProducts_ClearCarriers_UnticksThemAll(): void
    {
        $carriers = $this->carriers([10 => [1, 2], 11 => []]);
        $carriers->expects(self::never())->method('shopCarriers');
        $carriers->expects(self::once())->method('set')->with(1, [10], []);

        $result = ($this->tool($this->carrierProvider($this->finder([10, 11]), $this->createStub(CatalogWriter::class), $carriers), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [10, 11]], 'action' => 'clear_carriers', 'dry_run' => false]),
            $this->context()
        );

        self::assertSame([], $result['carriers']);
        self::assertSame([['carrier_ids' => [1, 12], 'product_ids' => [10]]], $result['previous_carriers']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidCarrierArguments(): iterable
    {
        yield 'add without carriers' => [['action' => 'add_carriers'], 'add_carriers needs carriers'];
        yield 'set with an empty list' => [['action' => 'set_carriers', 'carriers' => []], 'set_carriers needs carriers'];
        yield 'clear with carriers' => [['action' => 'clear_carriers', 'carriers' => [1]], 'clear_carriers takes no carriers'];
    }

    /**
     * @dataProvider invalidCarrierArguments
     *
     * @param array<string, mixed> $arguments
     */
    public function testUpdateProducts_CarrierArgumentsNotFittingTheAction_AreRefusedBeforeAnyQuery(array $arguments, string $message): void
    {
        $finder = $this->createMock(ProductFinder::class);
        $finder->expects(self::never())->method('page');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);
        ($this->tool($this->carrierProvider($finder, $this->createStub(CatalogWriter::class), $this->carriers([])), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [10]]] + $arguments),
            $this->context()
        );
    }

    public function testUpdateProducts_CarrierActionOverHistoryLimit_IsRefusedAndPointsToMaxChanges(): void
    {
        $ids = range(1, ChangeRecording::MAX_OBJECTS + 1);
        $carriers = $this->carriers(array_fill_keys($ids, []));
        $carriers->expects(self::never())->method('set');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage(sprintf('set_carriers would change %d products', ChangeRecording::MAX_OBJECTS + 1));
        try {
            ($this->tool($this->carrierProvider($this->finder($ids), $this->createStub(CatalogWriter::class), $carriers), 'catalog_update_products')->handler)(
                new Args(['filter' => ['has_carriers' => false], 'action' => 'set_carriers', 'carriers' => [1]]),
                $this->context()
            );
        } catch (InvalidArgumentsException $e) {
            self::assertStringContainsString('Give max_changes ' . ChangeRecording::MAX_OBJECTS, (string) $e->hint());
            throw $e;
        }
    }

    public function testUpdateProducts_InSteps_ChangesTheFirstProductsAndCountsTheOthers(): void
    {
        // 2800 products with no carrier ticked: more than one call may match, and the history keeps 500 per call.
        $ids = range(1, 2800);
        $finder = $this->createMock(ProductFinder::class);
        $finder->expects(self::once())->method('page')->with(1, 1, self::anything(), 10001)->willReturn($ids);
        $carriers = $this->carriers(array_fill_keys($ids, []));
        $carriers->expects(self::once())->method('set')->with(1, range(1, ChangeRecording::MAX_OBJECTS), [1]);

        $result = ($this->tool($this->carrierProvider($finder, $this->createStub(CatalogWriter::class), $carriers), 'catalog_update_products')->handler)(
            new Args(['filter' => ['has_carriers' => false], 'action' => 'set_carriers', 'carriers' => ['Home delivery'], 'max_changes' => 1000, 'dry_run' => false]),
            $this->context()
        );

        self::assertSame(2800, $result['matched']);
        self::assertSame(ChangeRecording::MAX_OBJECTS, $result['changed']);
        self::assertSame(2800 - ChangeRecording::MAX_OBJECTS, $result['remaining']);
        // The notes describe the whole selection, so that one dry run covers every step, and say so.
        self::assertStringContainsString('2800 products had no enabled carrier ticked', $result['notes'][0]);
        self::assertStringContainsString('2300 products are left, for 5 more calls with the same arguments (500 per call)', $result['notes'][1]);
        self::assertArrayNotHasKey('calls', $result);
    }

    public function testUpdateProducts_DryRunInSteps_AnnouncesEveryCallAndChangeSet(): void
    {
        $ids = range(1, 2800);
        $finder = $this->createMock(ProductFinder::class);
        $finder->method('page')->willReturn($ids);
        $finder->method('describe')->willReturn([]);
        $carriers = $this->carriers(array_fill_keys($ids, []));
        $carriers->expects(self::never())->method('set');

        $result = ($this->tool($this->carrierProvider($finder, $this->createStub(CatalogWriter::class), $carriers), 'catalog_update_products')->handler)(
            new Args(['filter' => ['has_carriers' => false], 'action' => 'set_carriers', 'carriers' => ['Home delivery'], 'max_changes' => 500]),
            $this->context()
        );

        self::assertSame(ChangeRecording::MAX_OBJECTS, $result['would_change']);
        self::assertSame(2300, $result['remaining']);
        self::assertSame(6, $result['calls']);
        self::assertStringContainsString('2800 products to change, 500 per call, so 6 calls with the same arguments, each one a change set of its own', $result['notes'][1]);
        self::assertStringContainsString('The notes above count all 2800 products; would_change and the sample, this call only.', $result['notes'][1]);
    }

    public function testUpdateProducts_InStepsForAnActionNotRecorded_TakesMaxChangesAsIs(): void
    {
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('withStatus')->willReturn([10, 11, 12]);
        $writer->expects(self::once())->method('setActive')->with(1, [10, 11], true);

        $result = ($this->tool($this->provider($this->finder([10, 11, 12]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['active' => false], 'action' => 'activate', 'max_changes' => 2, 'dry_run' => false]),
            $this->context()
        );

        self::assertSame([10, 11], $result['changed_product_ids']);
        self::assertSame(1, $result['remaining']);
    }

    public function testUpdateProducts_InStepsOverTheLargerMaximum_IsRefused(): void
    {
        $finder = $this->createMock(ProductFinder::class);
        $finder->expects(self::once())->method('page')->with(1, 1, self::anything(), 10001)->willReturn(range(1, 10001));

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('More than 10000 products match, even over several calls');
        ($this->tool($this->provider($finder, $this->createStub(CatalogWriter::class)), 'catalog_update_products')->handler)(
            new Args(['filter' => ['active' => false], 'action' => 'activate', 'max_changes' => 500]),
            $this->context()
        );
    }

    /**
     * Home delivery (id 1, reference 1) and Colissimo (id 12, reference 2) on the shop.
     *
     * @param array<int, list<int>> $ticked references ticked by product
     *
     * @return ProductCarrierRepository&\PHPUnit\Framework\MockObject\MockObject
     */
    private function carriers(array $ticked): ProductCarrierRepository
    {
        $known = [
            1 => ['id' => 1, 'id_reference' => 1, 'name' => 'Home delivery', 'active' => true, 'on_shop' => true],
            2 => ['id' => 12, 'id_reference' => 2, 'name' => 'Colissimo', 'active' => true, 'on_shop' => true],
        ];
        $carriers = $this->createMock(ProductCarrierRepository::class);
        $carriers->method('shopCarriers')->willReturn(array_values($known));
        $carriers->method('referencesOfIds')->willReturnCallback(static fn (array $ids): array => array_intersect_key([1 => 1, 12 => 2], array_flip($ids)));
        $carriers->method('references')->willReturnCallback(
            static fn (int $idShop, array $ids): array => array_intersect_key($ticked, array_flip($ids)) + array_fill_keys($ids, [])
        );
        $carriers->method('carriers')->willReturnCallback(static fn (int $idShop, array $references): array => array_intersect_key($known, array_flip($references)));

        return $carriers;
    }

    private function carrierProvider(ProductFinder $finder, CatalogWriter $writer, ProductCarrierRepository $carriers): CatalogTools
    {
        return new CatalogTools($finder, $writer, $this->createStub(ModuleLogger::class), $carriers);
    }

    /**
     * Products 10 (new MPN), 11 (no supplier reference), 12 (reference too long), 13 (another MPN), 14 (same MPN).
     *
     * @return CatalogWriter&\PHPUnit\Framework\MockObject\MockObject
     */
    private function mpnWriter(): CatalogWriter
    {
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('supplier')->with(1, 3)->willReturn(['id' => 3, 'name' => 'Parts Co']);
        $writer->method('supplierReferences')->willReturn([10 => 'REF-10', 11 => '', 12 => str_repeat('X', 41), 13 => 'REF-13', 14 => 'REF-14']);
        $writer->method('mpns')->willReturnCallback(
            static fn (array $ids): array => array_intersect_key([10 => '', 11 => '', 12 => '', 13 => 'OLD-13', 14 => 'REF-14'], array_flip($ids))
        );

        return $writer;
    }

    public function testUpdateProducts_DeactivateWithRedirectToTheMainCategory_ChangesWhatDiffersAndGivesThePreviousRedirects(): void
    {
        $writer = $this->createMock(CatalogWriter::class);
        // 10 and 11 enabled; 12 disabled with a 404; 13 already disabled with the same redirect.
        $writer->method('withStatus')->with(1, [10, 11, 12, 13], true)->willReturn([10, 11]);
        $writer->method('redirects')->willReturnCallback(static fn (int $idShop, array $ids): array => array_intersect_key([
            10 => ['redirect_type' => 'default', 'redirect_target_id' => 0],
            11 => ['redirect_type' => '301-category', 'redirect_target_id' => 0],
            12 => ['redirect_type' => '404', 'redirect_target_id' => 0],
            13 => ['redirect_type' => '301-category', 'redirect_target_id' => 0],
        ], array_flip($ids)));
        $writer->method('withUnreachableMainCategory')->with(1, [10, 11, 12])->willReturn([]);
        $writer->expects(self::never())->method('redirectTarget');
        $writer->expects(self::once())->method('setActive')->with(
            1,
            [10, 11, 12],
            false,
            self::callback(static fn (ProductRedirect $redirect): bool => '301-category' === $redirect->type && 0 === $redirect->targetId)
        );

        $result = ($this->tool($this->provider($this->finder([10, 11, 12, 13]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['category_ids' => [8]], 'action' => 'deactivate', 'redirect_type' => '301-category', 'dry_run' => false]),
            $this->context()
        );

        self::assertSame([10, 11, 12], $result['changed_product_ids']);
        self::assertSame(1, $result['unchanged']);
        self::assertArrayNotHasKey('skipped', $result);
        self::assertSame('301-category', $result['redirect']['redirect_type']);
        self::assertSame(0, $result['redirect']['redirect_target_id']);
        self::assertStringContainsString('main category', $result['redirect']['when_disabled']);
        self::assertSame([
            ['redirect_type' => 'default', 'redirect_target_id' => 0, 'product_ids' => [10]],
            ['redirect_type' => '301-category', 'redirect_target_id' => 0, 'product_ids' => [11]],
            ['redirect_type' => '404', 'redirect_target_id' => 0, 'product_ids' => [12]],
        ], $result['previous_redirects']);
    }

    public function testUpdateProducts_RedirectToAnUnreachableMainCategory_LeavesThoseProductsOut(): void
    {
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('withStatus')->willReturn([10, 11, 12]);
        $writer->method('redirects')->willReturn([]);
        // 11's main category is disabled, 12's is not on the shop: both would answer a 404.
        $writer->method('withUnreachableMainCategory')->with(1, [10, 11, 12])->willReturn([11, 12]);
        $writer->expects(self::once())->method('setActive')->with(1, [10], false, self::isInstanceOf(ProductRedirect::class));

        $result = ($this->tool($this->provider($this->finder([10, 11, 12]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [10, 11, 12]], 'action' => 'deactivate', 'redirect_type' => '302-category', 'dry_run' => false]),
            $this->context()
        );

        self::assertSame([10], $result['changed_product_ids']);
        self::assertSame(2, $result['unchanged']);
        self::assertSame(['main_category_unreachable' => [11, 12]], $result['skipped']);
        self::assertStringContainsString('Left as they are, 2 products', $result['notes'][0]);
        self::assertStringContainsString('ids 11,12', $result['notes'][0]);
    }

    public function testUpdateProducts_SetDefaultCategoryToADisabledCategory_NotesTheProductsRedirectingToIt(): void
    {
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('defaults')->willReturn([10 => 3, 11 => 3, 12 => 3]);
        $writer->method('redirectTarget')->with(false, 7, 1)->willReturn(['active' => false, 'root' => false]);
        // 10 goes to its main category, 11 to a given category, 12 answers an error page.
        $writer->method('redirects')->with(1, [10, 11, 12])->willReturn([
            10 => ['redirect_type' => '301-category', 'redirect_target_id' => 0],
            11 => ['redirect_type' => '301-category', 'redirect_target_id' => 4],
            12 => ['redirect_type' => '404', 'redirect_target_id' => 0],
        ]);

        $result = ($this->tool($this->provider($this->finder([10, 11, 12]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [10, 11, 12]], 'action' => 'set_default_category', 'category_id' => 7, 'dry_run' => true]),
            $this->context()
        );

        self::assertSame(3, $result['would_change']);
        $note = implode(' ', $result['notes'] ?? []);
        self::assertStringContainsString('Category 7 is disabled, and 1 products redirect to their main category (ids 10)', $note);
    }

    public function testUpdateProducts_SetDefaultCategoryToAnEnabledCategory_AddsNoRedirectNote(): void
    {
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('defaults')->willReturn([10 => 3]);
        $writer->method('redirectTarget')->willReturn(['active' => true, 'root' => false]);
        $writer->expects(self::never())->method('redirects');

        $result = ($this->tool($this->provider($this->finder([10]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [10]], 'action' => 'set_default_category', 'category_id' => 7, 'dry_run' => true]),
            $this->context()
        );

        self::assertStringNotContainsString('redirect to their main category', implode(' ', $result['notes'] ?? []));
    }

    public function testUpdateProducts_DeactivateWithRedirectOverHistoryLimit_IsRefused(): void
    {
        // activate does not put the redirects back: only change_revert can, within the history limit.
        $ids = range(1, ChangeRecording::MAX_OBJECTS + 300);
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('withStatus')->willReturn($ids);
        $writer->method('redirects')->willReturn([]);
        $writer->method('withUnreachableMainCategory')->willReturn([]);
        $writer->expects(self::never())->method('setActive');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage(sprintf('deactivate would change %d products: at most %d', count($ids), ChangeRecording::MAX_OBJECTS));
        ($this->tool($this->provider($this->finder($ids), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['category_ids' => [3]], 'action' => 'deactivate', 'redirect_type' => '301-category', 'dry_run' => false]),
            $this->context()
        );
    }

    public function testUpdateProducts_DeactivateWithRedirectInSteps_ChangesAtMostTheHistoryLimitPerCall(): void
    {
        $ids = range(1, ChangeRecording::MAX_OBJECTS + 300);
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('withStatus')->willReturn($ids);
        $writer->method('redirects')->willReturn([]);
        $writer->method('withUnreachableMainCategory')->willReturn([]);
        $writer->expects(self::once())->method('setActive')->with(1, range(1, ChangeRecording::MAX_OBJECTS), false, self::isInstanceOf(ProductRedirect::class));

        $result = ($this->tool($this->provider($this->finder($ids), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['category_ids' => [3]], 'action' => 'deactivate', 'redirect_type' => '301-category', 'max_changes' => 1000, 'dry_run' => false]),
            $this->context()
        );

        self::assertSame(ChangeRecording::MAX_OBJECTS, $result['changed']);
        self::assertSame(300, $result['remaining']);
    }

    public function testUpdateProducts_DeactivateWithoutRedirectOverHistoryLimit_IsNotCapped(): void
    {
        $ids = range(1, ChangeRecording::MAX_OBJECTS + 300);
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('withStatus')->willReturn($ids);
        $writer->expects(self::once())->method('setActive')->with(1, $ids, false, null);

        $result = ($this->tool($this->provider($this->finder($ids), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['category_ids' => [3]], 'action' => 'deactivate', 'dry_run' => false]),
            $this->context()
        );

        self::assertSame(count($ids), $result['changed']);
    }

    public function testUpdateProducts_DeactivateWithoutRedirect_KeepsTheRedirectsAsTheyAre(): void
    {
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('withStatus')->willReturn([10]);
        $writer->expects(self::never())->method('redirects');
        $writer->expects(self::once())->method('setActive')->with(1, [10], false, null);

        $result = ($this->tool($this->provider($this->finder([10, 11]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [10, 11]], 'action' => 'deactivate', 'dry_run' => false]),
            $this->context()
        );

        self::assertArrayNotHasKey('previous_redirects', $result);
    }

    public function testUpdateProducts_RedirectToAProductOfTheSelection_LeavesThatProductOut(): void
    {
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('redirectTarget')->with(true, 11, 1)->willReturn(['active' => true, 'root' => false]);
        $writer->method('withStatus')->willReturn([10, 11]);
        $writer->method('redirects')->willReturn([]);
        $writer->expects(self::never())->method('withUnreachableMainCategory');
        $writer->expects(self::never())->method('setActive');

        $result = ($this->tool($this->provider($this->finder([10, 11]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [10, 11]], 'action' => 'deactivate', 'redirect_type' => '301-product', 'redirect_target_id' => 11]),
            $this->context()
        );

        self::assertSame(1, $result['would_change']);
        self::assertSame('Product 11 is the redirect target: it is left as it is.', $result['notes'][0]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array{active: bool, root: bool}|null, string}>
     */
    public static function refusedRedirectProvider(): iterable
    {
        yield 'redirect with another action' => [['action' => 'activate', 'redirect_type' => '301-category'], null, 'only go with the action deactivate'];
        yield 'target without type' => [['action' => 'deactivate', 'redirect_target_id' => 4], null, 'needs redirect_type'];
        yield 'product redirect without target' => [['action' => 'deactivate', 'redirect_type' => '302-product'], null, 'needs redirect_target_id'];
        yield 'disabled target category' => [['action' => 'deactivate', 'redirect_type' => '301-category', 'redirect_target_id' => 4], ['active' => false, 'root' => false], 'Category #4 is disabled'];
        yield 'target product not in the shop' => [['action' => 'deactivate', 'redirect_type' => '301-product', 'redirect_target_id' => 4], null, 'Product #4 does not exist in this shop'];
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array{active: bool, root: bool}|null $target
     */
    #[DataProvider('refusedRedirectProvider')]
    public function testUpdateProducts_UnusableRedirect_IsRefusedBeforeAnyWrite(array $arguments, ?array $target, string $message): void
    {
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('redirectTarget')->willReturn($target);
        $writer->expects(self::never())->method('setActive');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        ($this->tool($this->provider($this->finder([10]), $writer), 'catalog_update_products')->handler)(
            new Args(['filter' => ['product_ids' => [10]], 'dry_run' => false] + $arguments),
            $this->context()
        );
    }

    private function provider(ProductFinder $finder, CatalogWriter $writer): CatalogTools
    {
        return new CatalogTools($finder, $writer, $this->createStub(ModuleLogger::class));
    }

    /**
     * @param list<int> $ids
     */
    private function finder(array $ids): ProductFinder
    {
        $finder = $this->createStub(ProductFinder::class);
        $finder->method('page')->willReturnCallback(
            static fn (int $idShop, int $idLang, ProductFilter $filter, int $limit, int $offset = 0): array => array_slice($ids, $offset, $limit)
        );
        $finder->method('count')->willReturn(count($ids));
        $finder->method('describe')->willReturn([]);

        return $finder;
    }

    /**
     * A writer for add_to_category: no product is in the category yet.
     *
     * @param list<int> $shops
     * @param list<int> $products
     *
     * @return CatalogWriter&\PHPUnit\Framework\MockObject\MockObject
     */
    private function writer(array $shops, array $products): CatalogWriter
    {
        $writer = $this->createMock(CatalogWriter::class);
        $writer->method('category')->willReturn(['id' => 7, 'name' => 'Sale']);
        $writer->method('inCategory')->willReturn([]);
        $writer->method('productShops')->with($products)->willReturn($shops);

        return $writer;
    }
}
