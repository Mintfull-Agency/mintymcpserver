<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Stock;

/**
 * Stock reads for the shop of the token. Quantities come from stock_available, restricted to the
 * shop or to its group when the group shares its stock, as the storefront and the back office read them.
 */
class StockRepository
{
    // Product::STATE_SAVED: a product still being created in the back office has state 0.
    private const STATE_SAVED = 1;

    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * The product as this shop sees it, or null when it is not on this shop.
     *
     * @return array<string, mixed>|null
     */
    public function product(int $idProduct, int $idShop, int $idLang): ?array
    {
        $row = $this->db->getRow(
            'SELECT p.`id_product`, pl.`name`, p.`reference`, p.`id_supplier`, su.`name` AS supplier, ps.`active`,'
            . ' ps.`low_stock_threshold`, ps.`low_stock_alert`, p.`cache_is_pack`, ps.`pack_stock_type`'
            . ' FROM `' . _DB_PREFIX_ . 'product` p'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON (ps.`id_product` = p.`id_product` AND ps.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON (pl.`id_product` = p.`id_product` AND pl.`id_lang` = ' . (int) $idLang . ' AND pl.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'supplier` su ON (su.`id_supplier` = p.`id_supplier`)'
            . ' WHERE p.`id_product` = ' . (int) $idProduct . ' AND p.`state` = ' . self::STATE_SAVED
        );

        return is_array($row) && [] !== $row ? $row : null;
    }

    /**
     * Combinations of the product on this shop, with their own low stock level.
     *
     * @return list<array<string, mixed>>
     */
    public function combinations(int $idProduct, int $idShop): array
    {
        $rows = $this->db->executeS(
            'SELECT pa.`id_product_attribute`, pa.`reference`, pas.`low_stock_threshold`, pas.`low_stock_alert`, pas.`default_on`'
            . ' FROM `' . _DB_PREFIX_ . 'product_attribute` pa'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_attribute_shop` pas ON (pas.`id_product_attribute` = pa.`id_product_attribute` AND pas.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE pa.`id_product` = ' . (int) $idProduct
            . ' ORDER BY pa.`id_product_attribute` ASC'
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * Stock rows of a product, keyed by combination id (0 = the product line).
     *
     * @return array<int, array<string, mixed>>
     */
    public function stockRows(int $idProduct, int $idShop): array
    {
        $rows = $this->db->executeS(
            'SELECT sa.`id_product_attribute`, sa.`quantity`, sa.`physical_quantity`, sa.`reserved_quantity`, sa.`location`, sa.`out_of_stock`'
            . ' FROM `' . _DB_PREFIX_ . 'stock_available` sa'
            . ' WHERE sa.`id_product` = ' . (int) $idProduct
            . \StockAvailable::addSqlShopRestriction(null, $idShop, 'sa')
        );

        $result = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $result[(int) $row['id_product_attribute']] = $row;
        }

        return $result;
    }

    /**
     * Attribute labels of combinations ("Size - M, Color - Black"), keyed by combination id.
     *
     * @param list<int> $combinationIds
     *
     * @return array<int, string>
     */
    public function attributeLabels(array $combinationIds, int $idLang): array
    {
        if ([] === $combinationIds) {
            return [];
        }

        $rows = $this->db->executeS(
            'SELECT pac.`id_product_attribute`, agl.`name` AS group_name, al.`name` AS value_name'
            . ' FROM `' . _DB_PREFIX_ . 'product_attribute_combination` pac'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'attribute` a ON (a.`id_attribute` = pac.`id_attribute`)'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'attribute_group` ag ON (ag.`id_attribute_group` = a.`id_attribute_group`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'attribute_lang` al ON (al.`id_attribute` = a.`id_attribute` AND al.`id_lang` = ' . (int) $idLang . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'attribute_group_lang` agl ON (agl.`id_attribute_group` = ag.`id_attribute_group` AND agl.`id_lang` = ' . (int) $idLang . ')'
            . ' WHERE pac.`id_product_attribute` IN (' . implode(',', array_map('intval', $combinationIds)) . ')'
            . ' ORDER BY pac.`id_product_attribute`, ag.`position`, a.`position`'
        );

        $labels = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $labels[(int) $row['id_product_attribute']][] = trim((string) $row['group_name'] . ' - ' . (string) $row['value_name'], ' -');
        }

        return array_map(static fn (array $parts): string => implode(', ', $parts), $labels);
    }

    /**
     * Products without combinations and combinations at or under a quantity: the given threshold,
     * or each line's own low stock level (0 when none is set).
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function lowStock(?int $threshold, bool $includeInactive, ?int $idCategory, ?int $idSupplier, int $idShop, int $idLang, int $limit, int $offset): array
    {
        $ownThreshold = 'CASE WHEN pa.`id_product_attribute` IS NULL THEN ps.`low_stock_threshold` ELSE pas.`low_stock_threshold` END';
        $level = null === $threshold ? 'COALESCE(' . $ownThreshold . ', 0)' : (string) (int) $threshold;

        $from = ' FROM `' . _DB_PREFIX_ . 'product` p'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON (ps.`id_product` = p.`id_product` AND ps.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_attribute` pa ON (pa.`id_product` = p.`id_product`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_attribute_shop` pas ON (pas.`id_product_attribute` = pa.`id_product_attribute` AND pas.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'stock_available` sa ON (sa.`id_product` = p.`id_product` AND sa.`id_product_attribute` = COALESCE(pa.`id_product_attribute`, 0)'
            . \StockAvailable::addSqlShopRestriction(null, $idShop, 'sa') . ')';
        // Kept apart from $from: the list query adds JOINs, which must come before the WHERE.
        $where = ' WHERE p.`state` = ' . self::STATE_SAVED
            . ' AND (pa.`id_product_attribute` IS NULL OR pas.`id_product_attribute` IS NOT NULL)'
            . ' AND COALESCE(sa.`quantity`, 0) <= ' . $level
            . ($includeInactive ? '' : ' AND ps.`active` = 1')
            . (null === $idSupplier ? '' : ' AND p.`id_supplier` = ' . (int) $idSupplier)
            . (null === $idCategory ? '' : ' AND EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'category_product` cp'
                . ' WHERE cp.`id_product` = p.`id_product` AND cp.`id_category` = ' . (int) $idCategory . ')');

        $rows = $this->db->executeS(
            'SELECT p.`id_product`, COALESCE(pa.`id_product_attribute`, 0) AS id_product_attribute,'
            . ' COALESCE(NULLIF(pa.`reference`, \'\'), p.`reference`) AS reference, pl.`name`, ps.`active`,'
            . ' COALESCE(sa.`quantity`, 0) AS quantity, ' . $ownThreshold . ' AS own_threshold, ' . $level . ' AS threshold_used,'
            . ' su.`name` AS supplier'
            . $from
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON (pl.`id_product` = p.`id_product` AND pl.`id_lang` = ' . (int) $idLang . ' AND pl.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'supplier` su ON (su.`id_supplier` = p.`id_supplier`)'
            . $where
            . ' ORDER BY quantity ASC, p.`id_product` ASC, id_product_attribute ASC'
            . ' LIMIT ' . (int) $offset . ', ' . (int) $limit
        );

        return [
            'rows' => is_array($rows) ? array_values($rows) : [],
            'total' => (int) $this->db->getValue('SELECT COUNT(*)' . $from . $where),
        ];
    }

    /**
     * Stock movements of this shop (or of its group when the stock is shared), newest first.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function movements(MovementFilter $filter, int $idShop, int $idLang, int $limit, int $offset): array
    {
        $where = ' WHERE 1';
        if (null !== $filter->idProduct) {
            $where .= ' AND sa.`id_product` = ' . (int) $filter->idProduct;
        }
        if (null !== $filter->idCombination) {
            $where .= ' AND sa.`id_product_attribute` = ' . (int) $filter->idCombination;
        }
        if (null !== $filter->idReason) {
            $where .= ' AND sm.`id_stock_mvt_reason` = ' . (int) $filter->idReason;
        }
        if (null !== $filter->idEmployee) {
            $where .= ' AND sm.`id_employee` = ' . (int) $filter->idEmployee;
        }
        if (null !== $filter->from) {
            $where .= ' AND sm.`date_add` >= \'' . pSQL($filter->from) . '\'';
        }
        if (null !== $filter->to) {
            $where .= ' AND sm.`date_add` <= \'' . pSQL($filter->to) . '\'';
        }

        $from = ' FROM `' . _DB_PREFIX_ . 'stock_mvt` sm'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'stock_available` sa ON (sa.`id_stock_available` = sm.`id_stock`'
            . \StockAvailable::addSqlShopRestriction(null, $idShop, 'sa') . ')'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON (ps.`id_product` = sa.`id_product` AND ps.`id_shop` = ' . (int) $idShop . ')';

        $rows = $this->db->executeS(
            'SELECT sm.`id_stock_mvt`, sa.`id_product`, sa.`id_product_attribute`, pl.`name`,'
            . ' COALESCE(NULLIF(pa.`reference`, \'\'), p.`reference`) AS reference,'
            . ' sm.`id_stock_mvt_reason`, smrl.`name` AS reason, sm.`sign`, sm.`physical_quantity`, sm.`date_add`,'
            . ' sm.`id_employee`, sm.`employee_firstname`, sm.`employee_lastname`, sm.`id_order`'
            . $from
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product` p ON (p.`id_product` = sa.`id_product`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_attribute` pa ON (pa.`id_product_attribute` = sa.`id_product_attribute` AND sa.`id_product_attribute` > 0)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON (pl.`id_product` = sa.`id_product` AND pl.`id_lang` = ' . (int) $idLang . ' AND pl.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'stock_mvt_reason_lang` smrl ON (smrl.`id_stock_mvt_reason` = sm.`id_stock_mvt_reason` AND smrl.`id_lang` = ' . (int) $idLang . ')'
            // The WHERE goes after every JOIN: appended to $from, it made this query invalid (empty list).
            . $where
            . ' ORDER BY sm.`date_add` DESC, sm.`id_stock_mvt` DESC'
            . ' LIMIT ' . (int) $offset . ', ' . (int) $limit
        );

        return [
            'rows' => is_array($rows) ? array_values($rows) : [],
            'total' => (int) $this->db->getValue('SELECT COUNT(*)' . $from . $where),
        ];
    }

    /**
     * Movement types of the shop (they differ between installations).
     *
     * @return list<array<string, mixed>>
     */
    public function movementReasons(int $idLang): array
    {
        $rows = $this->db->executeS(
            'SELECT r.`id_stock_mvt_reason`, r.`sign`, rl.`name`'
            . ' FROM `' . _DB_PREFIX_ . 'stock_mvt_reason` r'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'stock_mvt_reason_lang` rl ON (rl.`id_stock_mvt_reason` = r.`id_stock_mvt_reason` AND rl.`id_lang` = ' . (int) $idLang . ')'
            . ' WHERE r.`deleted` = 0 ORDER BY r.`id_stock_mvt_reason` ASC'
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * Every shop that sells from the same stock as this one: its whole group when the group shares
     * its stock, the shop alone otherwise.
     *
     * @return list<int>
     */
    public function stockShopIds(int $idShop): array
    {
        $group = (new \Shop($idShop))->getGroup();
        if (!$group->share_stock) {
            return [$idShop];
        }

        $ids = array_values(array_map('intval', \Shop::getShops(false, (int) $group->id, true)));

        return [] === $ids ? [$idShop] : $ids;
    }

    /**
     * @param list<int> $shopIds
     *
     * @return array<int, string>
     */
    public function shopNames(array $shopIds): array
    {
        if ([] === $shopIds) {
            return [];
        }

        $rows = $this->db->executeS(
            'SELECT `id_shop`, `name` FROM `' . _DB_PREFIX_ . 'shop`'
            . ' WHERE `id_shop` IN (' . implode(',', array_map('intval', $shopIds)) . ')'
        );

        $names = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $names[(int) $row['id_shop']] = (string) $row['name'];
        }

        return $names;
    }
}
