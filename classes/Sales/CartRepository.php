<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Sales;

/**
 * Carts of the shop of the token that hold products and never became an order.
 * Carts belong to one shop (cart.id_shop), as in Orders > Shopping Carts.
 */
class CartRepository
{
    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function abandoned(AbandonedCartFilter $filter, int $idShop, int $limit, int $offset): array
    {
        $from = $this->from($filter, $idShop);

        $rows = $this->db->executeS(
            'SELECT c.`id_cart`, c.`date_add`, c.`date_upd`, c.`id_customer`, cu.`firstname`, cu.`lastname`, cu.`email`, cu.`is_guest`'
            . $from
            . ' ORDER BY c.`date_add` DESC, c.`id_cart` DESC'
            . ' LIMIT ' . (int) $offset . ', ' . (int) $limit
        );

        return [
            'rows' => is_array($rows) ? array_values($rows) : [],
            'total' => (int) $this->db->getValue('SELECT COUNT(*)' . $from),
        ];
    }

    /**
     * Value of every matching cart at catalog base price, tax excluded, in the shop default currency.
     */
    public function abandonedValue(AbandonedCartFilter $filter, int $idShop): float
    {
        return (float) $this->db->getValue(
            'SELECT COALESCE(SUM(cp.`quantity` * (ps.`price` + COALESCE(pas.`price`, 0))), 0)'
            . ' FROM `' . _DB_PREFIX_ . 'cart_product` cp'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON (ps.`id_product` = cp.`id_product` AND ps.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_attribute_shop` pas ON (pas.`id_product_attribute` = cp.`id_product_attribute` AND pas.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE cp.`id_cart` IN (SELECT c.`id_cart`' . $this->from($filter, $idShop) . ')'
        );
    }

    /**
     * Product lines of the given carts, at catalog base price tax excluded.
     *
     * @param list<int> $cartIds
     *
     * @return array<int, list<array<string, mixed>>> keyed by cart id
     */
    public function lines(array $cartIds, int $idShop, int $idLang): array
    {
        if ([] === $cartIds) {
            return [];
        }

        $rows = $this->db->executeS(
            'SELECT cp.`id_cart`, cp.`id_product`, cp.`id_product_attribute`, cp.`quantity`, pl.`name`,'
            . ' COALESCE(NULLIF(pa.`reference`, \'\'), p.`reference`) AS reference,'
            . ' (ps.`price` + COALESCE(pas.`price`, 0)) AS unit_price_tax_excl'
            . ' FROM `' . _DB_PREFIX_ . 'cart_product` cp'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product` p ON (p.`id_product` = cp.`id_product`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON (ps.`id_product` = cp.`id_product` AND ps.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_attribute` pa ON (pa.`id_product_attribute` = cp.`id_product_attribute` AND cp.`id_product_attribute` > 0)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_attribute_shop` pas ON (pas.`id_product_attribute` = cp.`id_product_attribute` AND pas.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON (pl.`id_product` = cp.`id_product` AND pl.`id_lang` = ' . (int) $idLang . ' AND pl.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE cp.`id_cart` IN (' . implode(',', array_map('intval', $cartIds)) . ')'
            . ' ORDER BY cp.`id_cart`, cp.`date_add`'
        );

        $lines = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $lines[(int) $row['id_cart']][] = $row;
        }

        return $lines;
    }

    private function from(AbandonedCartFilter $filter, int $idShop): string
    {
        $customer = match ($filter->customerType) {
            'registered' => ' AND c.`id_customer` > 0 AND cu.`is_guest` = 0',
            'guest' => ' AND c.`id_customer` > 0 AND cu.`is_guest` = 1',
            'anonymous' => ' AND c.`id_customer` = 0',
            default => '',
        };

        return ' FROM `' . _DB_PREFIX_ . 'cart` c'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'customer` cu ON (cu.`id_customer` = c.`id_customer`)'
            . ' WHERE c.`id_shop` = ' . (int) $idShop
            . ' AND c.`date_add` BETWEEN \'' . pSQL($filter->from) . '\' AND \'' . pSQL($filter->to) . '\''
            . ' AND c.`date_add` <= \'' . pSQL($filter->createdBefore) . '\''
            . ' AND NOT EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'orders` o WHERE o.`id_cart` = c.`id_cart`)'
            . ' AND EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'cart_product` cp0 WHERE cp0.`id_cart` = c.`id_cart`)'
            . $customer
            . (null === $filter->idCustomer ? '' : ' AND c.`id_customer` = ' . (int) $filter->idCustomer);
    }
}
