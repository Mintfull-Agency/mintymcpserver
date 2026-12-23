<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\CatalogWriter;
use Mintfull\MintyMcpServer\Catalog\ProductFinder;
use Mintfull\MintyMcpServer\Catalog\ProductSearchIndex;
use Mintfull\MintyMcpServer\Catalog\ProductShopGateway;
use Mintfull\MintyMcpServer\Catalog\ProductShopPlan;
use Mintfull\MintyMcpServer\Catalog\ProductShopRepository;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Tool\ProductShopTools;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;

final class ProductShopToolsTest extends CatalogToolsTestCase
{
    private ProductFinder&Stub $finder;
    private ProductShopRepository&Stub $repository;
    private ProductShopGateway&MockObject $gateway;
    private ProductSearchIndex&Stub $search;
    private CatalogWriter&MockObject $writer;

    protected function setUp(): void
    {
        $this->finder = $this->createStub(ProductFinder::class);
        $this->finder->method('describe')->willReturnCallback(static fn (int $idShop, int $idLang, array $ids): array => array_map(
            static fn (int $id): array => ['id_product' => $id],
            $ids
        ));
        $this->repository = $this->createStub(ProductShopRepository::class);
        $this->repository->method('shop')->willReturnCallback(static fn (int $id): ?array => $id > 3 ? null : [
            'id_shop' => $id,
            'name' => 'Shop ' . $id,
            'id_shop_group' => 1,
            'id_category' => 2,
            'share_stock' => false,
        ]);
        $this->repository->method('shops')->willReturn([['id_shop' => 1, 'name' => 'Shop 1'], ['id_shop' => 2, 'name' => 'Shop 2']]);
        $this->gateway = $this->createMock(ProductShopGateway::class);
        $this->gateway->method('multistoreActive')->willReturn(true);
        $this->search = $this->createStub(ProductSearchIndex::class);
        $this->search->method('isAutomatic')->willReturn(true);
        $this->search->method('refresh')->willReturn(true);
        $this->writer = $this->createMock(CatalogWriter::class);
    }

    public function testTools_RightsAndAnnotations(): void
    {
        $add = $this->tool($this->provider(), 'catalog_add_products_to_shop');
        $remove = $this->tool($this->provider(), 'catalog_remove_products_from_shop');

        self::assertSame(Capability::PRODUCTS_UPDATE, $add->capability);
        self::assertSame(['source_shop_id', 'filter'], $add->required);
        self::assertFalse($add->destructive);
        self::assertSame([Capability::PRODUCTS_DELETE], $remove->alsoRequires);
        self::assertTrue($remove->destructive);
        self::assertTrue($add->properties['dry_run']['default']);
        self::assertSame(ProductShopTools::MAX_CHANGES, $add->properties['max_changes']['maximum']);
    }

    public function testAdd_MultistoreOff_IsRefused(): void
    {
        $this->gateway = $this->createMock(ProductShopGateway::class);
        $this->gateway->method('multistoreActive')->willReturn(false);

        $this->expectException(ConflictException::class);
        $this->add(['source_shop_id' => 2, 'filter' => ['product_ids' => [10]]]);
    }

    public function testAdd_SourceIsThisShop_IsRefusedWithTheListOfShops(): void
    {
        try {
            $this->add(['source_shop_id' => 1, 'filter' => ['product_ids' => [10]]]);
            self::fail('Expected a refusal');
        } catch (InvalidArgumentsException $e) {
            self::assertStringContainsString('#2 Shop 2', (string) $e->hint());
        }
    }

    public function testAdd_EmptyFilter_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->add(['source_shop_id' => 2, 'filter' => []]);
    }

    public function testAdd_DryRun_CountsSkipsAndWritesNothing(): void
    {
        $this->matched([10, 11, 12], [10 => [2], 11 => [1, 2], 12 => [2]]);
        $this->repository->method('activeOn')->willReturn([10]);
        $this->repository->method('categoriesOnShop')->willReturn([10 => [9], 12 => []]);
        $this->repository->method('mainCategories')->willReturn([10 => 9, 12 => 15]);
        $this->gateway->expects(self::never())->method('addToShop');

        $result = $this->add(['source_shop_id' => 2, 'filter' => ['product_ids' => [10, 11, 12]]], true);

        self::assertSame(3, $result['matched']);
        self::assertSame([ProductShopPlan::SKIP_ALREADY_ON_SHOP => [11]], $result['skipped']);
        self::assertSame(2, $result['would_add']);
        self::assertSame([['id_product' => 10], ['id_product' => 12]], $result['sample']);
        self::assertSame(['id_shop' => 2, 'name' => 'Shop 2'], $result['source_shop']);
        $notes = implode("\n", $result['notes']);
        self::assertStringContainsString('1 enabled and 1 disabled', $notes);
        self::assertStringContainsString('home category only (12)', $notes);
        self::assertStringContainsString('change_revert', $notes);
    }

    public function testAdd_MoreThanOneCallWithoutMaxChanges_IsRefused(): void
    {
        $ids = range(1, ProductShopTools::MAX_CHANGES + 1);
        $this->matched($ids, array_fill_keys($ids, [2]));

        $this->expectException(InvalidArgumentsException::class);
        $this->add(['source_shop_id' => 2, 'filter' => ['category_ids' => [9]]], true);
    }

    public function testAdd_InSteps_ChangesTheFirstProductsAndCountsTheCalls(): void
    {
        $ids = range(1, 45);
        $this->matched($ids, array_fill_keys($ids, [2]));

        $result = $this->add(['source_shop_id' => 2, 'filter' => ['category_ids' => [9]], 'max_changes' => 20], true);

        self::assertSame(20, $result['would_add']);
        self::assertSame(25, $result['remaining']);
        self::assertSame(3, $result['calls']);
    }

    public function testAdd_EmployeeNotOnTheSourceShop_IsReportedThenRefused(): void
    {
        $this->matched([10], [10 => [2]]);

        $dryRun = $this->add(['source_shop_id' => 2, 'filter' => ['product_ids' => [10]]], true, $this->context());
        self::assertStringContainsString('Not allowed for your account', implode("\n", $dryRun['notes']));

        $this->gateway->expects(self::never())->method('addToShop');
        $this->expectException(ForbiddenException::class);
        $this->add(['source_shop_id' => 2, 'filter' => ['product_ids' => [10]]], false, $this->context());
    }

    public function testAdd_Run_AddsEachProductThenSignalsThem(): void
    {
        $this->matched([10, 12], [10 => [2], 12 => [2]]);
        $added = [];
        $this->gateway->expects(self::exactly(2))->method('addToShop')
            ->willReturnCallback(static function (int $id, int $from, int $to) use (&$added): void {
                $added[] = [$id, $from, $to];
            });
        $this->writer->expects(self::once())->method('notify')->with([10, 12]);

        $result = $this->add(['source_shop_id' => 2, 'filter' => ['product_ids' => [10, 12]]], false);

        self::assertSame([[10, 2, 1], [12, 2, 1]], $added);
        self::assertSame(2, $result['added']);
        self::assertSame([10, 12], $result['added_product_ids']);
    }

    public function testAdd_StopsOnAFailure_NamingTheProductsAddedBefore(): void
    {
        $this->matched([10, 12, 14], [10 => [2], 12 => [2], 14 => [2]]);
        $this->gateway->method('addToShop')->willReturnCallback(static function (int $id): void {
            if (12 === $id) {
                throw new ToolException('PrestaShop could not add product #12 to shop #1 (database error).');
            }
        });

        try {
            $this->add(['source_shop_id' => 2, 'filter' => ['product_ids' => [10, 12, 14]]], false);
            self::fail('Expected the call to stop');
        } catch (ToolException $e) {
            self::assertStringContainsString('stopped at product 12', $e->getMessage());
            self::assertStringContainsString('Changed before it: 10.', $e->getMessage());
        }
    }

    public function testRemove_DryRun_LeavesDefaultAndLastShopsAside(): void
    {
        $this->matched([10, 11, 12], [10 => [1, 2], 11 => [1], 12 => [1, 2]]);
        $this->repository->method('defaultShops')->willReturn([10 => 2, 11 => 1, 12 => 1]);
        $this->repository->method('advancedStockManaged')->willReturn([]);
        $this->repository->method('stockOnShop')->willReturn([10 => 4]);
        $this->repository->method('stockSharingShops')->willReturn([]);
        $this->gateway->expects(self::never())->method('removeFromShop');

        $result = $this->remove(['filter' => ['product_ids' => [10, 11, 12]]], true);

        self::assertSame(1, $result['would_remove']);
        self::assertSame([ProductShopPlan::SKIP_LAST_SHOP => [11], ProductShopPlan::SKIP_DEFAULT_SHOP => [12]], $result['skipped']);
        $notes = implode("\n", $result['notes']);
        self::assertStringContainsString('1 products have stock on this shop', $notes);
        self::assertStringContainsString('this is their default shop', $notes);
    }

    public function testRemove_StockSharedWithAShopOfTheGroupThatKeepsTheProduct_IsNotReportedLost(): void
    {
        $this->matched([10], [10 => [1, 2]]);
        $this->repository->method('defaultShops')->willReturn([10 => 2]);
        $this->repository->method('advancedStockManaged')->willReturn([]);
        $this->repository->method('stockOnShop')->willReturn([10 => 4]);
        $this->repository->method('stockSharingShops')->willReturn([1, 2]);

        $result = $this->remove(['filter' => ['product_ids' => [10]]], true);

        self::assertStringNotContainsString('have stock on this shop', implode("\n", $result['notes']));
    }

    public function testRemove_Run_TakesEachProductOffThisShop(): void
    {
        $this->matched([10, 12], [10 => [1, 2], 12 => [1, 3]]);
        $this->repository->method('defaultShops')->willReturn([10 => 2, 12 => 3]);
        $this->repository->method('advancedStockManaged')->willReturn([]);
        $removed = [];
        $this->gateway->expects(self::exactly(2))->method('removeFromShop')
            ->willReturnCallback(static function (int $id, int $shop) use (&$removed): void {
                $removed[] = [$id, $shop];
            });

        $result = $this->remove(['filter' => ['product_ids' => [10, 12]]], false);

        self::assertSame([[10, 1], [12, 1]], $removed);
        self::assertSame([10, 12], $result['removed_product_ids']);
    }

    /**
     * @param list<int> $ids
     * @param array<int, list<int>> $shops
     */
    private function matched(array $ids, array $shops): void
    {
        $this->finder->method('page')->willReturn($ids);
        $this->repository->method('shopsOf')->willReturn($shops);
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function add(array $args, bool $dryRun = true, ?AuthContext $context = null): array
    {
        return ($this->tool($this->provider(), 'catalog_add_products_to_shop')->handler)(
            new Args($args + ['dry_run' => $dryRun]),
            $context ?? $this->context(true)
        );
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function remove(array $args, bool $dryRun = true): array
    {
        return ($this->tool($this->provider(), 'catalog_remove_products_from_shop')->handler)(
            new Args($args + ['dry_run' => $dryRun]),
            $this->context()
        );
    }

    private function provider(): ProductShopTools
    {
        return new ProductShopTools($this->finder, $this->repository, $this->gateway, $this->search, $this->writer, $this->createStub(ModuleLogger::class));
    }
}
