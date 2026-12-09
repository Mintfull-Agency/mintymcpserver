<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

use Mintfull\MintyMcpServer\Repository\OrderScope;

/**
 * Reads the merchandise returns customers file from their account (order_return,
 * order_return_detail), limited to the orders of the connection's shop (or of its shop group
 * when orders are shared), as the Merchandise Returns page of the back office does.
 */
class MerchandiseReturnRepository
{
    /** Status the core treats as "refused" when it counts what is left to return (OrderReturn::checkEnoughProduct). */
    public const REFUSED_STATE = 4;

    /** The flag row is read once per request (the instance lives for one request). */
    private bool $flagRead = false;
    private ?bool $flagState = null;

    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * @param array{states?: list<int>, date_from?: ?string, date_to?: ?string, id_order?: ?int, id_customer?: ?int, reference?: ?string} $filters
     *
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    public function search(array $filters, int $idShop, int $idLang, int $limit, int $offset): array
    {
        $where = self::where($filters, $idShop, true);
        $total = (int) $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'order_return` r'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON (o.`id_order` = r.`id_order`)' . $where
        );
        $rows = $this->rows(
            'SELECT r.`id_order_return`, r.`id_order`, r.`id_customer`, r.`state`, r.`question`, r.`date_add`, r.`date_upd`,'
            . ' o.`reference`, o.`id_shop`, o.`delivery_date`, c.`firstname`, c.`lastname`, c.`email`,'
            . ' rsl.`name` AS state_name, rs.`color` AS state_color,'
            . ' (SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'order_return_detail` d WHERE d.`id_order_return` = r.`id_order_return`) AS line_count,'
            . ' (SELECT COALESCE(SUM(d.`product_quantity`), 0) FROM `' . _DB_PREFIX_ . 'order_return_detail` d WHERE d.`id_order_return` = r.`id_order_return`) AS quantity'
            . ' FROM `' . _DB_PREFIX_ . 'order_return` r'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON (o.`id_order` = r.`id_order`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'customer` c ON (c.`id_customer` = r.`id_customer`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'order_return_state` rs ON (rs.`id_order_return_state` = r.`state`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'order_return_state_lang` rsl ON (rsl.`id_order_return_state` = r.`state` AND rsl.`id_lang` = ' . (int) $idLang . ')'
            . $where
            . ' ORDER BY r.`date_add` DESC, r.`id_order_return` DESC'
            . ' LIMIT ' . (int) $offset . ', ' . (int) $limit
        );

        return ['total' => $total, 'rows' => $rows];
    }

    /**
     * Number of returns per status for the same filters, the status filter left aside.
     *
     * @param array{states?: list<int>, date_from?: ?string, date_to?: ?string, id_order?: ?int, id_customer?: ?int, reference?: ?string} $filters
     *
     * @return array<int, int> id_order_return_state => count
     */
    public function countByState(array $filters, int $idShop): array
    {
        $rows = $this->rows(
            'SELECT r.`state`, COUNT(*) AS total FROM `' . _DB_PREFIX_ . 'order_return` r'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON (o.`id_order` = r.`id_order`)'
            . self::where($filters, $idShop, false)
            . ' GROUP BY r.`state` ORDER BY r.`state` ASC'
        );
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['state']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * @return array<string, mixed>|null null when the return does not exist or belongs to another shop
     */
    public function find(int $idOrderReturn, int $idShop, int $idLang): ?array
    {
        $row = $this->db->getRow(
            'SELECT r.`id_order_return`, r.`id_order`, r.`id_customer`, r.`state`, r.`question`, r.`date_add`, r.`date_upd`,'
            . ' o.`reference`, o.`id_shop`, o.`id_lang` AS order_id_lang, o.`date_add` AS order_date, o.`delivery_date`, o.`current_state`,'
            . ' o.`id_cart`, c.`firstname`, c.`lastname`, c.`email`, c.`deleted` AS customer_deleted, c.`is_guest`,'
            . ' rsl.`name` AS state_name, rs.`color` AS state_color, l.`iso_code` AS order_language'
            . ' FROM `' . _DB_PREFIX_ . 'order_return` r'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON (o.`id_order` = r.`id_order`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'customer` c ON (c.`id_customer` = r.`id_customer`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'lang` l ON (l.`id_lang` = o.`id_lang`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'order_return_state` rs ON (rs.`id_order_return_state` = r.`state`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'order_return_state_lang` rsl ON (rsl.`id_order_return_state` = r.`state` AND rsl.`id_lang` = ' . (int) $idLang . ')'
            . ' WHERE r.`id_order_return` = ' . (int) $idOrderReturn . OrderScope::restriction($idShop, 'o')
        );

        return is_array($row) && [] !== $row ? $row : null;
    }

    /**
     * Lines of one return with the order line they point to. "cancelled" exists from PrestaShop 9.2.
     *
     * @return list<array<string, mixed>>
     */
    public function lines(int $idOrderReturn): array
    {
        return $this->rows(
            'SELECT d.*, od.`product_id`, od.`product_attribute_id`, od.`product_name`, od.`product_reference`,'
            . ' od.`product_quantity` AS ordered_quantity, od.`product_quantity_refunded`, od.`product_quantity_return`,'
            . ' od.`unit_price_tax_excl`, od.`unit_price_tax_incl`'
            . ' FROM `' . _DB_PREFIX_ . 'order_return_detail` d'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'order_detail` od ON (od.`id_order_detail` = d.`id_order_detail`)'
            . ' WHERE d.`id_order_return` = ' . (int) $idOrderReturn
            . ' ORDER BY d.`id_order_detail` ASC, d.`id_customization` ASC'
        );
    }

    /**
     * Values the customer typed or uploaded for the customizations of these lines.
     *
     * @param list<int> $customizationIds
     *
     * @return array<int, list<array{type: string, value: string}>> id_customization => fields
     */
    public function customizationValues(array $customizationIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $customizationIds), static fn (int $id): bool => $id > 0));
        if ([] === $ids) {
            return [];
        }
        $values = [];
        foreach ($this->rows(
            'SELECT cd.`id_customization`, cd.`type`, cd.`value` FROM `' . _DB_PREFIX_ . 'customized_data` cd'
            . ' WHERE cd.`id_customization` IN (' . implode(',', $ids) . ') ORDER BY cd.`id_customization` ASC, cd.`index` ASC'
        ) as $row) {
            $values[(int) $row['id_customization']][] = [
                // 0: file uploaded by the customer (only its presence is told), 1: text field.
                'type' => 1 === (int) $row['type'] ? 'text' : 'file',
                'value' => (string) $row['value'],
            ];
        }

        return $values;
    }

    /**
     * Quantity of each order line already asked back in returns not refused, as the customer
     * account counts it before a new request (OrderReturn::checkEnoughProduct()).
     *
     * @return array<int, int> id_order_detail => quantity
     */
    public function quantitiesInReturns(int $idOrder): array
    {
        $quantities = [];
        foreach ($this->rows(
            'SELECT d.`id_order_detail`, SUM(d.`product_quantity`) AS quantity FROM `' . _DB_PREFIX_ . 'order_return_detail` d'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'order_return` r ON (r.`id_order_return` = d.`id_order_return`)'
            . ' WHERE r.`id_order` = ' . (int) $idOrder . ' AND r.`state` != ' . self::REFUSED_STATE
            . ' GROUP BY d.`id_order_detail`'
        ) as $row) {
            $quantities[(int) $row['id_order_detail']] = (int) $row['quantity'];
        }

        return $quantities;
    }

    /**
     * @return list<array<string, mixed>> id_order_return_state, name, color (+ is_cancelling_return from 9.1)
     */
    public function states(int $idLang): array
    {
        return $this->rows(
            'SELECT rs.*, rsl.`name` FROM `' . _DB_PREFIX_ . 'order_return_state` rs'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'order_return_state_lang` rsl ON (rsl.`id_order_return_state` = rs.`id_order_return_state` AND rsl.`id_lang` = ' . (int) $idLang . ')'
            . ' ORDER BY rs.`id_order_return_state` ASC'
        );
    }

    /**
     * State of the "merchandise_return" feature flag row (PrestaShop 9.x), null when the shop has no such flag.
     * Only the database layer: ReturnFeatureFlag resolves the environment layers.
     */
    public function featureFlagState(): ?bool
    {
        if (!$this->flagRead) {
            $this->flagState = $this->readFeatureFlagState();
            $this->flagRead = true;
        }

        return $this->flagState;
    }

    private function readFeatureFlagState(): ?bool
    {
        $exists = $this->db->executeS('SHOW TABLES LIKE \'' . _DB_PREFIX_ . 'feature_flag\'');
        if (!is_array($exists) || [] === $exists) {
            return null;
        }
        $state = $this->db->getValue('SELECT `state` FROM `' . _DB_PREFIX_ . 'feature_flag` WHERE `name` = \'merchandise_return\'');

        return false === $state || null === $state ? null : (bool) $state;
    }

    /**
     * @param array{states?: list<int>, date_from?: ?string, date_to?: ?string, id_order?: ?int, id_customer?: ?int, reference?: ?string} $filters
     */
    private static function where(array $filters, int $idShop, bool $withStates): string
    {
        $where = ' WHERE 1' . OrderScope::restriction($idShop, 'o');
        if ($withStates && !empty($filters['states'])) {
            $where .= ' AND r.`state` IN (' . implode(',', array_map('intval', $filters['states'])) . ')';
        }
        if (!empty($filters['date_from'])) {
            $where .= ' AND r.`date_add` >= \'' . pSQL($filters['date_from']) . '\'';
        }
        if (!empty($filters['date_to'])) {
            $where .= ' AND r.`date_add` <= \'' . pSQL($filters['date_to']) . '\'';
        }
        if (!empty($filters['id_order'])) {
            $where .= ' AND r.`id_order` = ' . (int) $filters['id_order'];
        }
        if (!empty($filters['id_customer'])) {
            $where .= ' AND r.`id_customer` = ' . (int) $filters['id_customer'];
        }
        if (!empty($filters['reference'])) {
            $where .= ' AND o.`reference` = \'' . pSQL($filters['reference']) . '\'';
        }

        return $where;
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
