<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

/**
 * Reads order statuses and return statuses with their translations, and what uses them.
 */
class OrderStateRepository
{
    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * @return array<string, mixed>|null null when unknown or deleted
     */
    public function orderState(int $idOrderState): ?array
    {
        $row = $this->db->getRow(
            'SELECT os.* FROM `' . _DB_PREFIX_ . 'order_state` os WHERE os.`id_order_state` = ' . (int) $idOrderState . ' AND os.`deleted` = 0'
        );

        return is_array($row) && [] !== $row ? $row : null;
    }

    /**
     * @return list<array<string, mixed>> id_lang, iso_code, name, template
     */
    public function orderStateTranslations(int $idOrderState): array
    {
        return $this->rows(
            'SELECT osl.`id_lang`, l.`iso_code`, osl.`name`, osl.`template` FROM `' . _DB_PREFIX_ . 'order_state_lang` osl'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'lang` l ON (l.`id_lang` = osl.`id_lang`)'
            . ' WHERE osl.`id_order_state` = ' . (int) $idOrderState . ' ORDER BY osl.`id_lang` ASC'
        );
    }

    public function ordersInState(int $idOrderState): int
    {
        return (int) $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'orders` o WHERE o.`current_state` = ' . (int) $idOrderState
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function returnStates(int $idLang): array
    {
        return $this->rows(
            'SELECT ors.*, orsl.`name` FROM `' . _DB_PREFIX_ . 'order_return_state` ors'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'order_return_state_lang` orsl ON (orsl.`id_order_return_state` = ors.`id_order_return_state` AND orsl.`id_lang` = ' . (int) $idLang . ')'
            . ' ORDER BY ors.`id_order_return_state` ASC'
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function returnState(int $idOrderReturnState): ?array
    {
        $row = $this->db->getRow(
            'SELECT ors.* FROM `' . _DB_PREFIX_ . 'order_return_state` ors WHERE ors.`id_order_return_state` = ' . (int) $idOrderReturnState
        );

        return is_array($row) && [] !== $row ? $row : null;
    }

    /**
     * @return list<array<string, mixed>> id_lang, iso_code, name
     */
    public function returnStateTranslations(int $idOrderReturnState): array
    {
        return $this->rows(
            'SELECT orsl.`id_lang`, l.`iso_code`, orsl.`name` FROM `' . _DB_PREFIX_ . 'order_return_state_lang` orsl'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'lang` l ON (l.`id_lang` = orsl.`id_lang`)'
            . ' WHERE orsl.`id_order_return_state` = ' . (int) $idOrderReturnState . ' ORDER BY orsl.`id_lang` ASC'
        );
    }

    public function returnsInState(int $idOrderReturnState): int
    {
        return (int) $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'order_return` r WHERE r.`state` = ' . (int) $idOrderReturnState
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
