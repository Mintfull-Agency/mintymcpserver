<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Mintfull\MintyMcpServer\CatalogStructure\SqlReader;

/**
 * Reads behind product_duplicate: the source product on the shop of the token, what the core
 * duplication copies from it, and the identifiers (reference, barcodes, MPN) the copy will share.
 *
 * Read only: the copy itself is written by the core (ProductDuplicationGateway).
 */
class ProductDuplicationRepository extends SqlReader
{
    /** What the duplication copies, in the order of the answer. */
    public const CONTENTS = [
        'combinations', 'images', 'specific_prices', 'features', 'attachments', 'categories', 'accessories',
        'tags', 'customization_fields', 'carriers', 'suppliers', 'pack_items', 'virtual_files',
    ];

    /** Identifiers that are not unique in PrestaShop: a copy keeps them, so they exist twice. */
    public const IDENTIFIERS = ['reference', 'ean13', 'upc', 'isbn', 'mpn'];

    /**
     * The product on this shop, or null when it is not on it.
     *
     * @return array{id_product: int, reference: string, ean13: string, upc: string, isbn: string, mpn: string, product_type: string, active: bool, visibility: string}|null
     */
    public function source(int $idProduct, int $idShop): ?array
    {
        $row = $this->row(
            'SELECT p.`id_product`, p.`reference`, p.`ean13`, p.`upc`, p.`isbn`, p.`mpn`, p.`product_type`, ps.`active`, ps.`visibility`'
            . ' FROM ' . self::table('product') . ' p'
            . ' INNER JOIN ' . self::table('product_shop') . ' ps ON ps.`id_product` = p.`id_product` AND ps.`id_shop` = ' . $idShop
            . ' WHERE p.`id_product` = ' . $idProduct
        );
        if (null === $row) {
            return null;
        }

        return [
            'id_product' => (int) $row['id_product'],
            'reference' => (string) $row['reference'],
            'ean13' => (string) $row['ean13'],
            'upc' => (string) $row['upc'],
            'isbn' => (string) $row['isbn'],
            'mpn' => (string) $row['mpn'],
            'product_type' => (string) $row['product_type'],
            'active' => (bool) $row['active'],
            'visibility' => (string) $row['visibility'],
        ];
    }

    /**
     * Name and friendly URL of the product on this shop, by language.
     *
     * @return array<int, array{name: string, link_rewrite: string}>
     */
    public function texts(int $idProduct, int $idShop): array
    {
        $texts = [];
        foreach ($this->rows(
            'SELECT `id_lang`, `name`, `link_rewrite` FROM ' . self::table('product_lang')
            . ' WHERE `id_product` = ' . $idProduct . ' AND `id_shop` = ' . $idShop . ' ORDER BY `id_lang`'
        ) as $row) {
            $texts[(int) $row['id_lang']] = ['name' => (string) $row['name'], 'link_rewrite' => (string) $row['link_rewrite']];
        }

        return $texts;
    }

    /**
     * What the core duplication copies from the product, counted as its helpers read it: the
     * combinations and images of this shop (the copy only gets those: ProductDuplicationGateway
     * drops the clones of images other shops show), the specific prices of this shop or of every
     * shop (those of a combination this shop does not have are dropped too), every feature, attachment... of the product.
     *
     * @return array<string, int> keyed as self::CONTENTS
     */
    public function contents(int $idProduct, int $idShop): array
    {
        $id = (string) $idProduct;
        $row = $this->row(
            'SELECT'
            . ' (SELECT COUNT(*) FROM ' . self::table('product_attribute') . ' pa INNER JOIN ' . self::table('product_attribute_shop') . ' pas'
            . ' ON pas.`id_product_attribute` = pa.`id_product_attribute` AND pas.`id_shop` = ' . $idShop . ' WHERE pa.`id_product` = ' . $id . ') AS combinations,'
            . ' (SELECT COUNT(*) FROM ' . self::table('image_shop') . ' WHERE `id_product` = ' . $id . ' AND `id_shop` = ' . $idShop . ') AS images,'
            . ' (SELECT COUNT(*) FROM ' . self::table('specific_price') . ' WHERE `id_product` = ' . $id . ' AND `id_cart` = 0 AND `id_shop` IN (0, ' . $idShop . ')'
            . ' AND (`id_product_attribute` = 0 OR `id_product_attribute` IN (SELECT `id_product_attribute` FROM ' . self::table('product_attribute_shop') . ' WHERE `id_shop` = ' . $idShop . '))) AS specific_prices,'
            . ' (SELECT COUNT(*) FROM ' . self::table('feature_product') . ' WHERE `id_product` = ' . $id . ') AS features,'
            . ' (SELECT COUNT(*) FROM ' . self::table('product_attachment') . ' WHERE `id_product` = ' . $id . ') AS attachments,'
            . ' (SELECT COUNT(*) FROM ' . self::table('category_product') . ' WHERE `id_product` = ' . $id . ') AS categories,'
            . ' (SELECT COUNT(*) FROM ' . self::table('accessory') . ' WHERE `id_product_1` = ' . $id . ') AS accessories,'
            . ' (SELECT COUNT(*) FROM ' . self::table('product_tag') . ' WHERE `id_product` = ' . $id . ') AS tags,'
            . ' (SELECT COUNT(*) FROM ' . self::table('customization_field') . ' WHERE `id_product` = ' . $id . ' AND `is_deleted` = 0) AS customization_fields,'
            . ' (SELECT COUNT(*) FROM ' . self::table('product_carrier') . ' WHERE `id_product` = ' . $id . ' AND `id_shop` = ' . $idShop . ') AS carriers,'
            . ' (SELECT COUNT(DISTINCT `id_supplier`) FROM ' . self::table('product_supplier') . ' WHERE `id_product` = ' . $id . ') AS suppliers,'
            . ' (SELECT COUNT(*) FROM ' . self::table('pack') . ' WHERE `id_product_pack` = ' . $id . ') AS pack_items,'
            . ' (SELECT COUNT(*) FROM ' . self::table('product_download') . ' WHERE `id_product` = ' . $id . ') AS virtual_files'
        ) ?? [];

        $contents = [];
        foreach (self::CONTENTS as $key) {
            $contents[$key] = (int) ($row[$key] ?? 0);
        }

        return $contents;
    }

    /**
     * Every image of the product, whatever its shops: Image::duplicateProductImages() copies them all before
     * the clones of images other shops show are deleted, so the time and the history of the call count them all.
     */
    public function allImageCount(int $idProduct): int
    {
        return $this->count('SELECT COUNT(*) FROM ' . self::table('image') . ' WHERE `id_product` = ' . $idProduct);
    }

    /**
     * Every specific price of the product, whatever its shop: Product::duplicateSpecificPrices() copies them all
     * before those of other shops are deleted, so the history of the call records them all.
     */
    public function allSpecificPriceCount(int $idProduct): int
    {
        return $this->count('SELECT COUNT(*) FROM ' . self::table('specific_price') . ' WHERE `id_product` = ' . $idProduct . ' AND `id_cart` = 0');
    }

    /**
     * Identifiers the combinations of this shop hold, all of them (combinationIdentifiers() is a sample).
     */
    public function combinationIdentifierCount(int $idProduct, int $idShop): int
    {
        $filled = implode(' + ', array_map(static fn (string $column): string => '(pa.`' . $column . '` <> \'\')', self::IDENTIFIERS));

        return $this->count(
            'SELECT COALESCE(SUM(' . $filled . '), 0) FROM ' . self::table('product_attribute') . ' pa'
            . ' INNER JOIN ' . self::table('product_attribute_shop') . ' pas ON pas.`id_product_attribute` = pa.`id_product_attribute` AND pas.`id_shop` = ' . $idShop
            . ' WHERE pa.`id_product` = ' . $idProduct
        );
    }

    /**
     * Combinations of this shop that hold an identifier, the ones the copy gets too.
     *
     * @return list<array{id_product_attribute: int, reference: string, ean13: string, upc: string, isbn: string, mpn: string}>
     */
    public function combinationIdentifiers(int $idProduct, int $idShop, int $limit): array
    {
        $filled = implode(' OR ', array_map(static fn (string $column): string => 'pa.`' . $column . '` <> \'\'', self::IDENTIFIERS));

        return array_map(static fn (array $row): array => [
            'id_product_attribute' => (int) $row['id_product_attribute'],
            'reference' => (string) $row['reference'],
            'ean13' => (string) $row['ean13'],
            'upc' => (string) $row['upc'],
            'isbn' => (string) $row['isbn'],
            'mpn' => (string) $row['mpn'],
        ], $this->rows(
            'SELECT pa.`id_product_attribute`, pa.`reference`, pa.`ean13`, pa.`upc`, pa.`isbn`, pa.`mpn`'
            . ' FROM ' . self::table('product_attribute') . ' pa'
            . ' INNER JOIN ' . self::table('product_attribute_shop') . ' pas ON pas.`id_product_attribute` = pa.`id_product_attribute` AND pas.`id_shop` = ' . $idShop
            . ' WHERE pa.`id_product` = ' . $idProduct . ' AND (' . $filled . ')'
            . ' ORDER BY pa.`id_product_attribute` LIMIT ' . max(1, $limit)
        ));
    }
}
