<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration;

/**
 * Deletes copies of product 1 of the demo data, which has combinations and images.
 */
final class ProductDeleteTest extends IntegrationTestCase
{
    private const SOURCE = 1;

    public function testProductDelete_ProductWithImages_LeavesNoRow(): void
    {
        $source = self::productRows(self::SOURCE);
        $idProduct = self::copyWithImages();

        $dryRun = self::tool('product_delete', ['id_product' => $idProduct]);
        self::assertTrue($dryRun['dry_run']);
        self::assertSame($source['image'], self::productRows($idProduct)['image'], 'images after the dry run');

        $result = self::tool('product_delete', ['id_product' => $idProduct, 'dry_run' => false]);

        self::assertTrue($result['deleted']);
        self::assertSame(array_fill_keys(self::PRODUCT_TABLES, 0), self::productRows($idProduct), 'rows of the deleted product');
        self::assertSame($source, self::productRows(self::SOURCE), 'rows of the source');
    }

    public function testDeleteProductImages_OneImage_KeepsTheOthersInOrder(): void
    {
        $idProduct = self::copyWithImages();
        $images = self::images($idProduct);
        $deleted = array_key_first($images);

        $result = self::tool('catalog_delete_product_images', ['product_id' => $idProduct, 'image_ids' => [$deleted], 'dry_run' => false]);

        self::assertArrayNotHasKey('error', (array) $result['deletions'][0]);
        $left = self::images($idProduct);
        self::assertSame(array_slice(array_keys($images), 1), array_keys($left));
        self::assertSame(range(1, count($left)), array_values($left), 'positions');
        self::assertSame(0, self::countRows('ps_image_shop WHERE id_image = ?', [$deleted]));

        self::tool('product_delete', ['id_product' => $idProduct, 'dry_run' => false]);
        self::assertSame(array_fill_keys(self::PRODUCT_TABLES, 0), self::productRows($idProduct), 'rows of the deleted product');
    }

    private static function copyWithImages(): int
    {
        $idProduct = (int) self::tool('product_duplicate', ['id_product' => self::SOURCE, 'dry_run' => false])['id_product'];
        self::assertGreaterThan(1, self::productRows($idProduct)['image'], 'images of the copy');

        return $idProduct;
    }

    /**
     * @return array<int, int> position by image ID, in order
     */
    private static function images(int $idProduct): array
    {
        $rows = self::rows('SELECT id_image, position FROM ps_image WHERE id_product = ? ORDER BY position', [$idProduct]);

        return array_map('intval', array_column($rows, 'position', 'id_image'));
    }
}
