<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\Images\ImageRemover;
use Mintfull\MintyMcpServer\Catalog\ProductRemover;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Product 7, images 12 and 13, deleted with a token of shop 1.
 */
final class ProductRemoverTest extends TestCase
{
    private const SHOP = 1;

    /** Whether another shop has the product. */
    private bool $onAnotherShop = false;
    /** Whether the row of the product is still there. */
    private bool $exists = true;
    private \Db $db;
    private ImageRemover&MockObject $images;

    protected function setUp(): void
    {
        \Shop::$context = [\Shop::CONTEXT_SHOP, self::SHOP];
        $this->db = new class (fn (string $sql): string|false => str_contains($sql, 'product_shop') ? ($this->onAnotherShop ? '2' : false) : ($this->exists ? '7' : false)) extends \Db {
            public function __construct(private readonly \Closure $answer)
            {
            }

            public function getValue(string $sql, bool $useCache = true): mixed
            {
                return ($this->answer)($sql);
            }
        };
        $this->images = $this->createMock(ImageRemover::class);
        $this->images->method('imagesOf')->willReturn([12, 13]);
    }

    public function testRemove_CoreDeletesTheProduct_CallsItOnceInTheContextOfAllShops(): void
    {
        $this->images->expects(self::never())->method('removeImages');
        $product = $this->product([function (): bool {
            self::assertSame(\Shop::CONTEXT_ALL, \Shop::$context[0]);

            return $this->rowsGone(true);
        }]);

        self::assertTrue($this->remover()->remove($product, self::SHOP));

        self::assertSame(1, $product->calls);
        self::assertSame([\Shop::CONTEXT_SHOP, self::SHOP], \Shop::$context);
        self::assertSame([
            'DELETE stock_available WHERE `id_product` = 7',
            'DELETE product_carrier WHERE `id_product` = 7',
            'DELETE mintymcpserver_image_fingerprint WHERE `id_image` IN (12, 13)',
        ], $this->db->queries);
    }

    public function testRemove_AnotherShopHasTheProduct_NeverTouchesItsImages(): void
    {
        $this->onAnotherShop = true;
        $this->images->expects(self::never())->method(self::anything());
        $product = $this->product([static function (): bool {
            self::assertSame([\Shop::CONTEXT_SHOP, self::SHOP], \Shop::$context);

            return true;
        }]);

        self::assertTrue($this->remover()->remove($product, self::SHOP));
        self::assertSame([], $this->db->queries);
    }

    /**
     * @dataProvider stoppedHalfWay
     */
    public function testRemove_CoreStoppedOnAnImage_RemovesTheImagesThenFinishes(?\Error $error): void
    {
        $this->images->expects(self::once())->method('removeImages')->with(7, [12, 13])->willReturn(true);
        $product = $this->product([
            fn (): bool => $this->rowsGone(false, $error),
            static fn (): bool => true,
        ]);

        self::assertTrue($this->remover()->remove($product, self::SHOP));
        self::assertSame(2, $product->calls);
    }

    /**
     * @return iterable<string, array{\Error|null}>
     */
    public static function stoppedHalfWay(): iterable
    {
        yield 'original file missing' => [null];
        yield 'no Symfony container on 8.1.0' => [new \Error('Call to a member function get() on null')];
    }

    public function testRemove_CoreRefuses_KeepsTheImages(): void
    {
        $this->images->expects(self::never())->method('removeImages');
        $product = $this->product([static fn (): bool => false]);

        self::assertFalse($this->remover()->remove($product, self::SHOP));
        self::assertSame(1, $product->calls);
        self::assertSame([], $this->db->queries);
    }

    public function testRemove_CrashBeforeTheProductIsDeleted_GoesThroughAndKeepsTheImages(): void
    {
        $this->images->expects(self::never())->method('removeImages');
        $product = $this->product([static fn (): bool => throw new \Error('a module')]);

        try {
            $this->remover()->remove($product, self::SHOP);
            self::fail('The error is hidden.');
        } catch (\Error $e) {
            self::assertSame('a module', $e->getMessage());
        }
        self::assertSame([\Shop::CONTEXT_SHOP, self::SHOP], \Shop::$context);
    }

    /**
     * @dataProvider imagesNotRemoved
     *
     * @param \Closure(): bool $removeImages
     */
    public function testRemove_ImagesNotRemoved_CleansUpThenSaysTheProductIsPartlyDeleted(\Closure $removeImages): void
    {
        $this->images->expects(self::once())->method('removeImages')->willReturnCallback($removeImages);
        $product = $this->product([fn (): bool => $this->rowsGone(false), static fn (): bool => true]);

        try {
            $this->remover()->remove($product, self::SHOP);
            self::fail('The partial deletion is hidden.');
        } catch (ToolException $e) {
            self::assertStringStartsWith('The product is deleted, but', $e->getMessage());
        }
        self::assertSame(2, $product->calls);
        self::assertSame([
            'DELETE stock_available WHERE `id_product` = 7',
            'DELETE product_carrier WHERE `id_product` = 7',
            'DELETE mintymcpserver_image_fingerprint WHERE `id_image` IN (12, 13)',
        ], $this->db->queries);
    }

    /**
     * @return iterable<string, array{\Closure(): bool}>
     */
    public static function imagesNotRemoved(): iterable
    {
        yield 'an image is left' => [static fn (): bool => false];
        yield 'a module hooked on the image deletion throws' => [static fn (): bool => throw new \Exception('a module')];
    }

    /**
     * @dataProvider stoppedAgain
     *
     * @param \Closure(): bool $secondDelete
     */
    public function testRemove_CoreStopsAgain_CleansUpThenSaysTheProductIsPartlyDeleted(\Closure $secondDelete): void
    {
        $this->images->expects(self::once())->method('removeImages')->willReturn(true);
        $product = $this->product([fn (): bool => $this->rowsGone(false, new \Error('a module')), $secondDelete]);

        try {
            $this->remover()->remove($product, self::SHOP);
            self::fail('The partial deletion is hidden.');
        } catch (ToolException $e) {
            self::assertStringStartsWith('The product is deleted, but', $e->getMessage());
        }
        self::assertSame(2, $product->calls);
        self::assertSame([
            'DELETE stock_available WHERE `id_product` = 7',
            'DELETE product_carrier WHERE `id_product` = 7',
            'DELETE mintymcpserver_image_fingerprint WHERE `id_image` IN (12, 13)',
        ], $this->db->queries);
        self::assertSame([\Shop::CONTEXT_SHOP, self::SHOP], \Shop::$context);
    }

    /**
     * @return iterable<string, array{\Closure(): bool}>
     */
    public static function stoppedAgain(): iterable
    {
        yield 'refused' => [static fn (): bool => false];
        yield 'the same module throws again' => [static fn (): bool => throw new \Error('a module')];
    }

    private function rowsGone(bool $result, ?\Error $error = null): bool
    {
        $this->exists = false;
        if (null !== $error) {
            throw $error;
        }

        return $result;
    }

    /**
     * @param list<\Closure(): bool> $deletes what each call to delete() does
     */
    private function product(array $deletes): \Product
    {
        $product = new class ($deletes) extends \Product {
            public int $calls = 0;

            /**
             * @param list<\Closure(): bool> $deletes
             */
            public function __construct(private readonly array $deletes)
            {
            }

            public function delete(): bool
            {
                return ($this->deletes[$this->calls++])();
            }
        };
        $product->id = 7;

        return $product;
    }

    private function remover(): ProductRemover
    {
        return new ProductRemover($this->db, $this->images, $this->createStub(ModuleLogger::class));
    }
}
