<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Combination;

/**
 * Reads of the combinations of a product (product_attribute and its tables), by SQL.
 *
 * product_attribute, product_attribute_combination and product_attribute_image are global;
 * product_attribute_shop holds the values of each shop (impacts, minimal quantity, default...).
 */
class CombinationRepository
{
    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * The product as the combination tools need it, null when it is not on the shop.
     *
     * @return array{id_product: int, product_type: string, is_virtual: bool, cache_is_pack: bool, id_shop_default: int, id_supplier: int, price: float, ecotax: float, name: string}|null
     */
    public function product(int $idProduct, int $idShop, int $idLang): ?array
    {
        $row = $this->db->getRow(
            'SELECT p.`id_product`, p.`product_type`, p.`is_virtual`, p.`cache_is_pack`, p.`id_shop_default`, p.`id_supplier`, ps.`price`, ps.`ecotax`, pl.`name`'
            . ' FROM `' . _DB_PREFIX_ . 'product` p'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON (ps.`id_product` = p.`id_product` AND ps.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON (pl.`id_product` = p.`id_product` AND pl.`id_shop` = ' . (int) $idShop . ' AND pl.`id_lang` = ' . (int) $idLang . ')'
            . ' WHERE p.`id_product` = ' . (int) $idProduct,
            false
        );
        if (!is_array($row) || [] === $row) {
            return null;
        }

        return [
            'id_product' => (int) $row['id_product'],
            'product_type' => (string) $row['product_type'],
            'is_virtual' => (bool) $row['is_virtual'],
            'cache_is_pack' => (bool) $row['cache_is_pack'],
            'id_shop_default' => (int) $row['id_shop_default'],
            'id_supplier' => (int) $row['id_supplier'],
            'price' => (float) $row['price'],
            'ecotax' => (float) $row['ecotax'],
            'name' => (string) ($row['name'] ?? ''),
        ];
    }

    public function isPack(int $idProduct): bool
    {
        return (bool) $this->db->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'pack` WHERE `id_product_pack` = ' . (int) $idProduct,
            false
        );
    }

    /**
     * Shops the product is on.
     *
     * @return list<int>
     */
    public function productShops(int $idProduct): array
    {
        return $this->ids(
            'SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'product_shop` WHERE `id_product` = ' . (int) $idProduct . ' ORDER BY `id_shop`',
            'id_shop'
        );
    }

    /**
     * Stock lines of the product itself (not of a combination) that hold a quantity, in any shop
     * or shop group: the back office sets them to 0 when the product gets combinations.
     *
     * @return list<array{id_shop: int, id_shop_group: int, quantity: int}>
     */
    public function productLevelStock(int $idProduct): array
    {
        $rows = $this->db->executeS(
            'SELECT `id_shop`, `id_shop_group`, `quantity` FROM `' . _DB_PREFIX_ . 'stock_available`'
            . ' WHERE `id_product` = ' . (int) $idProduct . ' AND `id_product_attribute` = 0 AND `quantity` <> 0'
        );

        return array_values(array_map(static fn (array $row): array => [
            'id_shop' => (int) $row['id_shop'],
            'id_shop_group' => (int) $row['id_shop_group'],
            'quantity' => (int) $row['quantity'],
        ], is_array($rows) ? $rows : []));
    }

    /**
     * Attribute values with their group, names and positions, and whether they (and their group)
     * are on the shop. Values that do not exist are left out.
     *
     * @param list<int> $idAttributes
     *
     * @return array<int, array{id_attribute: int, id_attribute_group: int, name: string, group_name: string, group_position: int, position: int, on_shop: bool}> by id
     */
    public function attributeValues(array $idAttributes, int $idShop, int $idLang): array
    {
        $ids = self::positiveIds($idAttributes);
        if ([] === $ids) {
            return [];
        }
        $rows = $this->db->executeS(
            'SELECT a.`id_attribute`, a.`id_attribute_group`, a.`position`, ag.`position` AS group_position, al.`name`, agl.`public_name` AS group_name,'
            . ' (ash.`id_attribute` IS NOT NULL AND ags.`id_attribute_group` IS NOT NULL) AS on_shop'
            . ' FROM `' . _DB_PREFIX_ . 'attribute` a'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'attribute_group` ag ON (ag.`id_attribute_group` = a.`id_attribute_group`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'attribute_lang` al ON (al.`id_attribute` = a.`id_attribute` AND al.`id_lang` = ' . (int) $idLang . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'attribute_group_lang` agl ON (agl.`id_attribute_group` = a.`id_attribute_group` AND agl.`id_lang` = ' . (int) $idLang . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'attribute_shop` ash ON (ash.`id_attribute` = a.`id_attribute` AND ash.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'attribute_group_shop` ags ON (ags.`id_attribute_group` = a.`id_attribute_group` AND ags.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE a.`id_attribute` IN (' . implode(',', $ids) . ')'
        );
        $values = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $values[(int) $row['id_attribute']] = [
                'id_attribute' => (int) $row['id_attribute'],
                'id_attribute_group' => (int) $row['id_attribute_group'],
                'name' => (string) ($row['name'] ?? ''),
                'group_name' => (string) ($row['group_name'] ?? ''),
                'group_position' => (int) $row['group_position'],
                'position' => (int) $row['position'],
                'on_shop' => (bool) $row['on_shop'],
            ];
        }

        return $values;
    }

    /**
     * Every combination of the product, in any shop, with its attribute values and its shops.
     *
     * @return array<int, array{attribute_ids: list<int>, shops: list<int>}> by combination id
     */
    public function existingCombinations(int $idProduct): array
    {
        $rows = $this->db->executeS(
            'SELECT pa.`id_product_attribute`, GROUP_CONCAT(DISTINCT pac.`id_attribute`) AS attribute_ids, GROUP_CONCAT(DISTINCT pas.`id_shop`) AS shops'
            . ' FROM `' . _DB_PREFIX_ . 'product_attribute` pa'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_attribute_combination` pac ON (pac.`id_product_attribute` = pa.`id_product_attribute`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_attribute_shop` pas ON (pas.`id_product_attribute` = pa.`id_product_attribute`)'
            . ' WHERE pa.`id_product` = ' . (int) $idProduct
            . ' GROUP BY pa.`id_product_attribute`'
        );
        $combinations = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $combinations[(int) $row['id_product_attribute']] = [
                'attribute_ids' => self::csvIds($row['attribute_ids'] ?? null),
                'shops' => self::csvIds($row['shops'] ?? null),
            ];
        }

        return $combinations;
    }

    /**
     * Attribute groups the combinations of the product use, in any shop.
     *
     * @return list<int>
     */
    public function combinationGroups(int $idProduct): array
    {
        $rows = $this->db->executeS(
            'SELECT DISTINCT a.`id_attribute_group` FROM `' . _DB_PREFIX_ . 'product_attribute` pa'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_attribute_combination` pac ON (pac.`id_product_attribute` = pa.`id_product_attribute`)'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'attribute` a ON (a.`id_attribute` = pac.`id_attribute`)'
            . ' WHERE pa.`id_product` = ' . (int) $idProduct
            . ' ORDER BY a.`id_attribute_group` ASC'
        );

        return array_map(static fn (array $row): int => (int) $row['id_attribute_group'], is_array($rows) ? array_values($rows) : []);
    }

    public function countOnShop(int $idProduct, int $idShop): int
    {
        return (int) $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'product_attribute` pa'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_attribute_shop` pas ON (pas.`id_product_attribute` = pa.`id_product_attribute` AND pas.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE pa.`id_product` = ' . (int) $idProduct,
            false
        );
    }

    /**
     * Combinations of the product on the shop, by id, with what the back office shows of them.
     *
     * @param list<int>|null $only these combinations only
     *
     * @return list<array<string, mixed>>
     */
    public function combinations(int $idProduct, int $idShop, int $idLang, int $limit, int $offset, ?array $only = null): array
    {
        if (null !== $only && [] === self::positiveIds($only)) {
            return [];
        }
        $rows = $this->db->executeS(
            'SELECT pa.`id_product_attribute`, pa.`reference`, pa.`ean13`, pa.`upc`, pa.`mpn`, pa.`isbn`, pa.`supplier_reference`,'
            . ' pas.`price`, pas.`weight`, pas.`wholesale_price`, pas.`unit_price_impact`, pas.`ecotax`, pas.`minimal_quantity`,'
            . ' pas.`low_stock_threshold`, pas.`low_stock_alert`, pas.`available_date`, pas.`default_on`,'
            . ' (SELECT GROUP_CONCAT(pas2.`id_shop`) FROM `' . _DB_PREFIX_ . 'product_attribute_shop` pas2 WHERE pas2.`id_product_attribute` = pa.`id_product_attribute`) AS shop_ids'
            . ' FROM `' . _DB_PREFIX_ . 'product_attribute` pa'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_attribute_shop` pas ON (pas.`id_product_attribute` = pa.`id_product_attribute` AND pas.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE pa.`id_product` = ' . (int) $idProduct
            . (null === $only ? '' : ' AND pa.`id_product_attribute` IN (' . implode(',', self::positiveIds($only)) . ')')
            . ' ORDER BY pa.`id_product_attribute` ASC'
            . ' LIMIT ' . max(0, $offset) . ', ' . max(1, $limit)
        );
        $rows = is_array($rows) ? array_values($rows) : [];
        if ([] === $rows) {
            return [];
        }
        $ids = array_map(static fn (array $row): int => (int) $row['id_product_attribute'], $rows);
        $attributes = $this->attributesOf($ids, $idLang);
        $images = $this->imagesOf($ids);
        $stock = $this->stockOf($idProduct, $ids, $idShop);
        $suppliers = $this->suppliersOf($idProduct, $ids, $idShop);

        $combinations = [];
        foreach ($rows as $row) {
            $id = (int) $row['id_product_attribute'];
            $combinations[] = [
                'id_product_attribute' => $id,
                'attributes' => $attributes[$id] ?? [],
                'reference' => (string) $row['reference'],
                'ean13' => (string) $row['ean13'],
                'upc' => (string) $row['upc'],
                'mpn' => (string) ($row['mpn'] ?? ''),
                'isbn' => (string) ($row['isbn'] ?? ''),
                'supplier_reference' => (string) ($row['supplier_reference'] ?? ''),
                'price_impact' => (float) $row['price'],
                'weight_impact' => (float) $row['weight'],
                'wholesale_price' => (float) $row['wholesale_price'],
                'unit_price_impact' => (float) $row['unit_price_impact'],
                'ecotax' => (float) $row['ecotax'],
                'minimal_quantity' => (int) $row['minimal_quantity'],
                'low_stock_threshold' => null === $row['low_stock_threshold'] ? null : (int) $row['low_stock_threshold'],
                'low_stock_alert' => (bool) $row['low_stock_alert'],
                'available_date' => self::date($row['available_date'] ?? null),
                'default' => (bool) $row['default_on'],
                'quantity' => $stock[$id] ?? 0,
                'image_ids' => $images[$id] ?? [],
                'shop_ids' => self::csvIds($row['shop_ids'] ?? null),
                'suppliers' => $suppliers[$id] ?? [],
            ];
        }

        return $combinations;
    }

    /**
     * The product a combination belongs to, 0 when it does not exist.
     */
    public function productOf(int $idCombination): int
    {
        return (int) $this->db->getValue(
            'SELECT `id_product` FROM `' . _DB_PREFIX_ . 'product_attribute` WHERE `id_product_attribute` = ' . (int) $idCombination,
            false
        );
    }

    /**
     * Shops a combination is on.
     *
     * @return list<int>
     */
    public function combinationShops(int $idCombination): array
    {
        return $this->ids(
            'SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'product_attribute_shop` WHERE `id_product_attribute` = ' . (int) $idCombination . ' ORDER BY `id_shop`',
            'id_shop'
        );
    }

    /**
     * Combinations of the product on the shop that hold every one of the values.
     *
     * @param list<int> $idAttributes
     *
     * @return list<int>
     */
    public function combinationsWithValues(int $idProduct, int $idShop, array $idAttributes): array
    {
        $ids = self::positiveIds($idAttributes);
        if ([] === $ids) {
            return [];
        }

        return $this->ids(
            'SELECT pa.`id_product_attribute` FROM `' . _DB_PREFIX_ . 'product_attribute` pa'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_attribute_shop` pas ON (pas.`id_product_attribute` = pa.`id_product_attribute` AND pas.`id_shop` = ' . (int) $idShop . ')'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_attribute_combination` pac ON (pac.`id_product_attribute` = pa.`id_product_attribute`)'
            . ' WHERE pa.`id_product` = ' . (int) $idProduct . ' AND pac.`id_attribute` IN (' . implode(',', $ids) . ')'
            . ' GROUP BY pa.`id_product_attribute` HAVING COUNT(DISTINCT pac.`id_attribute`) = ' . count($ids)
            . ' ORDER BY pa.`id_product_attribute`',
            'id_product_attribute'
        );
    }

    /**
     * Every combination of the product on the shop.
     *
     * @return list<int>
     */
    public function combinationIdsOnShop(int $idProduct, int $idShop): array
    {
        return $this->ids(
            'SELECT pa.`id_product_attribute` FROM `' . _DB_PREFIX_ . 'product_attribute` pa'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_attribute_shop` pas ON (pas.`id_product_attribute` = pa.`id_product_attribute` AND pas.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE pa.`id_product` = ' . (int) $idProduct . ' ORDER BY pa.`id_product_attribute`',
            'id_product_attribute'
        );
    }

    /**
     * Images of the product shown on the shop.
     *
     * @return list<int>
     */
    public function productImages(int $idProduct, int $idShop): array
    {
        return $this->ids(
            'SELECT i.`id_image` FROM `' . _DB_PREFIX_ . 'image` i'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'image_shop` ims ON (ims.`id_image` = i.`id_image` AND ims.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE i.`id_product` = ' . (int) $idProduct . ' ORDER BY i.`position`',
            'id_image'
        );
    }

    /**
     * The default combination of the product on the shop, 0 when none.
     */
    public function defaultCombination(int $idProduct, int $idShop): int
    {
        return (int) $this->db->getValue(
            'SELECT pas.`id_product_attribute` FROM `' . _DB_PREFIX_ . 'product_attribute_shop` pas'
            . ' WHERE pas.`id_product` = ' . (int) $idProduct . ' AND pas.`id_shop` = ' . (int) $idShop . ' AND pas.`default_on` = 1',
            false
        );
    }

    /**
     * Packs that hold these combinations: the core removes them from the packs on delete.
     *
     * @param list<int> $idCombinations
     *
     * @return list<array{id_product_pack: int, id_product_attribute: int, quantity: int}>
     */
    public function packsHolding(int $idProduct, array $idCombinations): array
    {
        $ids = self::positiveIds($idCombinations);
        if ([] === $ids) {
            return [];
        }
        $rows = $this->db->executeS(
            'SELECT `id_product_pack`, `id_product_attribute_item`, `quantity` FROM `' . _DB_PREFIX_ . 'pack`'
            . ' WHERE `id_product_item` = ' . (int) $idProduct . ' AND `id_product_attribute_item` IN (' . implode(',', $ids) . ')'
            . ' ORDER BY `id_product_pack` LIMIT 100'
        );

        return array_values(array_map(static fn (array $row): array => [
            'id_product_pack' => (int) $row['id_product_pack'],
            'id_product_attribute' => (int) $row['id_product_attribute_item'],
            'quantity' => (int) $row['quantity'],
        ], is_array($rows) ? $rows : []));
    }

    /**
     * Suppliers associated with the product (its product_supplier rows without combination), with
     * their name; the ones not on the shop are left out, as on the product page of that shop.
     *
     * @return array<int, string> name by supplier id, in id order
     */
    public function productSuppliers(int $idProduct, int $idShop): array
    {
        $rows = $this->db->executeS(
            'SELECT s.`id_supplier`, s.`name` FROM `' . _DB_PREFIX_ . 'product_supplier` ps'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'supplier` s ON (s.`id_supplier` = ps.`id_supplier`)'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'supplier_shop` ss ON (ss.`id_supplier` = s.`id_supplier` AND ss.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE ps.`id_product` = ' . (int) $idProduct . ' AND ps.`id_product_attribute` = 0'
            . ' ORDER BY s.`id_supplier`'
        );
        $suppliers = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $suppliers[(int) $row['id_supplier']] = (string) $row['name'];
        }

        return $suppliers;
    }

    /**
     * Whether the ecotax is enabled on the shop (International > Taxes, "Use ecotax").
     */
    public function ecotaxEnabled(int $idShop): bool
    {
        return (bool) \Configuration::get('PS_USE_ECOTAX', null, null, $idShop);
    }

    /**
     * Id of a currency of the shop (not deleted, enabled or not) from its ISO code, 0 when there is none.
     */
    public function currencyId(string $isoCode, int $idShop): int
    {
        return (int) \Currency::getIdByIsoCode(strtoupper($isoCode), $idShop);
    }

    /**
     * How many specific prices of these combinations a combination leaving a shop deletes (see
     * specificPricesOf()).
     *
     * @param list<int> $idCombinations
     */
    public function countSpecificPricesOf(int $idProduct, array $idCombinations): int
    {
        $ids = self::positiveIds($idCombinations);

        return [] === $ids ? 0 : (int) $this->db->getValue('SELECT COUNT(*) ' . self::deletedPrices($idProduct, $ids), false);
    }

    /**
     * Shops of the specific prices a combination leaving a shop deletes, 0 for a price of every shop.
     *
     * @param list<int> $idCombinations
     *
     * @return list<int>
     */
    public function specificPriceShopsOf(int $idProduct, array $idCombinations): array
    {
        $ids = self::positiveIds($idCombinations);
        if ([] === $ids) {
            return [];
        }
        $rows = $this->db->executeS('SELECT DISTINCT `id_shop` ' . self::deletedPrices($idProduct, $ids) . ' ORDER BY `id_shop`');

        return array_values(array_map(static fn (array $row): int => (int) $row['id_shop'], is_array($rows) ? $rows : []));
    }

    /**
     * The first $limit specific prices a combination leaving a shop deletes: Combination::delete()
     * deletes every one of the combination not attached to a cart, on every shop, not only the ones
     * of that shop. Those of a catalog price rule are listed with their rule.
     *
     * @param list<int> $idCombinations
     *
     * @return list<array{id_specific_price: int, id_product_attribute: int, id_shop: int, id_specific_price_rule: int}>
     */
    public function specificPricesOf(int $idProduct, array $idCombinations, int $limit = 100): array
    {
        $ids = self::positiveIds($idCombinations);
        if ([] === $ids) {
            return [];
        }
        $rows = $this->db->executeS(
            'SELECT `id_specific_price`, `id_product_attribute`, `id_shop`, `id_specific_price_rule` '
            . self::deletedPrices($idProduct, $ids)
            . ' ORDER BY `id_specific_price` LIMIT ' . max(1, $limit)
        );

        return array_values(array_map(static fn (array $row): array => [
            'id_specific_price' => (int) $row['id_specific_price'],
            'id_product_attribute' => (int) $row['id_product_attribute'],
            'id_shop' => (int) $row['id_shop'],
            'id_specific_price_rule' => (int) $row['id_specific_price_rule'],
        ], is_array($rows) ? $rows : []));
    }

    /**
     * FROM and WHERE of the specific prices Combination::delete() deletes: SpecificPrice::getByProductId()
     * with id_cart = 0, any shop, any rule.
     *
     * @param non-empty-list<int> $ids
     */
    private static function deletedPrices(int $idProduct, array $ids): string
    {
        return 'FROM `' . _DB_PREFIX_ . 'specific_price` WHERE `id_product` = ' . $idProduct
            . ' AND `id_product_attribute` IN (' . implode(',', $ids) . ') AND `id_cart` = 0';
    }

    /**
     * Attribute values of each combination, in the order of the groups.
     *
     * @param list<int> $ids
     *
     * @return array<int, list<array{id_attribute_group: int, group: string, id_attribute: int, value: string}>>
     */
    public function attributesOf(array $ids, int $idLang): array
    {
        $ids = self::positiveIds($ids);
        if ([] === $ids) {
            return [];
        }
        $rows = $this->db->executeS(
            'SELECT pac.`id_product_attribute`, a.`id_attribute`, a.`id_attribute_group`, al.`name`, agl.`public_name` AS group_name'
            . ' FROM `' . _DB_PREFIX_ . 'product_attribute_combination` pac'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'attribute` a ON (a.`id_attribute` = pac.`id_attribute`)'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'attribute_group` ag ON (ag.`id_attribute_group` = a.`id_attribute_group`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'attribute_lang` al ON (al.`id_attribute` = a.`id_attribute` AND al.`id_lang` = ' . (int) $idLang . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'attribute_group_lang` agl ON (agl.`id_attribute_group` = a.`id_attribute_group` AND agl.`id_lang` = ' . (int) $idLang . ')'
            . ' WHERE pac.`id_product_attribute` IN (' . implode(',', $ids) . ')'
            . ' ORDER BY ag.`position`, a.`position`'
        );
        $attributes = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $attributes[(int) $row['id_product_attribute']][] = [
                'id_attribute_group' => (int) $row['id_attribute_group'],
                'group' => (string) ($row['group_name'] ?? ''),
                'id_attribute' => (int) $row['id_attribute'],
                'value' => (string) ($row['name'] ?? ''),
            ];
        }

        return $attributes;
    }

    /**
     * Images linked to each combination (product_attribute_image, global).
     *
     * @param list<int> $ids
     *
     * @return array<int, list<int>>
     */
    public function imagesOf(array $ids): array
    {
        $ids = self::positiveIds($ids);
        if ([] === $ids) {
            return [];
        }
        $rows = $this->db->executeS(
            'SELECT pai.`id_product_attribute`, pai.`id_image` FROM `' . _DB_PREFIX_ . 'product_attribute_image` pai'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'image` i ON (i.`id_image` = pai.`id_image`)'
            . ' WHERE pai.`id_product_attribute` IN (' . implode(',', $ids) . ') AND pai.`id_image` > 0'
            . ' ORDER BY pai.`id_product_attribute`, i.`position`'
        );
        $images = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $images[(int) $row['id_product_attribute']][] = (int) $row['id_image'];
        }

        return $images;
    }

    /**
     * Supplier references of each combination (product_supplier, global), for the suppliers of the
     * product on the shop: one entry per supplier, empty when the combination has no row for it yet.
     *
     * @param list<int> $ids
     *
     * @return array<int, list<array{id_supplier: int, name: string, reference: string, price_tax_excl: float, currency: string}>>
     */
    private function suppliersOf(int $idProduct, array $ids, int $idShop): array
    {
        $suppliers = $this->productSuppliers($idProduct, $idShop);
        if ([] === $suppliers) {
            return [];
        }
        $rows = $this->db->executeS(
            'SELECT ps.`id_product_attribute`, ps.`id_supplier`, ps.`product_supplier_reference`, ps.`product_supplier_price_te`, c.`iso_code`'
            . ' FROM `' . _DB_PREFIX_ . 'product_supplier` ps'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'currency` c ON (c.`id_currency` = ps.`id_currency`)'
            . ' WHERE ps.`id_product` = ' . (int) $idProduct . ' AND ps.`id_product_attribute` IN (' . implode(',', $ids) . ')'
            . ' AND ps.`id_supplier` IN (' . implode(',', array_keys($suppliers)) . ')'
        );
        $found = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $found[(int) $row['id_product_attribute']][(int) $row['id_supplier']] = $row;
        }
        $bySupplier = [];
        foreach ($ids as $id) {
            foreach ($suppliers as $idSupplier => $name) {
                $row = $found[$id][$idSupplier] ?? null;
                $bySupplier[$id][] = [
                    'id_supplier' => $idSupplier,
                    'name' => $name,
                    'reference' => null === $row ? '' : (string) $row['product_supplier_reference'],
                    'price_tax_excl' => null === $row ? 0.0 : (float) $row['product_supplier_price_te'],
                    'currency' => null === $row ? '' : (string) ($row['iso_code'] ?? ''),
                ];
            }
        }

        return $bySupplier;
    }

    /**
     * Available quantity of each combination on the shop (or its group, when it shares its stock).
     *
     * @param list<int> $ids
     *
     * @return array<int, int>
     */
    private function stockOf(int $idProduct, array $ids, int $idShop): array
    {
        $rows = $this->db->executeS(
            'SELECT sa.`id_product_attribute`, sa.`quantity` FROM `' . _DB_PREFIX_ . 'stock_available` sa'
            . ' WHERE sa.`id_product` = ' . (int) $idProduct . ' AND sa.`id_product_attribute` IN (' . implode(',', $ids) . ')'
            . \StockAvailable::addSqlShopRestriction(null, $idShop, 'sa')
        );
        $stock = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $stock[(int) $row['id_product_attribute']] = (int) $row['quantity'];
        }

        return $stock;
    }

    /**
     * @return list<int>
     */
    private function ids(string $sql, string $column): array
    {
        $rows = $this->db->executeS($sql);

        return array_values(array_map(static fn (array $row): int => (int) $row[$column], is_array($rows) ? $rows : []));
    }

    /**
     * @param array<mixed> $ids
     *
     * @return list<int>
     */
    private static function positiveIds(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
    }

    /**
     * @return list<int>
     */
    private static function csvIds(mixed $csv): array
    {
        $ids = is_string($csv) && '' !== $csv ? self::positiveIds(explode(',', $csv)) : [];
        sort($ids);

        return $ids;
    }

    private static function date(mixed $value): ?string
    {
        $date = is_string($value) ? substr($value, 0, 10) : '';

        return '' === $date || '0000-00-00' === $date ? null : $date;
    }
}
