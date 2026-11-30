<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\CategoryTextWriter;
use Mintfull\MintyMcpServer\Catalog\ProductTextWriter;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\CatalogTextTools;

final class CatalogTextToolsTest extends CatalogToolsTestCase
{
    public function testRegistration_Capabilities_FollowTheData(): void
    {
        $provider = $this->provider($this->createStub(ProductTextWriter::class));

        self::assertSame(Capability::PRODUCTS_READ, $this->tool($provider, 'catalog_get_product_texts')->capability);
        self::assertSame(Capability::PRODUCTS_UPDATE, $this->tool($provider, 'catalog_update_product_texts')->capability);
        self::assertSame(Capability::PRODUCTS_READ, $this->tool($provider, 'catalog_get_category_texts')->capability);
        self::assertSame(Capability::CATEGORIES_UPDATE, $this->tool($provider, 'catalog_update_category_texts')->capability);
        self::assertStringContainsString('shop_get_context', $this->tool($provider, 'catalog_update_product_texts')->description);
        self::assertStringContainsString('categories_list', $this->tool($provider, 'catalog_get_category_texts')->description);
    }

    public function testUpdateProductTexts_DryRun_ShowsPreviousTextsAndUrlChange(): void
    {
        $writer = $this->productWriter();
        $writer->expects(self::never())->method('update');

        $result = ($this->tool($this->provider($writer), 'catalog_update_product_texts')->handler)(
            new Args(['products' => [['product_id' => 10, 'fields' => ['name' => 'Balm', 'link_rewrite' => 'balm', 'meta_title' => 'Same']]], 'language' => 'en']),
            $this->context()
        );

        self::assertSame('en', $result['language']);
        self::assertSame(2, $result['id_lang']);
        self::assertSame(1, $result['would_change']);
        self::assertSame(['name' => 'Baume', 'link_rewrite' => 'baume'], $result['changes'][0]['previous_texts']);
        self::assertStringContainsString('(baume)', $result['notes'][0]);
    }

    public function testUpdateProductTexts_RefusalOnSave_NamesTheProductsAlreadyWritten(): void
    {
        $writer = $this->productWriter([10, 11]);
        $writer->method('update')->willReturnCallback(static function (int $idShop, int $idProduct): void {
            if (11 === $idProduct) {
                throw new InvalidArgumentsException('Product 11: summary is too long.');
            }
        });

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Product 11: summary is too long. Already written: 10; not written: the others.');

        ($this->tool($this->provider($writer), 'catalog_update_product_texts')->handler)(
            new Args([
                'products' => [['product_id' => 10, 'fields' => ['name' => 'Balm']], ['product_id' => 11, 'fields' => ['summary' => 'Long']]],
                'dry_run' => false,
            ]),
            $this->context()
        );
    }

    /**
     * @dataProvider invalidProductBatches
     *
     * @param array<string, mixed> $arguments
     */
    public function testUpdateProductTexts_InvalidBatch_IsRefusedBeforeWriting(array $arguments): void
    {
        $writer = $this->productWriter();
        $writer->expects(self::never())->method('update');

        $this->expectException(InvalidArgumentsException::class);

        ($this->tool($this->provider($writer), 'catalog_update_product_texts')->handler)(new Args($arguments + ['dry_run' => false]), $this->context());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidProductBatches(): array
    {
        return [
            'no entry' => [['products' => []]],
            'no product_id' => [['products' => [['fields' => ['name' => 'A']]]]],
            'former camelCase key' => [['products' => [['productId' => 10, 'fields' => ['name' => 'A']]]]],
            'no field' => [['products' => [['product_id' => 10, 'fields' => []]]]],
            'former camelCase field' => [['products' => [['product_id' => 10, 'fields' => ['metaTitle' => 'A']]]]],
            'given twice' => [['products' => [['product_id' => 10, 'fields' => ['name' => 'A']], ['product_id' => 10, 'fields' => ['name' => 'B']]]]],
            'too many' => [['products' => array_fill(0, 51, ['product_id' => 10, 'fields' => ['name' => 'A']])]],
            'unknown language' => [['products' => [['product_id' => 10, 'fields' => ['name' => 'A']]], 'language' => 'xx']],
        ];
    }

    public function testUpdateProductTexts_ProductNotOnTheShop_IsNotFound(): void
    {
        $this->expectException(NotFoundException::class);

        ($this->tool($this->provider($this->productWriter([])), 'catalog_update_product_texts')->handler)(
            new Args(['products' => [['product_id' => 10, 'fields' => ['name' => 'A']]]]),
            $this->context()
        );
    }

    public function testUpdateProductTexts_CoreExceptionOnSave_IsLoggedNotForwarded(): void
    {
        $writer = $this->productWriter([10, 11]);
        $writer->method('update')->willReturnCallback(static function (int $idShop, int $idProduct): void {
            if (11 === $idProduct) {
                throw new \Exception('SQL: UPDATE ps_product_lang SET ... (debug)');
            }
        });
        $logger = $this->createMock(ModuleLogger::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('SQL: UPDATE ps_product_lang'));

        try {
            ($this->tool($this->provider($writer, null, $logger), 'catalog_update_product_texts')->handler)(
                new Args(['products' => [['product_id' => 10, 'fields' => ['name' => 'Balm']], ['product_id' => 11, 'fields' => ['name' => 'Oil']]], 'dry_run' => false]),
                $this->context()
            );
            self::fail('No exception');
        } catch (ToolException $e) {
            self::assertMatchesRegularExpression('/^Product 11 was refused by PrestaShop on save \(reference [0-9a-f]{8}\)\. Already written: 10;/', $e->getMessage());
            self::assertStringNotContainsString('SQL', $e->getMessage());
        }
    }

    public function testUpdateCategoryTexts_LanguageWithoutTexts_DryRunWarnsAndRealRunRefuses(): void
    {
        $categories = $this->createMock(CategoryTextWriter::class);
        $categories->method('prepare')->willReturnArgument(1);
        $categories->method('texts')->willReturn([4 => [
            'parent_id' => 2,
            'active' => true,
            'texts' => [2 => ['name' => '', 'description' => '', 'additional_description' => '', 'meta_title' => '', 'meta_description' => '', 'link_rewrite' => '']],
            'missing' => [2],
        ]]);
        $categories->expects(self::never())->method('update');
        $tool = $this->tool($this->provider($this->createStub(ProductTextWriter::class), $categories), 'catalog_update_category_texts');
        $arguments = ['categories' => [['category_id' => 4, 'fields' => ['name' => 'Face care']]], 'language' => 'en'];

        $dryRun = ($tool->handler)(new Args($arguments), $this->context());
        self::assertStringContainsString('Category 4 has no texts in this language yet: give link_rewrite too.', $dryRun['notes'][0]);

        $this->expectException(InvalidArgumentsException::class);
        ($tool->handler)(new Args($arguments + ['dry_run' => false]), $this->context());
    }

    public function testGetCategoryTexts_OneLanguage_KeepsOnlyItWithOtherShops(): void
    {
        $categories = $this->createMock(CategoryTextWriter::class);
        $categories->expects(self::once())->method('texts')->with(1, [2], [4])
            ->willReturn([4 => ['parent_id' => 2, 'active' => true, 'texts' => [2 => ['name' => 'Face']], 'missing' => []]]);
        $categories->method('otherShops')->willReturn([4 => [2]]);

        $result = ($this->tool($this->provider($this->createStub(ProductTextWriter::class), $categories), 'catalog_get_category_texts')->handler)(
            new Args(['category_ids' => [4], 'language' => 'en']),
            $this->context()
        );

        self::assertSame([2], $result['categories'][0]['other_shops']);
        self::assertSame([['language' => 'en', 'id_lang' => 2, 'name' => 'Face']], $result['categories'][0]['texts']);
        self::assertSame([], $result['not_on_this_shop']);
    }

    /**
     * @param list<int> $onShop
     *
     * @return ProductTextWriter&\PHPUnit\Framework\MockObject\MockObject
     */
    private function productWriter(array $onShop = [10]): ProductTextWriter
    {
        $writer = $this->createMock(ProductTextWriter::class);
        $writer->method('cleanHtml')->willReturnArgument(1);
        $texts = [];
        foreach ($onShop as $id) {
            $texts[$id] = ['reference' => 'REF' . $id, 'texts' => ['name' => 'Baume', 'summary' => '', 'description' => '', 'meta_title' => 'Same', 'meta_description' => '', 'link_rewrite' => 'baume']];
        }
        $writer->method('texts')->willReturn($texts);

        return $writer;
    }

    private function provider(ProductTextWriter $writer, ?CategoryTextWriter $categories = null, ?ModuleLogger $logger = null): CatalogTextTools
    {
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('languages')->willReturn([
            ['id_lang' => 1, 'iso_code' => 'fr', 'name' => 'Français'],
            ['id_lang' => 2, 'iso_code' => 'en', 'name' => 'English'],
        ]);
        $languages->method('resolveIdLang')->willReturnCallback(static fn (?string $iso, int $idShop, int $default): int => match ($iso) {
            null => $default,
            'fr' => 1,
            'en' => 2,
            default => throw new InvalidArgumentsException('Unknown or inactive language "' . $iso . '". Available: fr, en.'),
        });
        $languages->method('isoCode')->willReturnCallback(static fn (int $idLang): string => 2 === $idLang ? 'en' : 'fr');

        return new CatalogTextTools($writer, $categories ?? $this->createStub(CategoryTextWriter::class), $languages, $logger ?? $this->createStub(ModuleLogger::class));
    }
}
