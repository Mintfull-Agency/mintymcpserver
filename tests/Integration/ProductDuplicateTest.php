<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration;

/**
 * Product 1 of the demo data: combinations, images and a specific price.
 */
final class ProductDuplicateTest extends IntegrationTestCase
{
    private const SOURCE = 1;

    public function testProductDuplicate_ThenRevert_CopiesTheProductAndLeavesNothingBehind(): void
    {
        $source = self::productRows(self::SOURCE);
        $result = self::tool('product_duplicate', ['id_product' => self::SOURCE, 'dry_run' => false]);
        $idCopy = (int) $result['id_product'];

        self::assertNotSame(self::SOURCE, $idCopy);
        $copy = self::productRows($idCopy);
        foreach (['product_attribute', 'image', 'specific_price', 'category_product', 'feature_product'] as $table) {
            self::assertSame($source[$table], $copy[$table], $table);
        }
        self::assertSame('0', self::one('SELECT active FROM ps_product_shop WHERE id_product = ? AND id_shop = 1', [$idCopy])['active']);
        self::assertSame(0, self::stock($idCopy), 'stock of the copy');
        self::assertSame(
            0,
            self::countRows(
                'ps_specific_price WHERE id_product = ? AND id_product_attribute <> 0'
                . ' AND id_product_attribute NOT IN (SELECT id_product_attribute FROM ps_product_attribute WHERE id_product = ?)',
                [$idCopy, $idCopy]
            ),
            'prices on combinations of the source'
        );

        $change = self::one('SELECT id_change_set FROM ps_mintymcpserver_change WHERE object_type = ? AND object_id = ?', ['Product', $idCopy]);
        self::tool('change_revert', ['change_id' => (int) $change['id_change_set'], 'dry_run' => false]);

        self::assertSame(array_fill_keys(self::PRODUCT_TABLES, 0), self::productRows($idCopy), 'rows of the copy after the undo');
        self::assertSame($source, self::productRows(self::SOURCE), 'rows of the source');
    }
}
