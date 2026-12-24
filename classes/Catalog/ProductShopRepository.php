<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

/**
 * What the shop tools of the catalog read to plan adding products to a shop or taking them off it.
 * Read on the master: a plan is followed at once by its writes.
 */
class ProductShopRepository
{
    public function __construct(private readonly ?\Db $db = null)
    {
    }

    /**
     * @return array{id_shop: int, name: string, id_shop_group: int, id_category: int, share_stock: bool}|null
     */
    public function shop(int $idShop): ?array
    {
        $row = $this->db()->getRow(
            'SELECT s.`id_shop`, s.`name`, s.`id_shop_group`, s.`id_category`, sg.`share_stock` FROM `' . _DB_PREFIX_ . 'shop` s'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'shop_group` sg ON (sg.`id_shop_group` = s.`id_shop_group`)'
            . ' WHERE s.`id_shop` = ' . $idShop . ' AND s.`deleted` = 0',
            false
        );
        if (!is_array($row) || [] === $row) {
            return null;
        }

        return [
            'id_shop' => (int) $row['id_shop'],
            'name' => (string) $row['name'],
            'id_shop_group' => (int) $row['id_shop_group'],
            'id_category' => (int) $row['id_category'],
            'share_stock' => (bool) $row['share_stock'],
        ];
    }

    /**
     * Every shop of the installation, to name them in an error.
     *
     * @return list<array{id_shop: int, name: string}>
     */
    public function shops(): array
    {
        return array_map(
            static fn (array $row): array => ['id_shop' => (int) $row['id_shop'], 'name' => (string) $row['name']],
            $this->rows('SELECT `id_shop`, `name` FROM `' . _DB_PREFIX_ . 'shop` WHERE `deleted` = 0 ORDER BY `id_shop`', [1])
        );
    }

    /**
     * @param list<int> $productIds
     *
     * @return array<int, list<int>> shops of each product, in id order
     */
    public function shopsOf(array $productIds): array
    {
        $shops = [];
        foreach ($this->rows('SELECT `id_product`, `id_shop` FROM `' . _DB_PREFIX_ . 'product_shop` WHERE `id_product` IN (' . self::in($productIds) . ') ORDER BY `id_product`, `id_shop`', $productIds) as $row) {
            $shops[(int) $row['id_product']][] = (int) $row['id_shop'];
        }

        return $shops;
    }

    /**
     * @param list<int> $productIds
     *
     * @return array<int, int> id_shop_default by product
     */
    public function defaultShops(array $productIds): array
    {
        return $this->pairs('SELECT `id_product`, `id_shop_default` AS value FROM `' . _DB_PREFIX_ . 'product` WHERE `id_product` IN (' . self::in($productIds) . ')', $productIds);
    }

    /**
     * Main category of each product on the shop.
     *
     * @param list<int> $productIds
     *
     * @return array<int, int>
     */
    public function mainCategories(int $idShop, array $productIds): array
    {
        return $this->pairs(
            'SELECT `id_product`, `id_category_default` AS value FROM `' . _DB_PREFIX_ . 'product_shop` WHERE `id_shop` = ' . $idShop . ' AND `id_product` IN (' . self::in($productIds) . ')',
            $productIds
        );
    }

    /**
     * Categories of each product that the shop has (category_shop): the only ones it shows the product in.
     *
     * @param list<int> $productIds
     *
     * @return array<int, list<int>> in id order
     */
    public function categoriesOnShop(int $idShop, array $productIds): array
    {
        $categories = [];
        foreach ($this->rows(
            'SELECT cp.`id_product`, cp.`id_category` FROM `' . _DB_PREFIX_ . 'category_product` cp'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'category_shop` cs ON (cs.`id_category` = cp.`id_category` AND cs.`id_shop` = ' . $idShop . ')'
            . ' WHERE cp.`id_product` IN (' . self::in($productIds) . ') ORDER BY cp.`id_product`, cp.`id_category`',
            $productIds
        ) as $row) {
            $categories[(int) $row['id_product']][] = (int) $row['id_category'];
        }

        return $categories;
    }

    /**
     * Products enabled on the shop.
     *
     * @param list<int> $productIds
     *
     * @return list<int>
     */
    public function activeOn(int $idShop, array $productIds): array
    {
        return array_keys(array_filter($this->pairs(
            'SELECT `id_product`, `active` AS value FROM `' . _DB_PREFIX_ . 'product_shop` WHERE `id_shop` = ' . $idShop . ' AND `id_product` IN (' . self::in($productIds) . ')',
            $productIds
        )));
    }

    /**
     * Quantity of the product's own stock line the shop sells from (its group's when the group shares its
     * stock), for the products that have one.
     *
     * @param list<int> $productIds
     *
     * @return array<int, int>
     */
    public function stockOnShop(int $idShop, array $productIds): array
    {
        return $this->pairs(
            'SELECT `id_product`, `quantity` AS value FROM `' . _DB_PREFIX_ . 'stock_available`'
            . ' WHERE `id_product_attribute` = 0 AND `id_product` IN (' . self::in($productIds) . ')' . \StockAvailable::addSqlShopRestriction(null, $idShop),
            $productIds
        );
    }

    /**
     * Shops of the same group as this one when the group shares its stock ([] otherwise), this one included.
     *
     * @return list<int>
     */
    public function stockSharingShops(int $idShop): array
    {
        $shop = $this->shop($idShop);
        if (null === $shop || !$shop['share_stock']) {
            return [];
        }

        return array_map(
            static fn (array $row): int => (int) $row['id_shop'],
            $this->rows('SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'shop` WHERE `id_shop_group` = ' . $shop['id_shop_group'] . ' AND `deleted` = 0 ORDER BY `id_shop`', [1])
        );
    }

    /**
     * Shops that have the category (category_shop).
     *
     * @return list<int>
     */
    public function shopsWithCategory(int $idCategory): array
    {
        return array_map(
            static fn (array $row): int => (int) $row['id_shop'],
            $this->rows('SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'category_shop` WHERE `id_category` = ' . $idCategory . ' ORDER BY `id_shop`', [1])
        );
    }

    /**
     * Number of specific prices set for this shop only on the products.
     *
     * @param list<int> $productIds
     */
    public function shopSpecificPrices(int $idShop, array $productIds): int
    {
        if ([] === $productIds) {
            return 0;
        }

        return (int) $this->db()->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'specific_price` WHERE `id_shop` = ' . $idShop . ' AND `id_product` IN (' . self::in($productIds) . ')',
            false
        );
    }

    /**
     * Products whose stock the legacy advanced stock management handles on the shop: Product::delete() of
     * PrestaShop 8 then deletes their warehouse stock on every shop, even to take them off one shop only.
     *
     * @param list<int> $productIds
     *
     * @return list<int>
     */
    public function advancedStockManaged(int $idShop, array $productIds): array
    {
        if ([] === $productIds || !\Configuration::get('PS_ADVANCED_STOCK_MANAGEMENT')) {
            return [];
        }

        return array_keys(array_filter($this->pairs(
            'SELECT `id_product`, `advanced_stock_management` AS value FROM `' . _DB_PREFIX_ . 'product_shop` WHERE `id_shop` = ' . $idShop . ' AND `id_product` IN (' . self::in($productIds) . ')',
            $productIds
        )));
    }

    /**
     * @param list<int> $productIds
     *
     * @return array<int, int>
     */
    private function pairs(string $sql, array $productIds): array
    {
        $values = [];
        foreach ($this->rows($sql, $productIds) as $row) {
            $values[(int) $row['id_product']] = (int) $row['value'];
        }

        return $values;
    }

    /**
     * @param list<int> $productIds an empty list means nothing to read
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }
        $rows = $this->db()->executeS($sql, true, false);

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * @param list<int> $ids
     */
    private static function in(array $ids): string
    {
        return [] === $ids ? '0' : implode(',', array_map('intval', $ids));
    }

    private function db(): \Db
    {
        return $this->db ?? \Db::getInstance();
    }
}
