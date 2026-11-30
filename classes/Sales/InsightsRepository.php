<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Sales;

use Mintfull\MintyMcpServer\Repository\OrderScope;

/**
 * Sales and catalog insights of the shop of the token: shop searches (statssearch), product page views
 * (statsdata), products that do not sell, and the figures of Catalog > Categories.
 * "Sold" means bought by a valid order (status flagged as validated), as in the other statistics.
 */
class InsightsRepository
{
    // Product::STATE_SAVED.
    private const STATE_SAVED = 1;

    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * Terms typed in the shop search box, grouped as Stats > Shop search groups them.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function searchTerms(string $from, string $to, int $idShop, int $minWordLength, int $minSearches, bool $noResultsOnly, int $limit, int $offset): array
    {
        $grouped = 'SELECT ss.`keywords`, COUNT(*) AS searches, MAX(ss.`results`) AS results, MAX(ss.`date_add`) AS last_searched'
            . ' FROM `' . _DB_PREFIX_ . 'statssearch` ss'
            . ' WHERE ss.`id_shop` = ' . (int) $idShop
            . ' AND ss.`date_add` BETWEEN \'' . pSQL($from) . '\' AND \'' . pSQL($to) . '\''
            . ' AND CHAR_LENGTH(TRIM(ss.`keywords`)) >= ' . (int) $minWordLength
            . ' GROUP BY ss.`keywords`'
            . ' HAVING searches >= ' . (int) $minSearches
            . ($noResultsOnly ? ' AND results = 0' : '');

        $rows = $this->db->executeS($grouped . ' ORDER BY searches DESC, keywords ASC LIMIT ' . (int) $offset . ', ' . (int) $limit);

        return [
            'rows' => is_array($rows) ? array_values($rows) : [],
            'total' => (int) $this->db->getValue('SELECT COUNT(*) FROM (' . $grouped . ') t'),
        ];
    }

    /**
     * Whether any page view was ever saved for this shop (statsdata may have run before).
     */
    public function hasPageViews(int $idShop): bool
    {
        return (bool) $this->db->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'page_viewed` WHERE `id_shop` = ' . (int) $idShop
        );
    }

    /**
     * Products of the shop with their product page views and their sales in the period, most viewed first.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function viewedProducts(string $from, string $to, int $idShop, int $idLang, int $minViews, bool $includeSold, ?int $idCategory, int $limit, int $offset): array
    {
        $views = 'SELECT pg.`id_object` AS id_product, SUM(pv.`counter`) AS page_views'
            . ' FROM `' . _DB_PREFIX_ . 'page_viewed` pv'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'date_range` dr ON (dr.`id_date_range` = pv.`id_date_range`)'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'page` pg ON (pg.`id_page` = pv.`id_page`)'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'page_type` pt ON (pt.`id_page_type` = pg.`id_page_type` AND pt.`name` = \'product\')'
            . ' WHERE pv.`id_shop` = ' . (int) $idShop
            . ' AND dr.`time_start` >= \'' . pSQL($from) . '\' AND dr.`time_end` <= \'' . pSQL($to) . '\''
            . ' GROUP BY pg.`id_object`';

        $joins = ' FROM `' . _DB_PREFIX_ . 'product_shop` ps'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product` p ON (p.`id_product` = ps.`id_product` AND p.`state` = ' . self::STATE_SAVED . ')'
            . ' INNER JOIN (' . $views . ') v ON (v.`id_product` = ps.`id_product`)'
            . ' LEFT JOIN (' . $this->salesByProduct($from, $to, $idShop) . ') s ON (s.`product_id` = ps.`id_product`)';
        $where = ' WHERE ps.`id_shop` = ' . (int) $idShop
            . ' AND v.`page_views` >= ' . (int) $minViews
            . ($includeSold ? '' : ' AND COALESCE(s.`quantity_sold`, 0) = 0')
            . $this->inCategory($idCategory);

        $rows = $this->db->executeS(
            'SELECT ps.`id_product`, p.`reference`, pl.`name`, ps.`active`, v.`page_views`,'
            . ' COALESCE(s.`quantity_sold`, 0) AS quantity_sold, COALESCE(s.`revenue_tax_excl`, 0) AS revenue_tax_excl,'
            . ' COALESCE(sa.`quantity`, 0) AS quantity'
            . $joins . $this->nameAndStock($idShop, $idLang) . $where
            . ' ORDER BY v.`page_views` DESC, quantity_sold ASC, ps.`id_product` ASC'
            . ' LIMIT ' . (int) $offset . ', ' . (int) $limit
        );

        return [
            'rows' => is_array($rows) ? array_values($rows) : [],
            'total' => (int) $this->db->getValue('SELECT COUNT(*)' . $joins . $where),
        ];
    }

    /**
     * Active products bought by no valid order in the period (or ever when no period is given),
     * with the stock they hold, the most costly stock first.
     *
     * @return array{rows: list<array<string, mixed>>, total: int, stock_value: float}
     */
    public function unsoldProducts(?string $from, ?string $to, int $idShop, int $idLang, int $minQuantity, ?int $idCategory, int $limit, int $offset): array
    {
        $period = null === $from || null === $to
            ? ''
            : ' AND o.`date_add` BETWEEN \'' . pSQL($from) . '\' AND \'' . pSQL($to) . '\'';

        $joins = ' FROM `' . _DB_PREFIX_ . 'product_shop` ps'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product` p ON (p.`id_product` = ps.`id_product` AND p.`state` = ' . self::STATE_SAVED . ')'
            . $this->nameAndStock($idShop, $idLang);
        $where = ' WHERE ps.`id_shop` = ' . (int) $idShop . ' AND ps.`active` = 1'
            // A product added during the period had less time to sell: it is left out.
            . (null === $from ? '' : ' AND ps.`date_add` < \'' . pSQL($from) . '\'')
            . ' AND COALESCE(sa.`quantity`, 0) >= ' . (int) $minQuantity
            . ' AND NOT EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'order_detail` od'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON (o.`id_order` = od.`id_order`)'
            . ' WHERE od.`product_id` = ps.`id_product` AND o.`valid` = 1' . $period . OrderScope::restriction($idShop, 'o') . ')'
            . $this->inCategory($idCategory);

        $stockValue = 'CASE WHEN ps.`wholesale_price` > 0 THEN GREATEST(COALESCE(sa.`quantity`, 0), 0) * ps.`wholesale_price` ELSE NULL END';

        $rows = $this->db->executeS(
            'SELECT ps.`id_product`, p.`reference`, pl.`name`, COALESCE(sa.`quantity`, 0) AS quantity, ps.`price`, ps.`wholesale_price`,'
            . ' ' . $stockValue . ' AS stock_value, ps.`date_add`,'
            . ' (SELECT MAX(o.`date_add`) FROM `' . _DB_PREFIX_ . 'order_detail` od'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON (o.`id_order` = od.`id_order`)'
            . ' WHERE od.`product_id` = ps.`id_product` AND o.`valid` = 1' . OrderScope::restriction($idShop, 'o') . ') AS last_sold'
            . $joins . $where
            . ' ORDER BY stock_value IS NULL ASC, stock_value DESC, quantity DESC, ps.`id_product` ASC'
            . ' LIMIT ' . (int) $offset . ', ' . (int) $limit
        );

        $totals = $this->db->getRow('SELECT COUNT(*) AS total, COALESCE(SUM(' . $stockValue . '), 0) AS stock_value' . $joins . $where);

        return [
            'rows' => is_array($rows) ? array_values($rows) : [],
            'total' => (int) (is_array($totals) ? $totals['total'] : 0),
            'stock_value' => (float) (is_array($totals) ? $totals['stock_value'] : 0),
        ];
    }

    /**
     * Counts behind the Catalog > Categories figures, for the categories of this shop (the root left out).
     *
     * @return array{categories: int, disabled: int, empty: int, without_description: int, product_links: int}
     */
    public function categoryCounts(int $idShop, int $idLang): array
    {
        $row = $this->db->getRow(
            'SELECT COUNT(*) AS categories, SUM(c.`active` = 0) AS disabled,'
            . ' SUM(' . $this->isEmpty($idShop) . ') AS empty,'
            . ' SUM(' . self::hasNoDescription() . ') AS without_description'
            . $this->categoriesOf($idShop, $idLang)
        );

        $links = (int) $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'category_product` cp'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'category_shop` cs ON (cs.`id_category` = cp.`id_category` AND cs.`id_shop` = ' . (int) $idShop . ')'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'category` c ON (c.`id_category` = cp.`id_category` AND c.`id_parent` > 0)'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON (ps.`id_product` = cp.`id_product` AND ps.`id_shop` = ' . (int) $idShop . ')'
        );

        $row = is_array($row) ? $row : [];

        return [
            'categories' => (int) ($row['categories'] ?? 0),
            'disabled' => (int) ($row['disabled'] ?? 0),
            'empty' => (int) ($row['empty'] ?? 0),
            'without_description' => (int) ($row['without_description'] ?? 0),
            'product_links' => $links,
        ];
    }

    /**
     * Some categories of this shop that hold no product of the shop, or that have no description.
     *
     * @param 'empty'|'without_description' $kind
     *
     * @return list<array<string, mixed>>
     */
    public function categorySample(string $kind, int $idShop, int $idLang, int $limit): array
    {
        $condition = 'empty' === $kind ? $this->isEmpty($idShop) : self::hasNoDescription();
        $rows = $this->db->executeS(
            'SELECT c.`id_category`, cl.`name`, c.`active`'
            . $this->categoriesOf($idShop, $idLang)
            . ' AND ' . $condition
            . ' ORDER BY c.`level_depth` ASC, c.`id_category` ASC LIMIT ' . (int) $limit
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * The categories holding the most products of this shop.
     *
     * @return list<array<string, mixed>>
     */
    public function largestCategories(int $idShop, int $idLang, int $limit): array
    {
        $rows = $this->db->executeS(
            'SELECT c.`id_category`, cl.`name`, COUNT(ps.`id_product`) AS products'
            . $this->categoriesOf(
                $idShop,
                $idLang,
                ' INNER JOIN `' . _DB_PREFIX_ . 'category_product` cpl ON (cpl.`id_category` = c.`id_category`)'
                . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON (ps.`id_product` = cpl.`id_product` AND ps.`id_shop` = ' . (int) $idShop . ')'
            )
            . ' GROUP BY c.`id_category`, cl.`name`'
            . ' ORDER BY products DESC, c.`id_category` ASC LIMIT ' . (int) $limit
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    private function categoriesOf(int $idShop, int $idLang, string $extraJoins = ''): string
    {
        return ' FROM `' . _DB_PREFIX_ . 'category` c'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'category_shop` cs ON (cs.`id_category` = c.`id_category` AND cs.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'category_lang` cl ON (cl.`id_category` = c.`id_category` AND cl.`id_lang` = ' . (int) $idLang . ' AND cl.`id_shop` = ' . (int) $idShop . ')'
            . $extraJoins
            . ' WHERE c.`id_parent` > 0';
    }

    private function isEmpty(int $idShop): string
    {
        return 'NOT EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'category_product` cp'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps2 ON (ps2.`id_product` = cp.`id_product` AND ps2.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE cp.`id_category` = c.`id_category`)';
    }

    private static function hasNoDescription(): string
    {
        return '(cl.`description` IS NULL OR TRIM(cl.`description`) IN (\'\', \'<p></p>\', \'<p>&nbsp;</p>\'))';
    }

    private function nameAndStock(int $idShop, int $idLang): string
    {
        return ' LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON (pl.`id_product` = ps.`id_product` AND pl.`id_lang` = ' . (int) $idLang . ' AND pl.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'stock_available` sa ON (sa.`id_product` = ps.`id_product` AND sa.`id_product_attribute` = 0'
            . \StockAvailable::addSqlShopRestriction(null, $idShop, 'sa') . ')';
    }

    private function salesByProduct(string $from, string $to, int $idShop): string
    {
        return 'SELECT od.`product_id`, SUM(od.`product_quantity`) AS quantity_sold,'
            . ' SUM(od.`total_price_tax_excl` / o.`conversion_rate`) AS revenue_tax_excl'
            . ' FROM `' . _DB_PREFIX_ . 'order_detail` od'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON (o.`id_order` = od.`id_order`)'
            . ' WHERE o.`valid` = 1 AND o.`date_add` BETWEEN \'' . pSQL($from) . '\' AND \'' . pSQL($to) . '\''
            . OrderScope::restriction($idShop, 'o')
            . ' GROUP BY od.`product_id`';
    }

    private function inCategory(?int $idCategory): string
    {
        return null === $idCategory
            ? ''
            : ' AND EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'category_product` cp WHERE cp.`id_product` = ps.`id_product` AND cp.`id_category` = ' . (int) $idCategory . ')';
    }
}
