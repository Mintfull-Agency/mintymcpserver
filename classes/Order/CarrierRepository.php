<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

/**
 * Carriers of a shop (Shipping > Carriers), with their zones and shops.
 */
class CarrierRepository
{
    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * Carriers of the shop, deleted ones (old versions kept for past orders) excluded.
     *
     * @return list<array<string, mixed>>
     */
    public function carriers(int $idShop, int $idLang, ?bool $active): array
    {
        return $this->rows(
            'SELECT c.`id_carrier`, c.`id_reference`, c.`name`, c.`url`, c.`active`, c.`is_free`, c.`is_module`, c.`external_module_name`,'
            . ' c.`shipping_method`, c.`range_behavior`, c.`shipping_handling`, c.`position`, c.`max_weight`, c.`grade`, cl.`delay`'
            . ' FROM `' . _DB_PREFIX_ . 'carrier` c'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'carrier_shop` cs ON (cs.`id_carrier` = c.`id_carrier` AND cs.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'carrier_lang` cl ON (cl.`id_carrier` = c.`id_carrier` AND cl.`id_lang` = ' . (int) $idLang . ' AND cl.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE c.`deleted` = 0' . (null === $active ? '' : ' AND c.`active` = ' . ($active ? 1 : 0))
            . ' ORDER BY c.`position` ASC, c.`id_carrier` ASC'
        );
    }

    /**
     * @param list<int> $carrierIds
     *
     * @return array<int, list<string>> zone names by carrier
     */
    public function zones(array $carrierIds): array
    {
        $byCarrier = [];
        foreach ($this->pairs('carrier_zone', 'zone', 'id_zone', $carrierIds) as $row) {
            $byCarrier[(int) $row['id_carrier']][] = (string) $row['label'];
        }

        return $byCarrier;
    }

    /**
     * @param list<int> $carrierIds
     *
     * @return array<int, list<string>> shop names by carrier
     */
    public function shops(array $carrierIds): array
    {
        $byCarrier = [];
        foreach ($this->pairs('carrier_shop', 'shop', 'id_shop', $carrierIds) as $row) {
            $byCarrier[(int) $row['id_carrier']][] = (string) $row['label'];
        }

        return $byCarrier;
    }

    /**
     * @param list<int> $carrierIds
     *
     * @return list<array<string, mixed>>
     */
    private function pairs(string $link, string $table, string $key, array $carrierIds): array
    {
        if ([] === $carrierIds) {
            return [];
        }

        return $this->rows(
            'SELECT l.`id_carrier`, t.`name` AS label FROM `' . _DB_PREFIX_ . bqSQL($link) . '` l'
            . ' INNER JOIN `' . _DB_PREFIX_ . bqSQL($table) . '` t ON (t.`' . bqSQL($key) . '` = l.`' . bqSQL($key) . '`)'
            . ' WHERE l.`id_carrier` IN (' . implode(',', array_map('intval', $carrierIds)) . ')'
            . ' ORDER BY t.`name` ASC'
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql): array
    {
        $rows = $this->db->executeS($sql);

        return is_array($rows) ? array_values($rows) : [];
    }
}
