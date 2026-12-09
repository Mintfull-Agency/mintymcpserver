<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Shipping;

/**
 * Reads carriers as the carrier page of the back office shows them: settings, zones, groups,
 * shops, tax rules group and shipping grid, plus what the edit rules need (orders placed with a
 * version, other enabled carriers, carrier page of PrestaShop 9).
 */
class CarrierReader
{
    /** Carrier::SHIPPING_METHOD_WEIGHT and SHIPPING_METHOD_PRICE. */
    public const METHOD_WEIGHT = 1;
    public const METHOD_PRICE = 2;

    public function __construct(private readonly \Db $db)
    {
    }

    public function psVersion(): string
    {
        return defined('_PS_VERSION_') ? (string) _PS_VERSION_ : '0';
    }

    /**
     * Whether the back office edits carriers with the migrated page of PrestaShop 9 (feature flag
     * "carrier", stable and on by default from 9.0.0; an environment variable PS_FF_CARRIER wins
     * over the database, as in the core). On PrestaShop 8 the flag exists but the page has no form.
     */
    public function migratedCarrierPage(): bool
    {
        $env = getenv('PS_FF_CARRIER');
        if (is_string($env) && '' !== $env) {
            return filter_var($env, FILTER_VALIDATE_BOOLEAN);
        }
        try {
            return 1 === (int) $this->db->getValue("SELECT `state` FROM `" . _DB_PREFIX_ . "feature_flag` WHERE `name` = 'carrier'", false);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array<string, mixed>|null the carrier row, deleted versions included
     */
    public function row(int $idCarrier): ?array
    {
        $row = $this->db->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'carrier` WHERE `id_carrier` = ' . (int) $idCarrier, false);

        return is_array($row) && [] !== $row ? $row : null;
    }

    /**
     * The version in use of a carrier (deleted = 0), as Carrier::getCarrierByReference() finds it.
     */
    public function liveVersion(int $idReference): ?int
    {
        $id = (int) $this->db->getValue(
            'SELECT `id_carrier` FROM `' . _DB_PREFIX_ . 'carrier` WHERE `id_reference` = ' . (int) $idReference . ' AND `deleted` = 0 ORDER BY `id_carrier` DESC',
            false
        );

        return $id > 0 ? $id : null;
    }

    /**
     * @return list<int>
     */
    public function shops(int $idCarrier): array
    {
        return $this->ints('SELECT `id_shop` AS id FROM `' . _DB_PREFIX_ . 'carrier_shop` WHERE `id_carrier` = ' . (int) $idCarrier . ' ORDER BY `id_shop`');
    }

    /**
     * The settings of a carrier version on a shop (CarrierState shape), null when it does not exist.
     *
     * @return array<string, mixed>|null
     */
    public function state(int $idCarrier, int $idShop): ?array
    {
        $row = $this->row($idCarrier);
        if (null === $row) {
            return null;
        }
        $delay = [];
        foreach ($this->rows('SELECT `id_lang`, `delay` FROM `' . _DB_PREFIX_ . 'carrier_lang` WHERE `id_carrier` = ' . (int) $idCarrier . ' AND `id_shop` = ' . (int) $idShop) as $lang) {
            $delay[(int) $lang['id_lang']] = (string) $lang['delay'];
        }
        $billing = $this->billing($row);

        return CarrierState::normalize([
            'id_carrier' => (int) $row['id_carrier'],
            'id_reference' => (int) $row['id_reference'],
            'shops' => $this->shops($idCarrier),
            'name' => (string) $row['name'],
            'delay' => $delay,
            'url' => (string) $row['url'],
            'active' => (bool) $row['active'],
            'is_free' => (bool) $row['is_free'],
            'shipping_handling' => (bool) $row['shipping_handling'],
            'id_tax_rules_group' => $this->taxRulesGroup($idCarrier, $idShop),
            'billing' => $billing,
            'out_of_range' => 1 === (int) $row['range_behavior'] ? CarrierState::OUT_OF_RANGE_DISABLED : CarrierState::OUT_OF_RANGE_HIGHEST,
            'max_width' => (int) $row['max_width'],
            'max_height' => (int) $row['max_height'],
            'max_depth' => (int) $row['max_depth'],
            'max_weight' => (float) $row['max_weight'],
            'grade' => (int) $row['grade'],
            'zones' => $this->ints('SELECT `id_zone` AS id FROM `' . _DB_PREFIX_ . 'carrier_zone` WHERE `id_carrier` = ' . (int) $idCarrier),
            'groups' => $this->ints('SELECT `id_group` AS id FROM `' . _DB_PREFIX_ . 'carrier_group` WHERE `id_carrier` = ' . (int) $idCarrier),
            'ranges' => $this->ranges($idCarrier, $billing),
        ]);
    }

    /**
     * The grid of one billing, from the delivery rows the carrier page writes (no shop, no shop group).
     *
     * @return list<array{from: float, to: float, prices: array<int, float>}>
     */
    public function ranges(int $idCarrier, string $billing): array
    {
        $table = self::rangeTable($billing);
        $byRange = [];
        foreach ($this->rows(
            'SELECT r.`id_' . $table . '` AS id, r.`delimiter1`, r.`delimiter2`, d.`id_zone`, d.`price`'
            . ' FROM `' . _DB_PREFIX_ . $table . '` r'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'delivery` d ON (d.`id_' . $table . '` = r.`id_' . $table . '` AND d.`id_carrier` = r.`id_carrier`'
            . ' AND d.`id_shop` IS NULL AND d.`id_shop_group` IS NULL)'
            . ' WHERE r.`id_carrier` = ' . (int) $idCarrier
            . ' ORDER BY r.`delimiter1`, r.`delimiter2`, r.`id_' . $table . '`'
        ) as $row) {
            $id = (int) $row['id'];
            $byRange[$id] ??= ['from' => (float) $row['delimiter1'], 'to' => (float) $row['delimiter2'], 'prices' => []];
            if (null !== $row['id_zone']) {
                $byRange[$id]['prices'][(int) $row['id_zone']] = (float) $row['price'];
            }
        }

        return CarrierState::ranges(array_values($byRange));
    }

    /**
     * Range ids of a carrier and billing, with the number of delivery rows that still use each.
     *
     * @return list<array{id: int, used: int}>
     */
    public function rangeIds(int $idCarrier, string $billing): array
    {
        $table = self::rangeTable($billing);

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'used' => (int) $row['used']], $this->rows(
            'SELECT r.`id_' . $table . '` AS id, (SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'delivery` d WHERE d.`id_' . $table . '` = r.`id_' . $table . '`'
            . ' AND d.`id_carrier` = r.`id_carrier`) AS used'
            . ' FROM `' . _DB_PREFIX_ . $table . '` r WHERE r.`id_carrier` = ' . (int) $idCarrier
        ));
    }

    /**
     * Delivery rows of a carrier written for one shop or one shop group (legacy multistore setups):
     * they take precedence over the grid of every shop (Carrier::sqlDeliveryRangeShop()).
     */
    public function scopedCosts(int $idCarrier): int
    {
        return (int) $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'delivery` WHERE `id_carrier` = ' . (int) $idCarrier . ' AND (`id_shop` IS NOT NULL OR `id_shop_group` IS NOT NULL)',
            false
        );
    }

    public function taxRulesGroup(int $idCarrier, int $idShop): int
    {
        return (int) $this->db->getValue(
            'SELECT `id_tax_rules_group` FROM `' . _DB_PREFIX_ . 'carrier_tax_rules_group_shop` WHERE `id_carrier` = ' . (int) $idCarrier . ' AND `id_shop` = ' . (int) $idShop,
            false
        );
    }

    /**
     * Orders placed with this version, as CarrierRepository::getOrdersCount() counts them (order_carrier),
     * plus orders whose main carrier it is with no order_carrier row for it. Stricter than the core of
     * PrestaShop 9 on purpose: an order written without an order_carrier row (import, module) still
     * keeps its carrier version, the edit copies it instead of changing it in place. Two lookups on
     * the id_carrier keys; carrier_get only: the edits need hasOrders().
     */
    public function orderCount(int $idCarrier): int
    {
        return (int) $this->db->getValue(
            'SELECT (SELECT COUNT(DISTINCT oc.`id_order`) FROM `' . _DB_PREFIX_ . 'order_carrier` oc WHERE oc.`id_carrier` = ' . (int) $idCarrier . ')'
            . ' + (SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'orders` o WHERE o.`id_carrier` = ' . (int) $idCarrier
            . ' AND NOT EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'order_carrier` oc2 WHERE oc2.`id_order` = o.`id_order` AND oc2.`id_carrier` = ' . (int) $idCarrier . '))',
            false
        );
    }

    /**
     * Whether any order uses this version (same orders as orderCount()), for the version rule of
     * each edit and undo preview: two EXISTS on the id_carrier keys, stopped at the first row.
     */
    public function hasOrders(int $idCarrier): bool
    {
        return (bool) $this->db->getValue(
            'SELECT EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'order_carrier` WHERE `id_carrier` = ' . (int) $idCarrier . ')'
            . ' OR EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_carrier` = ' . (int) $idCarrier . ')',
            false
        );
    }

    /**
     * Enabled carriers of a shop other than this one (any version of another reference).
     */
    public function otherActiveCarriers(int $idShop, int $idReference): int
    {
        return (int) $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'carrier` c'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'carrier_shop` cs ON (cs.`id_carrier` = c.`id_carrier` AND cs.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE c.`deleted` = 0 AND c.`active` = 1 AND c.`id_reference` <> ' . (int) $idReference,
            false
        );
    }

    /**
     * Products of the shop that only accept some carriers, this one among them (product_carrier is
     * stored by id_reference, so it follows the new versions).
     */
    public function restrictedProducts(int $idReference, int $idShop): int
    {
        return (int) $this->db->getValue(
            'SELECT COUNT(DISTINCT `id_product`) FROM `' . _DB_PREFIX_ . 'product_carrier` WHERE `id_carrier_reference` = ' . (int) $idReference . ' AND `id_shop` = ' . (int) $idShop,
            false
        );
    }

    /**
     * @return array<int, array{name: string, active: bool}>
     */
    public function zones(): array
    {
        $zones = [];
        foreach ($this->rows('SELECT `id_zone`, `name`, `active` FROM `' . _DB_PREFIX_ . 'zone` ORDER BY `name`') as $row) {
            $zones[(int) $row['id_zone']] = ['name' => (string) $row['name'], 'active' => (bool) $row['active']];
        }

        return $zones;
    }

    /**
     * @return array<int, string>
     */
    public function groups(int $idLang): array
    {
        $groups = [];
        foreach ($this->rows(
            'SELECT g.`id_group`, gl.`name` FROM `' . _DB_PREFIX_ . 'group` g'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'group_lang` gl ON (gl.`id_group` = g.`id_group` AND gl.`id_lang` = ' . (int) $idLang . ')'
            . ' ORDER BY g.`id_group`'
        ) as $row) {
            $groups[(int) $row['id_group']] = (string) $row['name'];
        }

        return $groups;
    }

    /**
     * Tax rules groups a carrier may use (not deleted), with their name.
     *
     * @return array<int, string>
     */
    public function taxRulesGroups(): array
    {
        $groups = [];
        foreach ($this->rows('SELECT `id_tax_rules_group`, `name`, `active` FROM `' . _DB_PREFIX_ . 'tax_rules_group` WHERE `deleted` = 0 ORDER BY `name`') as $row) {
            $groups[(int) $row['id_tax_rules_group']] = (string) $row['name'];
        }

        return $groups;
    }

    /**
     * @return array<int, string>
     */
    public function shopNames(): array
    {
        $names = [];
        foreach ($this->rows('SELECT `id_shop`, `name` FROM `' . _DB_PREFIX_ . 'shop` WHERE `deleted` = 0 ORDER BY `id_shop`') as $row) {
            $names[(int) $row['id_shop']] = (string) $row['name'];
        }

        return $names;
    }

    /**
     * Settings scopes (all shops, a group, a shop) whose default carrier is this version.
     *
     * @return list<array{id_shop_group: int|null, id_shop: int|null}>
     */
    public function defaultCarrierScopes(int $idCarrier): array
    {
        return array_map(static fn (array $row): array => [
            'id_shop_group' => null === $row['id_shop_group'] ? null : (int) $row['id_shop_group'],
            'id_shop' => null === $row['id_shop'] ? null : (int) $row['id_shop'],
        ], $this->rows(
            "SELECT `id_shop_group`, `id_shop` FROM `" . _DB_PREFIX_ . "configuration` WHERE `name` = 'PS_CARRIER_DEFAULT' AND `value` = '" . (int) $idCarrier . "'"
        ));
    }

    public static function rangeTable(string $billing): string
    {
        return CarrierState::BILLING_PRICE === $billing ? 'range_price' : 'range_weight';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function billing(array $row): string
    {
        $method = (int) $row['shipping_method'];
        if (self::METHOD_WEIGHT !== $method && self::METHOD_PRICE !== $method) {
            // Carrier::SHIPPING_METHOD_DEFAULT: the constructor of Carrier falls back on PS_SHIPPING_METHOD.
            $method = (int) \Configuration::get('PS_SHIPPING_METHOD') ? self::METHOD_WEIGHT : self::METHOD_PRICE;
        }

        return self::METHOD_PRICE === $method ? CarrierState::BILLING_PRICE : CarrierState::BILLING_WEIGHT;
    }

    /**
     * @return list<int>
     */
    private function ints(string $sql): array
    {
        return array_values(array_map(static fn (array $row): int => (int) $row['id'], $this->rows($sql)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql): array
    {
        $rows = $this->db->executeS($sql, true, false);

        return is_array($rows) ? array_values($rows) : [];
    }
}
