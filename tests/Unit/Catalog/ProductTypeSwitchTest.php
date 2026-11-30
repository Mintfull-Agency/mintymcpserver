<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\ProductTypeSwitch;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Repository\CatalogRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProductTypeSwitchTest extends TestCase
{
    public function testApply_StandardToVirtual_SetsTheCoreFlagsAndFoldsTheEcotax(): void
    {
        $product = $this->product('standard', ecotax: 0.5, price: 10.0);

        $this->switch()->apply($product, 'virtual', 1, false);

        self::assertSame('virtual', $product->product_type);
        self::assertTrue($product->is_virtual);
        self::assertFalse($product->cache_is_pack);
        self::assertSame(10.5, $product->price);
        self::assertSame(0.0, $product->ecotax);
    }

    public function testApply_VirtualToStandardWithoutFile_ClearsTheVirtualFlag(): void
    {
        $product = $this->product('virtual');
        $product->is_virtual = true;

        $this->switch()->apply($product, 'standard', 1, false);

        self::assertSame('standard', $product->product_type);
        self::assertFalse($product->is_virtual);
    }

    public function testApply_CreationAsVirtual_NeverQueriesTheExistingProduct(): void
    {
        $catalog = $this->createMock(CatalogRepository::class);
        $catalog->expects(self::never())->method('isPack');
        $catalog->expects(self::never())->method('hasEcotaxInOtherShops');
        $product = new \Product();

        (new ProductTypeSwitch($catalog))->apply($product, 'virtual', 1, true);

        self::assertTrue($product->is_virtual);
    }

    public function testApply_SameType_ChangesNothing(): void
    {
        $catalog = $this->createMock(CatalogRepository::class);
        $catalog->expects(self::never())->method(self::anything());
        $product = $this->product('virtual', ecotax: 0.5, price: 10.0);

        (new ProductTypeSwitch($catalog))->apply($product, 'virtual', 1, false);

        self::assertSame(10.0, $product->price);
    }

    /**
     * @return iterable<string, array{string, bool, bool, bool, bool, string, string}>
     */
    public static function refusedProvider(): iterable
    {
        // stored type, combinations, pack, file, ecotax elsewhere, requested type, message
        yield 'combinations type' => ['combinations', true, false, false, false, 'virtual', '"combinations" product'];
        yield 'pack type' => ['pack', false, true, false, false, 'virtual', '"pack" product'];
        // Combinations counted in every shop, not only the token shop (audit run 4, final critic).
        yield 'legacy standard with combinations in any shop' => ['standard', true, false, false, false, 'virtual', '"combinations" product'];
        yield 'legacy standard that is a pack' => ['standard', false, true, false, false, 'virtual', '"pack" product'];
        yield 'virtual with a downloadable file' => ['virtual', false, false, true, false, 'standard', 'downloadable file'];
        yield 'ecotax in another shop' => ['standard', false, false, false, true, 'virtual', 'ecotax in another shop'];
        yield 'unsupported target' => ['standard', false, false, false, false, 'pack', 'must be one of'];
    }

    #[DataProvider('refusedProvider')]
    public function testApply_UnsupportedSwitch_IsRefusedWithAHowToFix(
        string $stored,
        bool $combinations,
        bool $pack,
        bool $file,
        bool $ecotaxElsewhere,
        string $requested,
        string $message,
    ): void {
        $catalog = $this->createStub(CatalogRepository::class);
        $catalog->method('isPack')->willReturn($pack);
        $catalog->method('hasCombinationsInAnyShop')->willReturn($combinations);
        $catalog->method('hasDownloadableFile')->willReturn($file);
        $catalog->method('hasEcotaxInOtherShops')->willReturn($ecotaxElsewhere);
        $product = $this->product($stored);

        try {
            (new ProductTypeSwitch($catalog))->apply($product, $requested, 1, false);
            self::fail('Expected a refusal');
        } catch (InvalidArgumentsException $e) {
            self::assertStringContainsString($message, $e->getMessage());
            if ('unsupported target' !== $this->dataName()) {
                self::assertStringContainsString('Nothing was changed', (string) $e->hint());
            }
        }
        self::assertSame($stored, $product->product_type, 'the product must be left untouched');
    }

    private function switch(): ProductTypeSwitch
    {
        return new ProductTypeSwitch($this->createStub(CatalogRepository::class));
    }

    private function product(string $type, float $ecotax = 0.0, float $price = 0.0): \Product
    {
        $product = new \Product();
        $product->id = 47;
        $product->product_type = $type;
        $product->ecotax = $ecotax;
        $product->price = $price;

        return $product;
    }
}
