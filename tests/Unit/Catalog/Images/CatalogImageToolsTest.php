<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog\Images;

use Mintfull\MintyMcpServer\Catalog\Images\DroppedImageStore;
use Mintfull\MintyMcpServer\Catalog\Images\ImagePreparer;
use Mintfull\MintyMcpServer\Catalog\Images\PhotoTargets;
use Mintfull\MintyMcpServer\Catalog\Images\ProductImageAttacher;
use Mintfull\MintyMcpServer\Catalog\ProductFinder;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolOutput;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\CatalogImageTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CatalogImageToolsTest extends TestCase
{
    private DroppedImageStore $store;
    private ProductImageAttacher&\PHPUnit\Framework\MockObject\MockObject $attacher;
    private ProductFinder $finder;

    protected function setUp(): void
    {
        $this->store = $this->createStub(DroppedImageStore::class);
        $this->attacher = $this->createMock(ProductImageAttacher::class);
        $this->finder = $this->createStub(ProductFinder::class);
        \Shop::$multistore = false;
    }

    protected function tearDown(): void
    {
        \Shop::$multistore = false;
        unset($_SERVER['REQUEST_TIME_FLOAT']);
    }

    /**
     * @return iterable<string, array{string, Capability, bool, bool}>
     */
    public static function contracts(): iterable
    {
        yield 'list dropped' => ['catalog_list_dropped_images', Capability::PRODUCTS_READ, true, false];
        yield 'read product photos' => ['catalog_get_product_images', Capability::PRODUCTS_READ, true, false];
        yield 'attach by folders' => ['catalog_attach_dropped_folders', Capability::PRODUCTS_UPDATE, false, false];
        yield 'attach' => ['catalog_attach_dropped_images', Capability::PRODUCTS_UPDATE, false, false];
        yield 'arrange' => ['catalog_arrange_product_images', Capability::PRODUCTS_UPDATE, false, false];
        yield 'delete' => ['catalog_delete_product_images', Capability::PRODUCTS_UPDATE, false, true];
    }

    #[DataProvider('contracts')]
    public function testGetTools_Tool_HasItsCapabilityAndAnnotations(string $name, Capability $capability, bool $readOnly, bool $destructive): void
    {
        $tool = $this->tool($name);

        self::assertSame($capability, $tool->capability);
        self::assertSame($readOnly, $tool->readOnly);
        self::assertSame($destructive, $tool->destructive);
        self::assertTrue($tool->idempotent);
    }

    public function testDeleteProductImages_Rights_AlsoNeedTheProductDeleteRight(): void
    {
        self::assertSame([Capability::PRODUCTS_UPDATE, Capability::PRODUCTS_DELETE], $this->tool('catalog_delete_product_images')->requiredCapabilities());
    }

    public function testAttachDroppedImages_PhotoAlreadyOnAnotherShopAsked_AsCover_CompletesTheExistingImage(): void
    {
        $this->givenDroppedPhotoOnProduct();
        $this->attacher->method('findSame')->willReturn(50);
        $this->attacher->method('shopsOfImage')->willReturn([1]);

        $result = $this->call('catalog_attach_dropped_images', ['attachments' => [['dropped_image_id' => 3, 'product_id' => 5, 'cover' => true]]]);

        self::assertSame(1, $result['would_link']);
        self::assertSame(0, $result['would_add']);
        self::assertSame('link: the product already shows this photo (image 50), added to shop(s) 2, made the cover', $result['photos'][0]['action']);
        self::assertSame([2], $result['photos'][0]['add_to_shops']);
        self::assertArrayNotHasKey('make_cover', $result['photos'][0]);
    }

    public function testAttachDroppedImages_PhotoTheProductAlreadyShowsEverywhere_IsRecordedAsAttached(): void
    {
        $this->store = $this->createMock(DroppedImageStore::class);
        $this->givenDroppedPhotoOnProduct();
        $this->attacher->method('findSame')->willReturn(50);
        $this->attacher->method('shopsOfImage')->willReturn([1, 2]);
        $this->store->expects(self::once())->method('recordAttachment')->with(3, 5, 50);

        $result = $this->call('catalog_attach_dropped_images', ['attachments' => [['dropped_image_id' => 3, 'product_id' => 5]], 'dry_run' => false]);

        self::assertSame(1, $result['skipped']);
        self::assertSame('skip: the product already shows this photo', $result['photos'][0]['action']);
    }

    public function testAttachDroppedImages_WriteFails_GivesAReferenceNotTheRawError(): void
    {
        $this->givenDroppedPhotoOnProduct();
        $this->attacher->method('attach')->willThrowException(new \RuntimeException('SQLSTATE[42S02]: table ps_secret missing'));

        try {
            $this->call('catalog_attach_dropped_images', ['attachments' => [['dropped_image_id' => 3, 'product_id' => 5]], 'dry_run' => false]);
            self::fail('No error');
        } catch (ToolException $e) {
            self::assertStringNotContainsString('SQLSTATE', $e->getMessage());
            self::assertStringContainsString('Dropped photo 3 could not be put on product 5 (reference ', $e->getMessage());
            self::assertStringContainsString('Already added: none', $e->getMessage());
        }
    }

    public function testAttachDroppedImages_PastTheTimeBudget_LeavesTheRestForTheNextCall(): void
    {
        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 3600;
        $this->givenDroppedPhotoOnProduct();
        $this->attacher->expects(self::never())->method('imagesOfAllShops');

        $result = $this->call('catalog_attach_dropped_images', ['attachments' => [['dropped_image_id' => 3, 'product_id' => 5]]]);

        self::assertSame(1, $result['remaining']);
        self::assertSame('next call', $result['photos'][0]['action']);
        self::assertArrayHasKey('next', $result);
    }

    public function testGetTools_Arguments_AreSnakeCase(): void
    {
        foreach ($this->tools()->getTools() as $tool) {
            foreach (array_keys($tool->properties) as $property) {
                self::assertMatchesRegularExpression('/^[a-z_]+$/', $property, $tool->name);
            }
            self::assertDoesNotMatchRegularExpression('/\b(dryRun|allShops|combinationIds|imageIds|productIds|coverImageId)\b/', $tool->description, $tool->name);
        }
    }

    public function testGetProductImages_MoreThanTwentyProducts_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Give 1 to 20 product ids (see catalog_find_products).');

        $this->call('catalog_get_product_images', ['product_ids' => range(1, 21)]);
    }

    public function testGetProductImages_ProductOfAnotherShop_IsListedApart(): void
    {
        $this->finder->method('describe')->willReturn([self::product(5)]);
        $this->attacher->method('images')->willReturn([['id' => 50, 'position' => 1, 'cover' => true, 'legend' => 'Mini sac', 'fingerprint' => null]]);
        $this->attacher->method('combinations')->willReturn([]);

        $output = $this->call('catalog_get_product_images', ['product_ids' => [5, 6]]);

        self::assertInstanceOf(ToolOutput::class, $output);
        self::assertSame([6], $output->data['not_on_this_shop']);
        self::assertSame(['image_id' => 50, 'position' => 1, 'cover' => true, 'legend' => 'Mini sac'], $output->data['products'][0]['images'][0]);
        self::assertSame([], $output->images);
    }

    public function testAttachDroppedImages_UnknownDroppedPhoto_IsNotFound(): void
    {
        $this->store->method('getMany')->willReturn([]);

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('Unknown dropped photo(s) 3 (see catalog_list_dropped_images).');

        $this->call('catalog_attach_dropped_images', ['attachments' => [['dropped_image_id' => 3, 'product_id' => 5]]]);
    }

    public function testAttachDroppedImages_ProductOnAShopTheEmployeeCannotManage_IsForbidden(): void
    {
        \Shop::$multistore = true;
        $this->store->method('getMany')->willReturn([3 => ['id_dropped_image' => 3]]);
        $this->finder->method('describe')->willReturn([self::product(5)]);
        $this->attacher->method('shopsOfProduct')->willReturn([1, 2]);

        $this->expectException(ForbiddenException::class);

        $this->call('catalog_attach_dropped_images', ['attachments' => [['dropped_image_id' => 3, 'product_id' => 5]]]);
    }

    public function testArrangeProductImages_NeitherOrderNorCover_IsRefused(): void
    {
        $this->finder->method('describe')->willReturn([self::product(5)]);
        $this->attacher->method('images')->willReturn([]);

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Give the new order (image_ids), the new cover (cover_image_id), or both.');

        $this->call('catalog_arrange_product_images', ['product_id' => 5]);
    }

    public function testArrangeProductImages_OrderNamingAPhotoTwice_IsRefused(): void
    {
        $this->finder->method('describe')->willReturn([self::product(5)]);
        $this->attacher->method('images')->willReturn([self::image(10), self::image(11)]);

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('image_ids must list every photo of product 5 on this shop once: 10, 11');

        $this->call('catalog_arrange_product_images', ['product_id' => 5, 'image_ids' => [10, 10, 11]]);
    }

    public function testArrangeProductImages_AllShopsOnAShopTheEmployeeCannotManage_IsForbidden(): void
    {
        \Shop::$multistore = true;
        $this->finder->method('describe')->willReturn([self::product(5)]);
        $this->attacher->method('images')->willReturn([self::image(10), self::image(11)]);
        $this->attacher->method('order')->willReturn([10, 11]);
        $this->attacher->method('shopsOfImage')->willReturn([1, 2]);

        $this->expectException(ForbiddenException::class);

        $this->call('catalog_arrange_product_images', ['product_id' => 5, 'image_ids' => [11, 10], 'all_shops' => true]);
    }

    public function testArrangeProductImages_DryRunOnThisShopOnly_GivesThePreviousOrderBack(): void
    {
        $this->finder->method('describe')->willReturn([self::product(5)]);
        $this->attacher->method('images')->willReturn([self::image(10, true), self::image(11)]);
        $this->attacher->method('order')->willReturn([10, 11]);
        $this->attacher->method('shopsOfImage')->willReturn([1]);

        $result = $this->call('catalog_arrange_product_images', ['product_id' => 5, 'image_ids' => [11, 10], 'cover_image_id' => 11]);

        self::assertSame([
            'dry_run' => true,
            'product_id' => 5,
            'order' => [11, 10],
            'cover' => 11,
            'previous_order' => [10, 11],
            'previous_cover' => 10,
            'shops' => [1],
        ], $result);
    }

    public function testDeleteProductImages_MoreThanTwentyPhotos_IsRefused(): void
    {
        $this->finder->method('describe')->willReturn([self::product(5)]);

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Give between 1 and 20 photos to delete.');

        $this->call('catalog_delete_product_images', ['product_id' => 5, 'image_ids' => range(1, 21)]);
    }

    public function testDeleteProductImages_AllShopsOnAShopTheEmployeeCannotManage_IsForbidden(): void
    {
        \Shop::$multistore = true;
        $this->finder->method('describe')->willReturn([self::product(5)]);
        $this->attacher->method('images')->willReturn([self::image(10)]);
        $this->attacher->method('shopsOfImage')->willReturn([1, 3]);

        $this->expectException(ForbiddenException::class);

        $this->call('catalog_delete_product_images', ['product_id' => 5, 'image_ids' => [10], 'all_shops' => true]);
    }

    private function givenDroppedPhotoOnProduct(): void
    {
        $this->store->method('getMany')->willReturn([3 => [
            'id_dropped_image' => 3,
            'original_name' => 'MINI02/01.jpg',
            'fingerprint' => '00001c1c0f1f1f1f:ffffff:' . str_repeat('c8142880', 2) . str_repeat('ffffff00', 14),
            'attachments' => '[]',
        ]]);
        $this->finder->method('describe')->willReturn([self::product(5)]);
        $this->attacher->method('shopsOfProduct')->willReturn([1, 2]);
        $this->attacher->method('exists')->willReturn(true);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>|ToolOutput
     */
    private function call(string $name, array $arguments): array|ToolOutput
    {
        return ($this->tool($name)->handler)(new Args($arguments), $this->context());
    }

    private function tool(string $name): ToolDefinition
    {
        foreach ($this->tools()->getTools() as $tool) {
            if ($name === $tool->name) {
                return $tool;
            }
        }

        self::fail($name . ' not registered');
    }

    private function tools(): CatalogImageTools
    {
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('resolveIdLang')->willReturn(1);
        $languages->method('languageIds')->willReturn([1]);
        $languages->method('isoCode')->willReturn('fr');

        return new CatalogImageTools(
            $this->store,
            $this->attacher,
            $this->finder,
            $this->createStub(PhotoTargets::class),
            $this->createStub(ImagePreparer::class),
            $languages,
            $this->createStub(ModuleLogger::class)
        );
    }

    private function context(): AuthContext
    {
        $capabilities = [Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE];

        return new AuthContext(
            new Token(1, 1, 1, 'test', 'mcp_test', $capabilities, [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(),
            1,
            1,
            new AccessReport($capabilities, []),
            '127.0.0.1'
        );
    }

    /**
     * @return array{id: int, name: string, reference: string, brand: string, default_category: string, price_tax_excl: float, quantity: int, active: bool}
     */
    private static function product(int $id): array
    {
        return ['id' => $id, 'name' => 'Mini sac', 'reference' => 'MINI02', 'mpn' => '', 'supplier_reference' => '', 'brand' => '', 'default_category' => '', 'price_tax_excl' => 0.0, 'quantity' => 0, 'active' => true];
    }

    /**
     * @return array{id: int, position: int, cover: bool, legend: string, fingerprint: null}
     */
    private static function image(int $id, bool $cover = false): array
    {
        return ['id' => $id, 'position' => $id, 'cover' => $cover, 'legend' => '', 'fingerprint' => null];
    }
}
