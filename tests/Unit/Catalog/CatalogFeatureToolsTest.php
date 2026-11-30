<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\CatalogWriter;
use Mintfull\MintyMcpServer\Catalog\FeatureWriter;
use Mintfull\MintyMcpServer\Catalog\ProductMatcher;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\CatalogFeatureTools;

final class CatalogFeatureToolsTest extends CatalogToolsTestCase
{
    private const NEW_FEATURE_ROW = ['rows' => [['product_id' => 10, 'feature' => 'Score', 'value' => 'A']]];

    public function testRegistration_ToolAndPrompt_RequireProductRights(): void
    {
        $provider = $this->provider($this->features(null));

        $tool = $this->tool($provider, 'catalog_set_product_features');
        self::assertSame(Capability::PRODUCTS_UPDATE, $tool->capability);
        self::assertTrue($tool->destructive);
        self::assertSame(['rows', 'create_missing', 'dry_run'], array_keys($tool->properties));

        $prompt = $provider->getPrompts()[0];
        self::assertSame('catalog_import_features', $prompt->name);
        self::assertSame([Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE], $prompt->capabilities);
    }

    public function testImportFeaturesPrompt_Conventions_AreQuotedWithSnakeCaseArguments(): void
    {
        $text = CatalogFeatureTools::importFeaturesPrompt('Beauty', 'Score bands: A >= 80');

        self::assertStringContainsString('"Beauty"', $text);
        self::assertStringContainsString("CONVENTIONS OF THE SHOP (follow them exactly)\nScore bands: A >= 80", $text);
        self::assertStringContainsString('dry_run true', $text);
        self::assertStringContainsString('create_missing true', $text);
        self::assertStringContainsString('name_contains', $text);
        self::assertStringNotContainsString('CONVENTIONS', CatalogFeatureTools::importFeaturesPrompt('Beauty', ' '));
    }

    public function testSetProductFeatures_MissingFeatureWithoutCreateRight_DryRunSaysSo(): void
    {
        $result = ($this->tool($this->provider($this->features(null)), 'catalog_set_product_features')->handler)(
            new Args(self::NEW_FEATURE_ROW),
            $this->context(false, [Capability::FEATURES_CREATE])
        );

        self::assertTrue($result['dry_run']);
        self::assertSame(['Score'], $result['features_to_create']);
        self::assertSame(1, $result['would_change']);
        self::assertStringContainsString('"features.create"', $result['notes'][0]);
    }

    public function testSetProductFeatures_MissingFeatureWithoutCreateMissing_IsRefused(): void
    {
        $features = $this->features(null);
        $features->expects(self::never())->method('create');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('create_missing true');

        ($this->tool($this->provider($features), 'catalog_set_product_features')->handler)(
            new Args(self::NEW_FEATURE_ROW + ['dry_run' => false]),
            $this->context()
        );
    }

    public function testSetProductFeatures_CreateMissingWithoutCreateRight_IsForbidden(): void
    {
        $features = $this->features(null);
        $features->expects(self::never())->method('create');
        $features->expects(self::never())->method('set');

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('features.create');

        ($this->tool($this->provider($features), 'catalog_set_product_features')->handler)(
            new Args(self::NEW_FEATURE_ROW + ['dry_run' => false, 'create_missing' => true]),
            $this->context(true, [Capability::FEATURES_CREATE])
        );
    }

    public function testSetProductFeatures_ProductOfAnUnmanagedShop_IsForbidden(): void
    {
        \Shop::$multistore = true;
        $features = $this->features(3, 30);
        $features->expects(self::never())->method('set');

        $this->expectException(ForbiddenException::class);

        ($this->tool($this->provider($features, [1, 2]), 'catalog_set_product_features')->handler)(
            new Args(self::NEW_FEATURE_ROW + ['dry_run' => false]),
            $this->context()
        );
    }

    public function testSetProductFeatures_ExistingFeatureAndValue_WritesAndGivesUndoRows(): void
    {
        $features = $this->features(3, 30);
        $features->method('current')->willReturn([10 => [3 => [
            ['id' => 31, 'value' => 'B', 'custom' => false],
            ['id' => 90, 'value' => 'Très bien', 'custom' => true],
        ]]]);
        $features->method('texts')->with([90])->willReturn([90 => [1 => 'Très bien', 2 => 'Very good', 9 => 'Inactive language']]);
        $features->expects(self::once())->method('set')->with(10, 3, [30]);

        $result = ($this->tool($this->provider($features), 'catalog_set_product_features')->handler)(
            new Args(self::NEW_FEATURE_ROW + ['dry_run' => false]),
            $this->context(false, [Capability::FEATURES_CREATE])
        );

        self::assertSame(1, $result['changed']);
        self::assertSame([[
            'product_id' => 10,
            'feature' => 'Score',
            'values' => [
                ['value' => 'B', 'custom' => false],
                ['value' => 'Très bien', 'custom' => true, 'translations' => ['fr' => 'Très bien', 'en' => 'Very good']],
            ],
        ]], $result['undo_rows']);
    }

    public function testSetProductFeatures_UnknownProduct_IsReportedWithItsSnakeCaseKey(): void
    {
        $result = ($this->tool($this->provider($this->features(3, 30), [1], []), 'catalog_set_product_features')->handler)(
            new Args(self::NEW_FEATURE_ROW),
            $this->context()
        );

        self::assertSame(['count' => 1, 'list' => ['product_id 10']], $result['not_found']);
        self::assertSame(0, $result['would_change']);
    }

    public function testSetProductFeatures_UndoRows_AreAcceptedAsInputAndCreateTheCustomValue(): void
    {
        $features = $this->features(3, 30);
        $features->method('current')->willReturn([10 => [3 => [['id' => 31, 'value' => 'A', 'custom' => false]]]]);
        $features->expects(self::once())->method('createCustomValue')->with(3, 'Très bien', [2 => 'Very good', 1 => 'Très bien'])->willReturn(91);
        $features->expects(self::once())->method('set')->with(10, 3, [30, 91]);

        ($this->tool($this->provider($features), 'catalog_set_product_features')->handler)(
            new Args(['rows' => [[
                'product_id' => 10,
                'feature' => 'Score',
                'values' => [['value' => 'B', 'custom' => false], ['value' => 'Très bien', 'custom' => true, 'translations' => ['en' => 'Very good']]],
            ]], 'dry_run' => false]),
            $this->context(false, [Capability::FEATURES_CREATE])
        );
    }

    public function testSetProductFeatures_FailureOnTheSecondRow_ReportsTheFirstAndItsUndoRows(): void
    {
        $features = $this->features(3, 30);
        $features->method('current')->willReturn([10 => [3 => [['id' => 31, 'value' => 'B', 'custom' => false]]]]);
        $features->method('set')->willReturnCallback(static function (int $idProduct): void {
            if (11 === $idProduct) {
                throw new \RuntimeException('SQLSTATE secret details');
            }
        });

        try {
            ($this->tool($this->provider($features, [1], ['10' => [10], '11' => [11]]), 'catalog_set_product_features')->handler)(
                new Args(['rows' => [
                    ['product_id' => 10, 'feature' => 'Score', 'value' => 'A'],
                    ['product_id' => 11, 'feature' => 'Score', 'value' => 'A'],
                ], 'dry_run' => false]),
                $this->context()
            );
            self::fail('No exception');
        } catch (ToolException $e) {
            self::assertStringContainsString('Stopped at product 11', $e->getMessage());
            self::assertStringContainsString('1 change(s) were written before it', $e->getMessage());
            self::assertStringContainsString('{"product_id":10,"feature":"Score","values":[{"value":"B","custom":false}]}', $e->getMessage());
            self::assertStringNotContainsString('SQLSTATE', $e->getMessage());
        }
    }

    public function testBuildUndoRows_RemovedFeature_GivesAnEmptyList(): void
    {
        self::assertSame(
            [['product_id' => 4, 'feature' => 'Label', 'values' => []]],
            CatalogFeatureTools::buildUndoRows([['product' => 4, 'feature' => 'Label', 'before' => []]], [], [1 => 'fr'])
        );
    }

    /**
     * @param list<int> $productShops
     * @param array<string, list<int>>|null $matches
     */
    private function provider(FeatureWriter $features, array $productShops = [1], ?array $matches = null): CatalogFeatureTools
    {
        $matcher = $this->createStub(ProductMatcher::class);
        $matcher->method('match')->willReturnCallback(
            static fn (int $idShop, string $by, array $keys): array => 'product_id' === $by && [] !== $keys ? ($matches ?? ['10' => [10]]) : []
        );
        $catalog = $this->createStub(CatalogWriter::class);
        $catalog->method('productShops')->willReturn($productShops);
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('languages')->willReturn([
            ['id_lang' => 1, 'iso_code' => 'fr', 'name' => 'Français'],
            ['id_lang' => 2, 'iso_code' => 'en', 'name' => 'English'],
        ]);
        $languages->method('resolveIdLang')->willReturnCallback(static fn (?string $iso): int => 'en' === $iso ? 2 : 1);

        return new CatalogFeatureTools($features, $matcher, $catalog, $languages, $this->createStub(ModuleLogger::class));
    }

    /**
     * @return FeatureWriter&\PHPUnit\Framework\MockObject\MockObject
     */
    private function features(?int $idFeature, ?int $idValue = null): FeatureWriter
    {
        $features = $this->createMock(FeatureWriter::class);
        $features->method('find')->willReturn($idFeature);
        $features->method('findValue')->willReturn($idValue);
        $features->method('shopIds')->willReturn([1]);

        return $features;
    }
}
