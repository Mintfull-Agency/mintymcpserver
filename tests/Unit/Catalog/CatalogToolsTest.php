<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\CatalogWriter;
use Mintfull\MintyMcpServer\Catalog\PartialWrite;
use Mintfull\MintyMcpServer\Catalog\ProductFilter;
use Mintfull\MintyMcpServer\Catalog\ProductFinder;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Tool\CatalogTools;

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
        self::assertSame(['filter', 'action', 'category_id', 'dry_run'], array_keys($update->properties));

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
