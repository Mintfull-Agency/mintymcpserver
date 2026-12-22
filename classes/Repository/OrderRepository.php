<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Repository;

class OrderRepository
{
    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * @param array{date_from?: ?string, date_to?: ?string, id_order_state?: ?int, id_customer?: ?int, reference?: ?string, valid?: ?bool, payment?: ?string, id_cart_rule?: ?int} $filters
     *
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    public function search(array $filters, int $idShop, int $idLang, int $limit, int $offset, string $sort): array
    {
        $where = ' WHERE 1' . OrderScope::restriction($idShop, 'o');
        if (!empty($filters['date_from'])) {
            $where .= ' AND o.`date_add` >= \'' . pSQL($filters['date_from']) . '\'';
        }
        if (!empty($filters['date_to'])) {
            $where .= ' AND o.`date_add` <= \'' . pSQL($filters['date_to']) . '\'';
        }
        if (!empty($filters['id_order_state'])) {
            $where .= ' AND o.`current_state` = ' . (int) $filters['id_order_state'];
        }
        if (!empty($filters['id_customer'])) {
            $where .= ' AND o.`id_customer` = ' . (int) $filters['id_customer'];
        }
        if (!empty($filters['reference'])) {
            $where .= ' AND o.`reference` = \'' . pSQL($filters['reference']) . '\'';
        }
        if (isset($filters['valid'])) {
            $where .= ' AND o.`valid` = ' . ($filters['valid'] ? 1 : 0);
        }
        if (!empty($filters['payment'])) {
            $where .= ' AND o.`payment` LIKE \'%' . pSQL(addcslashes((string) $filters['payment'], '%_\\')) . '%\'';
        }
        if (!empty($filters['id_cart_rule'])) {
            $where .= ' AND EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'order_cart_rule` ocr'
                . ' WHERE ocr.`id_order` = o.`id_order` AND ocr.`id_cart_rule` = ' . (int) $filters['id_cart_rule'] . ' AND ocr.`deleted` = 0)';
        }

        $orderBy = match ($sort) {
            'date_asc' => 'o.`date_add` ASC',
            'total_desc' => 'o.`total_paid_tax_incl` / o.`conversion_rate` DESC',
            default => 'o.`date_add` DESC',
        };

        $total = (int) $this->db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'orders` o' . $where);
        $rows = $this->db->executeS(
            'SELECT o.`id_order`, o.`reference`, o.`date_add`, o.`id_customer`, c.`firstname`, c.`lastname`, c.`email`,'
            . ' o.`total_paid_tax_incl`, o.`total_paid_tax_excl`, o.`total_products`, o.`total_shipping_tax_incl`,'
            . ' o.`total_discounts_tax_incl`, cu.`iso_code` AS currency, o.`payment`, o.`current_state`, osl.`name` AS state,'
            . ' o.`valid`, o.`id_shop`'
            . ' FROM `' . _DB_PREFIX_ . 'orders` o'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'customer` c ON (c.`id_customer` = o.`id_customer`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'currency` cu ON (cu.`id_currency` = o.`id_currency`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'order_state_lang` osl ON (osl.`id_order_state` = o.`current_state` AND osl.`id_lang` = ' . (int) $idLang . ')'
            . $where
            . ' ORDER BY ' . $orderBy
            . ' LIMIT ' . (int) $offset . ', ' . (int) $limit
        );

        return ['total' => $total, 'rows' => is_array($rows) ? array_values($rows) : []];
    }

    public function isVisibleInShop(int $idOrder, int $idShop): bool
    {
        return (bool) $this->db->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'orders` o WHERE o.`id_order` = ' . (int) $idOrder . OrderScope::restriction($idShop, 'o')
        );
    }

    /**
     * Orders of a document export, by increasing id from $afterId so that a cursor walks them all
     * once, even while new orders arrive.
     *
     * @param array{date_from?: ?string, date_to?: ?string, valid?: ?bool} $filters
     * @param list<int>|null $ids only these orders
     *
     * @return list<array{id_order: int, reference: string}>
     */
    public function forExport(array $filters, ?array $ids, int $idShop, int $afterId, int $limit): array
    {
        $where = ' WHERE o.`id_order` > ' . (int) $afterId . OrderScope::restriction($idShop, 'o');
        if (null !== $ids) {
            if ([] === $ids) {
                return [];
            }
            $where .= ' AND o.`id_order` IN (' . implode(',', array_map('intval', $ids)) . ')';
        }
        if (!empty($filters['date_from'])) {
            $where .= ' AND o.`date_add` >= \'' . pSQL($filters['date_from']) . '\'';
        }
        if (!empty($filters['date_to'])) {
            $where .= ' AND o.`date_add` <= \'' . pSQL($filters['date_to']) . '\'';
        }
        if (isset($filters['valid'])) {
            $where .= ' AND o.`valid` = ' . ($filters['valid'] ? 1 : 0);
        }

        $rows = $this->db->executeS(
            'SELECT o.`id_order`, o.`reference` FROM `' . _DB_PREFIX_ . 'orders` o' . $where
            . ' ORDER BY o.`id_order` ASC LIMIT ' . max(1, (int) $limit)
        );

        return is_array($rows)
            ? array_values(array_map(static fn (array $row): array => ['id_order' => (int) $row['id_order'], 'reference' => (string) $row['reference']], $rows))
            : [];
    }

    /**
     * @return list<int>
     */
    public function idsByReference(string $reference, int $idShop): array
    {
        $rows = $this->db->executeS(
            'SELECT o.`id_order` FROM `' . _DB_PREFIX_ . 'orders` o WHERE o.`reference` = \'' . pSQL($reference) . '\''
            . OrderScope::restriction($idShop, 'o') . ' ORDER BY o.`id_order` ASC'
        );

        return is_array($rows) ? array_map(static fn (array $row): int => (int) $row['id_order'], $rows) : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function lines(int $idOrder): array
    {
        $rows = $this->db->executeS(
            'SELECT od.`id_order_detail`, od.`product_id`, od.`product_attribute_id`, od.`product_name`, od.`product_reference`,'
            . ' od.`product_ean13`, od.`product_quantity`, od.`product_quantity_refunded`, od.`product_quantity_return`,'
            . ' od.`unit_price_tax_excl`, od.`unit_price_tax_incl`, od.`total_price_tax_excl`, od.`total_price_tax_incl`'
            . ' FROM `' . _DB_PREFIX_ . 'order_detail` od WHERE od.`id_order` = ' . (int) $idOrder
            . ' ORDER BY od.`id_order_detail` ASC'
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function history(int $idOrder, int $idLang): array
    {
        $rows = $this->db->executeS(
            'SELECT oh.`date_add`, oh.`id_order_state`, osl.`name` AS state'
            . ' FROM `' . _DB_PREFIX_ . 'order_history` oh'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'order_state_lang` osl ON (osl.`id_order_state` = oh.`id_order_state` AND osl.`id_lang` = ' . (int) $idLang . ')'
            . ' WHERE oh.`id_order` = ' . (int) $idOrder
            . ' ORDER BY oh.`date_add` ASC, oh.`id_order_history` ASC'
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * Vouchers of the order, those removed from it (lines marked deleted) left out.
     *
     * @return list<array<string, mixed>>
     */
    public function cartRules(int $idOrder): array
    {
        $rows = $this->db->executeS(
            'SELECT ocr.`id_cart_rule`, ocr.`name`, ocr.`value`, ocr.`value_tax_excl`, ocr.`free_shipping`'
            . ' FROM `' . _DB_PREFIX_ . 'order_cart_rule` ocr WHERE ocr.`id_order` = ' . (int) $idOrder . ' AND ocr.`deleted` = 0'
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function shipping(int $idOrder): array
    {
        $row = $this->db->getRow(
            'SELECT c.`name` AS carrier, oc.`tracking_number`, oc.`date_add` AS shipped_at'
            . ' FROM `' . _DB_PREFIX_ . 'order_carrier` oc'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'carrier` c ON (c.`id_carrier` = oc.`id_carrier`)'
            . ' WHERE oc.`id_order` = ' . (int) $idOrder
            . ' ORDER BY oc.`id_order_carrier` DESC'
        );

        return is_array($row) ? $row : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function states(int $idLang): array
    {
        $rows = $this->db->executeS(
            'SELECT os.`id_order_state`, osl.`name`, os.`paid`, os.`shipped`, os.`delivery`, os.`logable`, os.`invoice`'
            . ' FROM `' . _DB_PREFIX_ . 'order_state` os'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'order_state_lang` osl ON (osl.`id_order_state` = os.`id_order_state` AND osl.`id_lang` = ' . (int) $idLang . ')'
            . ' WHERE os.`deleted` = 0 ORDER BY os.`id_order_state` ASC'
        );

        return is_array($rows) ? array_values($rows) : [];
    }
}
