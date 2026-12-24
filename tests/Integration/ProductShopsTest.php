<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;

/**
 * A product of the first shop taken off the second shop, added back from the first one, then the add
 * undone, then a removal undone, through the token of the second shop: the first shop, its search and
 * stock included, never changes.
 */
#[Group('multistore')]
final class ProductShopsTest extends MultistoreTestCase
{
    /** A product of the demo catalogue with combinations and images. */
    private const PRODUCT = 1;

    public function testRemoveAddAndUndo_SecondShopOnly_FirstShopAndItsSearchKept(): void
    {
        $shop2 = self::shop('second')['id_shop'];
        $client = self::clientOf('second');
        $args = ['filter' => ['product_ids' => [self::PRODUCT]]];
        $add = $args + ['source_shop_id' => 1];
        if (!self::onShop($shop2)) {
            self::tool('catalog_add_products_to_shop', $add + ['dry_run' => false], $client);
        }
        $shop1 = self::shopRow(1);
        $stock1 = self::stock(self::PRODUCT, 1);

        self::assertSame(1, self::tool('catalog_remove_products_from_shop', $args, $client)['would_remove']);
        self::tool('catalog_remove_products_from_shop', $args + ['dry_run' => false], $client);

        self::assertFalse(self::onShop($shop2), 'on the second shop after the removal');
        self::assertSame(0, self::shopRows('ps_product_attribute_shop', $shop2), 'combinations on the second shop');
        self::assertSame(0, self::shopRows('ps_image_shop', $shop2), 'images on the second shop');
        self::assertSame(0, self::words($shop2), 'search of the second shop');
        self::assertSame($shop1, self::shopRow(1), 'first shop after the removal');

        self::assertSame(1, self::tool('catalog_add_products_to_shop', $add, $client)['would_add']);
        $added = self::tool('catalog_add_products_to_shop', $add + ['dry_run' => false], $client);

        self::assertSame([self::PRODUCT], $added['added_product_ids']);
        self::assertSame($shop1, self::shopRow($shop2), 'values copied from the first shop');
        self::assertSame(self::shopRows('ps_product_attribute_shop', 1), self::shopRows('ps_product_attribute_shop', $shop2), 'combinations');
        self::assertSame(self::shopRows('ps_image_shop', 1), self::shopRows('ps_image_shop', $shop2), 'images');
        self::assertSame(1, self::countRows('ps_image_shop WHERE id_product = ? AND id_shop = ? AND cover = 1', [self::PRODUCT, $shop2]), 'cover');
        self::assertSame(self::stock(self::PRODUCT, 1), self::stock(self::PRODUCT, $shop2), 'stock copied');
        self::assertGreaterThan(0, self::words($shop2), 'search of the second shop after the add');
        $words1 = self::words(1);
        self::assertGreaterThan(0, $words1, 'search of the first shop after the add');
        self::assertSame($shop1, self::shopRow(1), 'first shop after the add');

        $change = self::one('SELECT MAX(id_change_set) AS id FROM ps_mintymcpserver_change WHERE object_type = ? AND object_id = ?', ['Product', self::PRODUCT]);
        self::tool('change_revert', ['change_id' => (int) $change['id'], 'dry_run' => false], $client);

        self::assertFalse(self::onShop($shop2), 'on the second shop after the undo');
        self::assertSame(0, self::words($shop2), 'search of the second shop after the undo');
        self::assertSame($words1, self::words(1), 'search of the first shop after the undo');
        self::assertSame($shop1, self::shopRow(1), 'first shop after the undo');

        // The removal undone: back on the second shop, without the stock the removal did not keep.
        self::tool('catalog_add_products_to_shop', $add + ['dry_run' => false], $client);
        self::tool('catalog_remove_products_from_shop', $args + ['dry_run' => false], $client);
        $removal = self::one('SELECT MAX(id_change_set) AS id FROM ps_mintymcpserver_change WHERE object_type = ? AND object_id = ?', ['Product', self::PRODUCT]);
        self::tool('change_revert', ['change_id' => (int) $removal['id'], 'dry_run' => false], $client);

        self::assertTrue(self::onShop($shop2), 'on the second shop after the undo of the removal');
        self::assertSame(self::shopRows('ps_product_attribute_shop', 1), self::shopRows('ps_product_attribute_shop', $shop2), 'combinations after the undo of the removal');
        self::assertSame(0, self::countRows('ps_stock_available WHERE id_product = ? AND id_shop = ? AND quantity <> 0', [self::PRODUCT, $shop2]), 'stock of the second shop after the undo of the removal');
        self::assertGreaterThan(0, self::words($shop2), 'search of the second shop after the undo of the removal');
        self::assertSame($words1, self::words(1), 'search of the first shop after the undo of the removal');
        self::assertSame($shop1, self::shopRow(1), 'first shop after the undo of the removal');
        self::assertSame($stock1, self::stock(self::PRODUCT, 1), 'stock of the first shop');
    }

    public function testRemove_DefaultShop_IsLeftOnIt(): void
    {
        // On the second shop too: on its default shop only, it would be left out as on no other shop.
        if (!self::onShop(self::shop('second')['id_shop'])) {
            self::tool('catalog_add_products_to_shop', ['filter' => ['product_ids' => [self::PRODUCT]], 'source_shop_id' => 1, 'dry_run' => false], self::clientOf('second'));
        }
        $result = self::tool('catalog_remove_products_from_shop', ['filter' => ['product_ids' => [self::PRODUCT]]]);

        self::assertSame(0, $result['would_remove']);
        self::assertSame(['default_shop' => [self::PRODUCT]], $result['skipped']);
    }

    private static function onShop(int $idShop): bool
    {
        return 1 === self::shopRows('ps_product_shop', $idShop);
    }

    private static function shopRows(string $table, int $idShop): int
    {
        return self::countRows($table . ' WHERE id_product = ? AND id_shop = ?', [self::PRODUCT, $idShop]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function shopRow(int $idShop): array
    {
        return self::one(
            'SELECT price, wholesale_price, active, visibility, id_category_default, cache_default_attribute FROM ps_product_shop WHERE id_product = ? AND id_shop = ?',
            [self::PRODUCT, $idShop]
        );
    }

    /**
     * Words of the shop's search that lead to the product.
     */
    private static function words(int $idShop): int
    {
        return self::countRows(
            'ps_search_index si INNER JOIN ps_search_word sw ON (sw.id_word = si.id_word) WHERE si.id_product = ? AND sw.id_shop = ?',
            [self::PRODUCT, $idShop]
        );
    }
}
