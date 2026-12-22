<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Repository;

/**
 * Sales statistics. Amounts are converted to the shop default currency with each
 * order's conversion rate, like PrestaShop's dashboard. "Valid" orders are the ones
 * whose status is flagged "consider the associated order as validated".
 */
class StatsRepository
{
    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function salesTotals(string $from, string $to, int $idShop): array
    {
        $row = $this->db->getRow(
            'SELECT COUNT(*) AS orders, COUNT(DISTINCT o.`id_customer`) AS customers,'
            . ' COALESCE(SUM(o.`total_paid_tax_excl` / o.`conversion_rate`), 0) AS revenue_tax_excl,'
            . ' COALESCE(SUM(o.`total_paid_tax_incl` / o.`conversion_rate`), 0) AS revenue_tax_incl,'
            . ' COALESCE(SUM(o.`total_products` / o.`conversion_rate`), 0) AS products_tax_excl,'
            . ' COALESCE(SUM(o.`total_shipping_tax_excl` / o.`conversion_rate`), 0) AS shipping_tax_excl,'
            . ' COALESCE(SUM(o.`total_discounts_tax_excl` / o.`conversion_rate`), 0) AS discounts_tax_excl'
            . ' FROM `' . _DB_PREFIX_ . 'orders` o'
            . $this->validPeriod($from, $to, $idShop)
        );

        return is_array($row) ? $row : [];
    }

    public function allOrdersCount(string $from, string $to, int $idShop): int
    {
        return (int) $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'orders` o'
            . ' WHERE o.`date_add` BETWEEN \'' . pSQL($from) . '\' AND \'' . pSQL($to) . '\''
            . OrderScope::restriction($idShop, 'o')
        );
    }

    public function unitsSold(string $from, string $to, int $idShop): int
    {
        return (int) $this->db->getValue(
            'SELECT COALESCE(SUM(od.`product_quantity`), 0) FROM `' . _DB_PREFIX_ . 'order_detail` od'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON (o.`id_order` = od.`id_order`)'
            . $this->validPeriod($from, $to, $idShop)
        );
    }

    public function newAccounts(string $from, string $to, int $idShop): int
    {
        $shop = new \Shop($idShop);
        $group = $shop->getGroup();
        $restriction = $group->share_customer
            ? ' AND c.`id_shop_group` = ' . (int) $group->id
            : ' AND c.`id_shop` = ' . (int) $idShop;

        return (int) $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'customer` c'
            . ' WHERE c.`deleted` = 0 AND c.`is_guest` = 0'
            . ' AND c.`date_add` BETWEEN \'' . pSQL($from) . '\' AND \'' . pSQL($to) . '\''
            . $restriction
        );
    }

    /**
     * Customers whose first valid order is in the period.
     */
    public function firstTimeBuyers(string $from, string $to, int $idShop): int
    {
        return (int) $this->db->getValue(
            'SELECT COUNT(*) FROM ('
            . ' SELECT o.`id_customer`, MIN(o.`date_add`) AS first_order FROM `' . _DB_PREFIX_ . 'orders` o'
            . ' WHERE o.`valid` = 1' . OrderScope::restriction($idShop, 'o')
            . ' AND o.`id_customer` IN (SELECT o2.`id_customer` FROM `' . _DB_PREFIX_ . 'orders` o2'
            . $this->validPeriod($from, $to, $idShop, 'o2') . ')'
            . ' GROUP BY o.`id_customer`'
            . ' HAVING first_order BETWEEN \'' . pSQL($from) . '\' AND \'' . pSQL($to) . '\''
            . ') t'
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function timeseries(string $from, string $to, int $idShop, string $granularity): array
    {
        $format = match ($granularity) {
            'month' => '%Y-%m',
            'week' => '%x-W%v',
            default => '%Y-%m-%d',
        };

        $rows = $this->db->executeS(
            'SELECT DATE_FORMAT(o.`date_add`, \'' . $format . '\') AS period, COUNT(*) AS orders,'
            . ' COALESCE(SUM(o.`total_paid_tax_excl` / o.`conversion_rate`), 0) AS revenue_tax_excl,'
            . ' COALESCE(SUM(o.`total_paid_tax_incl` / o.`conversion_rate`), 0) AS revenue_tax_incl,'
            . ' COUNT(DISTINCT o.`id_customer`) AS customers'
            . ' FROM `' . _DB_PREFIX_ . 'orders` o'
            . $this->validPeriod($from, $to, $idShop)
            . ' GROUP BY period ORDER BY period ASC'
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function topProducts(string $from, string $to, int $idShop, int $idLang, string $orderBy, int $limit): array
    {
        $rows = $this->db->executeS(
            'SELECT od.`product_id`, COALESCE(MAX(pl.`name`), MAX(od.`product_name`)) AS name, MAX(od.`product_reference`) AS reference,'
            . ' SUM(od.`product_quantity`) AS quantity, COUNT(DISTINCT o.`id_order`) AS orders,'
            . ' SUM(od.`total_price_tax_excl` / o.`conversion_rate`) AS revenue_tax_excl'
            . ' FROM `' . _DB_PREFIX_ . 'order_detail` od'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON (o.`id_order` = od.`id_order`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON (pl.`id_product` = od.`product_id` AND pl.`id_lang` = ' . (int) $idLang . ' AND pl.`id_shop` = ' . (int) $idShop . ')'
            . $this->validPeriod($from, $to, $idShop)
            . ' GROUP BY od.`product_id`'
            . ' ORDER BY ' . ('quantity' === $orderBy ? 'quantity' : 'revenue_tax_excl') . ' DESC'
            . ' LIMIT ' . (int) $limit
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * Sales grouped by the product's default category.
     *
     * @return list<array<string, mixed>>
     */
    public function topCategories(string $from, string $to, int $idShop, int $idLang, int $limit): array
    {
        $rows = $this->db->executeS(
            'SELECT ps.`id_category_default` AS id_category, MAX(cl.`name`) AS name,'
            . ' SUM(od.`product_quantity`) AS quantity, COUNT(DISTINCT o.`id_order`) AS orders,'
            . ' SUM(od.`total_price_tax_excl` / o.`conversion_rate`) AS revenue_tax_excl'
            . ' FROM `' . _DB_PREFIX_ . 'order_detail` od'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON (o.`id_order` = od.`id_order`)'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON (ps.`id_product` = od.`product_id` AND ps.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'category_lang` cl ON (cl.`id_category` = ps.`id_category_default` AND cl.`id_lang` = ' . (int) $idLang . ' AND cl.`id_shop` = ' . (int) $idShop . ')'
            . $this->validPeriod($from, $to, $idShop)
            . ' GROUP BY ps.`id_category_default`'
            . ' ORDER BY revenue_tax_excl DESC'
            . ' LIMIT ' . (int) $limit
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function topCustomers(string $from, string $to, int $idShop, int $limit): array
    {
        $rows = $this->db->executeS(
            'SELECT o.`id_customer`, MAX(c.`firstname`) AS firstname, MAX(c.`lastname`) AS lastname, MAX(c.`email`) AS email, MAX(c.`company`) AS company, COUNT(*) AS orders,'
            . ' SUM(o.`total_paid_tax_excl` / o.`conversion_rate`) AS revenue_tax_excl'
            . ' FROM `' . _DB_PREFIX_ . 'orders` o'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'customer` c ON (c.`id_customer` = o.`id_customer`)'
            . $this->validPeriod($from, $to, $idShop)
            . ' GROUP BY o.`id_customer`'
            . ' ORDER BY revenue_tax_excl DESC'
            . ' LIMIT ' . (int) $limit
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function breakdown(string $dimension, string $from, string $to, int $idShop, int $idLang): array
    {
        $period = ' WHERE o.`date_add` BETWEEN \'' . pSQL($from) . '\' AND \'' . pSQL($to) . '\'' . OrderScope::restriction($idShop, 'o');
        $amounts = 'COUNT(DISTINCT o.`id_order`) AS orders,'
            . ' COALESCE(SUM(o.`total_paid_tax_excl` / o.`conversion_rate`), 0) AS revenue_tax_excl';
        $table = ' FROM `' . _DB_PREFIX_ . 'orders` o';

        $sql = match ($dimension) {
            'order_state' => 'SELECT MAX(osl.`name`) AS label, o.`current_state` AS id, ' . $amounts . $table
                . ' LEFT JOIN `' . _DB_PREFIX_ . 'order_state_lang` osl ON (osl.`id_order_state` = o.`current_state` AND osl.`id_lang` = ' . (int) $idLang . ')'
                . $period . ' GROUP BY o.`current_state`',
            'payment_method' => 'SELECT o.`payment` AS label, NULL AS id, ' . $amounts . $table
                . $period . ' AND o.`valid` = 1 GROUP BY o.`payment`',
            'carrier' => 'SELECT MAX(ca.`name`) AS label, ca.`id_reference` AS id, ' . $amounts . $table
                . ' LEFT JOIN `' . _DB_PREFIX_ . 'carrier` ca ON (ca.`id_carrier` = o.`id_carrier`)'
                . $period . ' AND o.`valid` = 1 GROUP BY ca.`id_reference`',
            'country' => 'SELECT MAX(cl.`name`) AS label, a.`id_country` AS id, ' . $amounts . $table
                . ' LEFT JOIN `' . _DB_PREFIX_ . 'address` a ON (a.`id_address` = o.`id_address_delivery`)'
                . ' LEFT JOIN `' . _DB_PREFIX_ . 'country_lang` cl ON (cl.`id_country` = a.`id_country` AND cl.`id_lang` = ' . (int) $idLang . ')'
                . $period . ' AND o.`valid` = 1 GROUP BY a.`id_country`',
            'currency' => 'SELECT MAX(cu.`iso_code`) AS label, o.`id_currency` AS id, ' . $amounts . $table
                . ' LEFT JOIN `' . _DB_PREFIX_ . 'currency` cu ON (cu.`id_currency` = o.`id_currency`)'
                . $period . ' AND o.`valid` = 1 GROUP BY o.`id_currency`',
            'cart_rule' => 'SELECT MAX(ocr.`name`) AS label, ocr.`id_cart_rule` AS id, COUNT(DISTINCT o.`id_order`) AS orders,'
                . ' COALESCE(SUM(o.`total_paid_tax_excl` / o.`conversion_rate`), 0) AS revenue_tax_excl,'
                . ' COALESCE(SUM(ocr.`value_tax_excl` / o.`conversion_rate`), 0) AS discount_tax_excl'
                . ' FROM `' . _DB_PREFIX_ . 'order_cart_rule` ocr'
                . ' INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON (o.`id_order` = ocr.`id_order`)'
                . $period . ' AND o.`valid` = 1 AND ocr.`deleted` = 0 GROUP BY ocr.`id_cart_rule`',
            default => throw new \InvalidArgumentException('Unknown dimension ' . $dimension),
        };

        $rows = $this->db->executeS($sql . ' ORDER BY revenue_tax_excl DESC, orders DESC LIMIT 100');

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function catalogCounts(int $idShop, int $lowStockThreshold): array
    {
        $stockJoin = ' LEFT JOIN `' . _DB_PREFIX_ . 'stock_available` sa ON (sa.`id_product` = ps.`id_product` AND sa.`id_product_attribute` = 0'
            . \StockAvailable::addSqlShopRestriction(null, $idShop, 'sa') . ')';

        $row = $this->db->getRow(
            'SELECT COUNT(*) AS products, SUM(ps.`active` = 1) AS active_products, SUM(ps.`active` = 0) AS inactive_products,'
            . ' SUM(ps.`active` = 1 AND COALESCE(sa.`quantity`, 0) <= 0) AS active_out_of_stock,'
            . ' SUM(ps.`active` = 1 AND COALESCE(sa.`quantity`, 0) > 0 AND COALESCE(sa.`quantity`, 0) <= ' . (int) $lowStockThreshold . ') AS active_low_stock,'
            . ' COALESCE(SUM(CASE WHEN COALESCE(sa.`quantity`, 0) > 0 THEN sa.`quantity` ELSE 0 END), 0) AS units_in_stock,'
            . ' COALESCE(SUM(CASE WHEN COALESCE(sa.`quantity`, 0) > 0 THEN sa.`quantity` * ps.`wholesale_price` ELSE 0 END), 0) AS stock_value_wholesale'
            . ' FROM `' . _DB_PREFIX_ . 'product_shop` ps' . $stockJoin
            . ' WHERE ps.`id_shop` = ' . (int) $idShop
        );

        $categories = (int) $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'category_shop` cs'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'category` c ON (c.`id_category` = cs.`id_category`)'
            . ' WHERE cs.`id_shop` = ' . (int) $idShop . ' AND c.`active` = 1 AND c.`id_parent` > 0 AND c.`is_root_category` = 0'
        );

        return (is_array($row) ? $row : []) + ['active_categories' => $categories];
    }

    private function validPeriod(string $from, string $to, int $idShop, string $alias = 'o'): string
    {
        return ' WHERE ' . $alias . '.`valid` = 1'
            . ' AND ' . $alias . '.`date_add` BETWEEN \'' . pSQL($from) . '\' AND \'' . pSQL($to) . '\''
            . OrderScope::restriction($idShop, $alias);
    }
}
