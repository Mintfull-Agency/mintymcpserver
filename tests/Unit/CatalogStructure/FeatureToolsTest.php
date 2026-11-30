<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure;

use Mintfull\MintyMcpServer\CatalogStructure\FeatureRepository;
use Mintfull\MintyMcpServer\CatalogStructure\FeatureService;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Tool\FeatureTools;
use PHPUnit\Framework\MockObject\MockObject;

final class FeatureToolsTest extends CatalogStructureTestCase
{
    private FeatureRepository&MockObject $features;
    private FeatureService&MockObject $service;
    private FeatureTools $tools;

    protected function setUp(): void
    {
        parent::setUp();
        $this->features = $this->createMock(FeatureRepository::class);
        $this->service = $this->createMock(FeatureService::class);
        $this->tools = new FeatureTools($this->features, $this->service, $this->scope(), $this->texts(), $this->createStub(ModuleLogger::class));
        $this->features->method('feature')->willReturnCallback(static fn (int $id): ?array => 6 === $id ? ['id_feature' => 6, 'position' => 2] : null);
        $this->features->method('value')->willReturnCallback(
            static fn (int $id): ?array => match ($id) {
                40 => ['id_feature_value' => 40, 'id_feature' => 6, 'custom' => false, 'position' => 0],
                41 => ['id_feature_value' => 41, 'id_feature' => 6, 'custom' => true, 'position' => 0],
                default => null,
            }
        );
    }

    public function testGetTools_EachTool_HasItsCapabilityAndAnnotations(): void
    {
        $this->assertToolContracts($this->tools, [
            'features_list' => [Capability::PRODUCTS_READ, true, false, true],
            'feature_get' => [Capability::PRODUCTS_READ, true, false, true],
            'feature_create' => [Capability::FEATURES_CREATE, false, false, true],
            'feature_update' => [Capability::FEATURES_UPDATE, false, false, true],
            'feature_delete' => [Capability::FEATURES_DELETE, false, true, false],
            'feature_value_create' => [Capability::FEATURES_CREATE, false, false, true],
            'feature_value_update' => [Capability::FEATURES_UPDATE, false, false, true],
            'feature_value_delete' => [Capability::FEATURES_DELETE, false, true, false],
        ]);
    }

    public function testGetFeature_ListsTheValuesWithTheirTranslations(): void
    {
        $this->features->method('values')->with(6, 1, 1, false, 100, 0)
            ->willReturn([['id_feature_value' => 40, 'value' => 'Coton', 'custom' => false, 'position' => 1, 'products_count' => 12]]);
        $this->features->method('valueTexts')->willReturn([40 => ['fr' => ['value' => 'Coton'], 'en' => ['value' => 'Cotton']]]);
        $this->features->method('productsCount')->willReturn(12);

        $result = $this->call($this->tools, 'feature_get', ['feature_id' => 6]);

        self::assertSame(3, $result['feature']['position']);
        self::assertSame('Cotton', $result['values'][0]['translations']['en']['value']);
        self::assertSame(12, $result['feature']['products_count_all_shops']);
    }

    public function testCreateFeature_ExistingName_ReturnsItWithoutCreating(): void
    {
        $this->features->method('featureNamed')->with('Matière', 1)->willReturn(6);
        $this->service->expects(self::never())->method('createFeature');

        $result = $this->call($this->tools, 'feature_create', ['name' => 'Matière']);

        self::assertFalse($result['created']);
        self::assertSame(6, $result['id_feature']);
        self::assertTrue($result['on_this_shop']);
    }

    public function testCreateFeature_WithPosition_CreatesThenMovesIt(): void
    {
        $this->service->expects(self::once())->method('createFeature')->with([1 => 'Matière', 2 => 'Material'], [1])->willReturn(9);
        $this->service->expects(self::once())->method('moveFeature')->with(9, 1, 1);

        $result = $this->call($this->tools, 'feature_create', ['name' => ['fr' => 'Matière', 'en' => 'Material'], 'position' => 1]);

        self::assertTrue($result['created']);
    }

    public function testUpdateFeature_NameOfAnotherFeature_IsRefused(): void
    {
        $this->features->method('featureNamed')->willReturn(7);
        $this->service->expects(self::never())->method('updateFeature');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Feature #7 already has the name "Couleur".');

        $this->call($this->tools, 'feature_update', ['feature_id' => 6, 'name' => 'Couleur']);
    }

    public function testDeleteFeature_SharedWithoutAllShops_IsRefusedBeforeTheReport(): void
    {
        $this->shops['feature:6'] = [1, 2];
        $this->service->expects(self::never())->method('deleteFeature');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('also on Outlet (2): deleting it changes it there too');

        $this->call($this->tools, 'feature_delete', ['feature_id' => 6]);
    }

    public function testDeleteFeature_DryRun_ReportsTheProductsThatLoseIt(): void
    {
        $this->features->method('valueIds')->willReturn([40, 41]);
        $this->features->method('productsCount')->willReturn(57);
        $this->features->method('productsSample')->willReturn([['id_product' => 1, 'name' => 'T-shirt']]);
        $this->service->expects(self::never())->method('deleteFeature');

        $result = $this->call($this->tools, 'feature_delete', ['feature_id' => 6]);

        self::assertSame(57, $result['products_losing_it']);
        self::assertSame(2, $result['values_deleted']);
        self::assertTrue($result['dry_run']);
    }

    public function testDeleteFeature_Confirmed_DeletesIt(): void
    {
        $this->features->method('valueIds')->willReturn([]);
        $this->service->expects(self::once())->method('deleteFeature')->with(6, 1, [1]);

        $result = $this->call($this->tools, 'feature_delete', ['feature_id' => 6, 'dry_run' => false]);

        self::assertTrue($result['deleted']);
    }

    public function testCreateValue_OnASharedFeature_NeedsAllShops(): void
    {
        $this->shops['feature:6'] = [1, 2];
        $this->service->expects(self::never())->method('createValue');

        $this->expectException(ConflictException::class);

        $this->call($this->tools, 'feature_value_create', ['feature_id' => 6, 'value' => 'Lin']);
    }

    public function testCreateValue_FeatureOfAnotherShop_IsNotFound(): void
    {
        $this->shops['feature:6'] = [2];

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('No feature #6 on this shop.');

        $this->call($this->tools, 'feature_value_create', ['feature_id' => 6, 'value' => 'Lin']);
    }

    public function testUpdateValue_CustomValue_PointsToTheProductTool(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('custom value of a single product');

        $this->call($this->tools, 'feature_value_update', ['feature_value_id' => 41, 'value' => 'Lin']);
    }

    public function testDeleteValue_Confirmed_DeletesItAndReportsTheProducts(): void
    {
        $this->features->method('productsCount')->willReturn(3);
        $this->service->expects(self::once())->method('deleteValue')->with(40);

        $result = $this->call($this->tools, 'feature_value_delete', ['feature_value_id' => 40, 'dry_run' => false]);

        self::assertTrue($result['deleted']);
        self::assertSame(3, $result['products_losing_it']);
    }

    public function testDeleteFeature_ProductsOfAnotherShopHaveIt_IsAConflict(): void
    {
        $this->features->method('productShops')->with(6, null)->willReturn([2]);
        $this->service->expects(self::never())->method('deleteFeature');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('is used by products of Outlet (2)');

        $this->call($this->tools, 'feature_delete', ['feature_id' => 6, 'dry_run' => false]);
    }

    public function testDeleteValue_ProductsOfAnotherShopWithAllShops_DeletesIt(): void
    {
        $this->features->method('productShops')->with(null, 40)->willReturn([1, 2]);
        $this->service->expects(self::once())->method('deleteValue')->with(40);

        $result = $this->call($this->tools, 'feature_value_delete', ['feature_value_id' => 40, 'dry_run' => false, 'all_shops' => true]);

        self::assertTrue($result['deleted']);
        self::assertSame([['id_shop' => 2, 'name' => 'Outlet']], $result['other_shops']);
    }
}
