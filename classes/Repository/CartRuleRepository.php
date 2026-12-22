<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Repository;

class CartRuleRepository
{
    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * @param array{query?: ?string, status?: string, active?: ?bool, id_customer?: ?int} $filters
     *
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    public function search(array $filters, int $idShop, int $idLang, int $limit, int $offset): array
    {
        $where = ' WHERE (cr.`shop_restriction` = 0 OR EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'cart_rule_shop` crs'
            . ' WHERE crs.`id_cart_rule` = cr.`id_cart_rule` AND crs.`id_shop` = ' . (int) $idShop . '))';

        $query = isset($filters['query']) ? trim((string) $filters['query']) : '';
        if ('' !== $query) {
            $like = '\'%' . pSQL(addcslashes($query, '%_\\')) . '%\'';
            $where .= ' AND (crl.`name` LIKE ' . $like . ' OR cr.`code` LIKE ' . $like . ')';
        }
        if (isset($filters['active'])) {
            $where .= ' AND cr.`active` = ' . ($filters['active'] ? 1 : 0);
        }
        if (!empty($filters['id_customer'])) {
            $where .= ' AND cr.`id_customer` = ' . (int) $filters['id_customer'];
        }
        $where .= match ($filters['status'] ?? 'all') {
            'current' => ' AND cr.`active` = 1 AND cr.`date_from` <= NOW() AND cr.`date_to` >= NOW() AND cr.`quantity` > 0',
            'expired' => ' AND cr.`date_to` < NOW()',
            'scheduled' => ' AND cr.`date_from` > NOW()',
            default => '',
        };

        $from = ' FROM `' . _DB_PREFIX_ . 'cart_rule` cr'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'cart_rule_lang` crl ON (crl.`id_cart_rule` = cr.`id_cart_rule` AND crl.`id_lang` = ' . (int) $idLang . ')';

        $total = (int) $this->db->getValue('SELECT COUNT(*)' . $from . $where);
        $rows = $this->db->executeS(
            'SELECT cr.*, crl.`name`' . $from . $where
            . ' ORDER BY cr.`id_cart_rule` DESC'
            . ' LIMIT ' . (int) $offset . ', ' . (int) $limit
        );

        return ['total' => $total, 'rows' => is_array($rows) ? array_values($rows) : []];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findRow(int $idCartRule, int $idLang): ?array
    {
        $row = $this->db->getRow(
            'SELECT cr.*, crl.`name` FROM `' . _DB_PREFIX_ . 'cart_rule` cr'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'cart_rule_lang` crl ON (crl.`id_cart_rule` = cr.`id_cart_rule` AND crl.`id_lang` = ' . (int) $idLang . ')'
            . ' WHERE cr.`id_cart_rule` = ' . (int) $idCartRule
        );

        return is_array($row) && [] !== $row ? $row : null;
    }

    public function findRowInShop(int $idCartRule, int $idShop): ?int
    {
        $found = $this->db->getValue(
            'SELECT cr.`id_cart_rule` FROM `' . _DB_PREFIX_ . 'cart_rule` cr WHERE cr.`id_cart_rule` = ' . (int) $idCartRule
            . ' AND (cr.`shop_restriction` = 0 OR EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'cart_rule_shop` crs'
            . ' WHERE crs.`id_cart_rule` = cr.`id_cart_rule` AND crs.`id_shop` = ' . (int) $idShop . '))'
        );

        return $found ? (int) $found : null;
    }

    /**
     * Average products total tax excluded, in the default currency, of the valid orders of the shop
     * over the last $days days; null without any. One aggregated query: what an amount on a whole
     * order is compared with when the rule has no minimum amount.
     */
    public function averageOrderValue(int $idShop, int $days): ?float
    {
        $value = $this->db->getValue(
            'SELECT AVG(o.`total_products` / IF(o.`conversion_rate` > 0, o.`conversion_rate`, 1)) FROM `' . _DB_PREFIX_ . 'orders` o'
            . ' WHERE o.`valid` = 1 AND o.`id_shop` = ' . (int) $idShop . ' AND o.`date_add` >= DATE_SUB(NOW(), INTERVAL ' . max(1, $days) . ' DAY)'
        );
        $average = (float) $value;

        return null === $value || false === $value || $average <= 0 ? null : $average;
    }

    /**
     * The combination with the lowest price of a product on the shop, those at 0 left out; 0 without any.
     */
    public function cheapestCombination(int $idProduct, int $idShop): int
    {
        return (int) $this->db->getValue(
            'SELECT pas.`id_product_attribute` FROM `' . _DB_PREFIX_ . 'product_attribute_shop` pas'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON (ps.`id_product` = pas.`id_product` AND ps.`id_shop` = pas.`id_shop`)'
            . ' WHERE pas.`id_product` = ' . $idProduct . ' AND pas.`id_shop` = ' . $idShop . ' AND ps.`price` + pas.`price` > 0'
            . ' ORDER BY pas.`price` ASC, pas.`id_product_attribute` ASC'
        );
    }

    /**
     * @return list<int>
     */
    public function restrictedShopIds(int $idCartRule): array
    {
        $rows = $this->db->executeS(
            'SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'cart_rule_shop` WHERE `id_cart_rule` = ' . (int) $idCartRule
        );

        return is_array($rows) ? array_map(static fn (array $row): int => (int) $row['id_shop'], $rows) : [];
    }

    /**
     * PrestaShop has no ObjectModel for cart_rule_shop: the core itself (CartRule::delete, the
     * back-office cart rule form) writes this association table directly, and so does this method.
     */
    public function restrictToShop(int $idCartRule, int $idShop): bool
    {
        return $this->db->insert('cart_rule_shop', ['id_cart_rule' => $idCartRule, 'id_shop' => $idShop], false, true, \Db::INSERT_IGNORE);
    }

    /**
     * Orders that used the cart rule, lines removed from an order ignored: the total of
     * orders_search with id_cart_rule.
     */
    public function usageCount(int $idCartRule, int $idShop): int
    {
        return (int) $this->db->getValue(
            'SELECT COUNT(DISTINCT ocr.`id_order`) FROM `' . _DB_PREFIX_ . 'order_cart_rule` ocr'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON (o.`id_order` = ocr.`id_order`)'
            . ' WHERE ocr.`id_cart_rule` = ' . (int) $idCartRule . ' AND ocr.`deleted` = 0' . OrderScope::restriction($idShop, 'o')
        );
    }

    /**
     * Orders of this customer that used the cart rule, failed payments excluded: what
     * CartRule::checkValidity() compares with quantity_per_user.
     */
    public function usesByCustomer(int $idCartRule, int $idCustomer): int
    {
        return (int) $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'orders` o'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'order_cart_rule` ocr ON (ocr.`id_order` = o.`id_order`)'
            . ' WHERE o.`id_customer` = ' . (int) $idCustomer . ' AND ocr.`id_cart_rule` = ' . (int) $idCartRule
            . ' AND o.`current_state` != ' . (int) \Configuration::get('PS_OS_ERROR'),
            false
        );
    }

    public function idByCode(string $code): int
    {
        return (int) $this->db->getValue(
            'SELECT `id_cart_rule` FROM `' . _DB_PREFIX_ . 'cart_rule` WHERE `code` = \'' . pSQL($code) . '\''
        );
    }

    public function hasProductRestrictions(int $idCartRule): bool
    {
        return (bool) $this->db->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'cart_rule_product_rule_group` WHERE `id_cart_rule` = ' . (int) $idCartRule
        );
    }
}
