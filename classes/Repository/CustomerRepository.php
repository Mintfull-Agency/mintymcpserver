<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Repository;

/**
 * Read-only customer queries. Shop scoping follows the shop group "share customers" setting.
 */
class CustomerRepository
{
    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * @param array{query?: ?string, date_from?: ?string, date_to?: ?string, newsletter?: ?bool, id_group?: ?int, include_guests?: bool, active?: ?bool} $filters
     *
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    public function search(array $filters, int $idShop, int $limit, int $offset, bool $searchPersonalData): array
    {
        $where = ' WHERE c.`deleted` = 0' . $this->shopRestriction($idShop, 'c');

        $query = isset($filters['query']) ? trim((string) $filters['query']) : '';
        if ('' !== $query) {
            $like = '\'%' . pSQL(addcslashes($query, '%_\\')) . '%\'';
            // Without personal data access, masked fields (email, last name) must not be searchable:
            // otherwise probing queries would reveal what the masking hides.
            $where .= ' AND (c.`firstname` LIKE ' . $like . ' OR c.`company` LIKE ' . $like
                . ($searchPersonalData
                    ? ' OR c.`email` LIKE ' . $like . ' OR c.`lastname` LIKE ' . $like
                        . ' OR CONCAT(c.`firstname`, \' \', c.`lastname`) LIKE ' . $like
                    : '')
                . (ctype_digit($query) ? ' OR c.`id_customer` = ' . (int) $query : '') . ')';
        }
        if (!empty($filters['date_from'])) {
            $where .= ' AND c.`date_add` >= \'' . pSQL($filters['date_from']) . '\'';
        }
        if (!empty($filters['date_to'])) {
            $where .= ' AND c.`date_add` <= \'' . pSQL($filters['date_to']) . '\'';
        }
        if (isset($filters['newsletter'])) {
            $where .= ' AND c.`newsletter` = ' . ($filters['newsletter'] ? 1 : 0);
        }
        if (isset($filters['active'])) {
            $where .= ' AND c.`active` = ' . ($filters['active'] ? 1 : 0);
        }
        if (empty($filters['include_guests'])) {
            $where .= ' AND c.`is_guest` = 0';
        }
        if (!empty($filters['id_group'])) {
            $where .= ' AND EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'customer_group` cg'
                . ' WHERE cg.`id_customer` = c.`id_customer` AND cg.`id_group` = ' . (int) $filters['id_group'] . ')';
        }

        $total = (int) $this->db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'customer` c' . $where);
        $rows = $this->db->executeS(
            'SELECT c.`id_customer`, c.`firstname`, c.`lastname`, c.`email`, c.`company`, c.`active`, c.`newsletter`,'
            . ' c.`optin`, c.`is_guest`, c.`date_add`, c.`id_default_group`, c.`id_lang`,'
            . ' (SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'orders` o WHERE o.`id_customer` = c.`id_customer` AND o.`valid` = 1'
            . $this->orderShopRestriction($idShop, 'o') . ') AS valid_orders,'
            . ' (SELECT COALESCE(SUM(o.`total_paid_tax_excl` / o.`conversion_rate`), 0) FROM `' . _DB_PREFIX_ . 'orders` o'
            . ' WHERE o.`id_customer` = c.`id_customer` AND o.`valid` = 1' . $this->orderShopRestriction($idShop, 'o') . ') AS total_spent'
            . ' FROM `' . _DB_PREFIX_ . 'customer` c'
            . $where
            . ' ORDER BY c.`id_customer` DESC'
            . ' LIMIT ' . (int) $offset . ', ' . (int) $limit
        );

        return ['total' => $total, 'rows' => is_array($rows) ? array_values($rows) : []];
    }

    public function isVisibleInShop(int $idCustomer, int $idShop): bool
    {
        return (bool) $this->db->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'customer` c WHERE c.`deleted` = 0 AND c.`id_customer` = ' . (int) $idCustomer
            . $this->shopRestriction($idShop, 'c')
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function orderStats(int $idCustomer, int $idShop): array
    {
        $row = $this->db->getRow(
            'SELECT COUNT(*) AS valid_orders, COALESCE(SUM(o.`total_paid_tax_excl` / o.`conversion_rate`), 0) AS total_spent,'
            . ' MIN(o.`date_add`) AS first_order, MAX(o.`date_add`) AS last_order'
            . ' FROM `' . _DB_PREFIX_ . 'orders` o'
            . ' WHERE o.`valid` = 1 AND o.`id_customer` = ' . (int) $idCustomer . $this->orderShopRestriction($idShop, 'o')
        );

        return is_array($row) ? $row : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function lastOrders(int $idCustomer, int $idShop, int $idLang, int $limit): array
    {
        $rows = $this->db->executeS(
            'SELECT o.`id_order`, o.`reference`, o.`date_add`, o.`total_paid_tax_incl`, o.`valid`, cu.`iso_code` AS currency, osl.`name` AS state'
            . ' FROM `' . _DB_PREFIX_ . 'orders` o'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'currency` cu ON (cu.`id_currency` = o.`id_currency`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'order_state_lang` osl ON (osl.`id_order_state` = o.`current_state` AND osl.`id_lang` = ' . (int) $idLang . ')'
            . ' WHERE o.`id_customer` = ' . (int) $idCustomer . $this->orderShopRestriction($idShop, 'o')
            . ' ORDER BY o.`date_add` DESC LIMIT ' . (int) $limit
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * @return list<array{id_group: int, name: string}>
     */
    public function groups(int $idCustomer, int $idLang): array
    {
        $rows = $this->db->executeS(
            'SELECT cg.`id_group`, gl.`name` FROM `' . _DB_PREFIX_ . 'customer_group` cg'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'group_lang` gl ON (gl.`id_group` = cg.`id_group` AND gl.`id_lang` = ' . (int) $idLang . ')'
            . ' WHERE cg.`id_customer` = ' . (int) $idCustomer
        );

        return is_array($rows)
            ? array_values(array_map(static fn (array $row): array => ['id_group' => (int) $row['id_group'], 'name' => (string) $row['name']], $rows))
            : [];
    }

    /**
     * Customers of the shop, or of its shop group when the group shares customers.
     */
    private function shopRestriction(int $idShop, string $alias): string
    {
        $shop = new \Shop($idShop);
        $group = $shop->getGroup();
        if ($group->share_customer) {
            return ' AND ' . $alias . '.`id_shop_group` = ' . (int) $group->id;
        }

        return ' AND ' . $alias . '.`id_shop` = ' . (int) $idShop;
    }

    /**
     * Orders of the shop, or of its shop group when the group shares orders.
     */
    private function orderShopRestriction(int $idShop, string $alias): string
    {
        return OrderScope::restriction($idShop, $alias);
    }
}
