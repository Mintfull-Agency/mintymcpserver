<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

/**
 * Reads what editing, refunding and documenting an order needs: lines with their refundable
 * quantities, invoices, credit slips, payments, discounts, shipments and status lines.
 */
class OrderEditRepository
{
    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function lines(int $idOrder): array
    {
        return $this->rows(
            'SELECT od.`id_order_detail`, od.`id_order_invoice`, od.`product_id`, od.`product_attribute_id`, od.`id_customization`,'
            . ' od.`product_name`, od.`product_reference`, od.`product_quantity`, od.`product_quantity_refunded`,'
            . ' od.`product_quantity_return`, od.`unit_price_tax_excl`, od.`unit_price_tax_incl`,'
            . ' od.`total_price_tax_excl`, od.`total_price_tax_incl`, od.`total_refunded_tax_excl`, od.`total_refunded_tax_incl`'
            . ' FROM `' . _DB_PREFIX_ . 'order_detail` od WHERE od.`id_order` = ' . (int) $idOrder
            . ' ORDER BY od.`id_order_detail` ASC'
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function invoices(int $idOrder): array
    {
        return $this->rows(
            'SELECT oi.`id_order_invoice`, oi.`number`, oi.`delivery_number`, oi.`delivery_date`, oi.`date_add`,'
            . ' oi.`total_paid_tax_excl`, oi.`total_paid_tax_incl`, oi.`total_products`, oi.`total_shipping_tax_incl`, oi.`note`'
            . ' FROM `' . _DB_PREFIX_ . 'order_invoice` oi WHERE oi.`id_order` = ' . (int) $idOrder
            . ' ORDER BY oi.`id_order_invoice` ASC'
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function creditSlips(int $idOrder): array
    {
        return $this->rows(
            'SELECT os.`id_order_slip`, os.`date_add`, os.`amount`, os.`shipping_cost_amount`, os.`total_products_tax_excl`,'
            . ' os.`total_products_tax_incl`, os.`total_shipping_tax_excl`, os.`total_shipping_tax_incl`, os.`partial`'
            . ' FROM `' . _DB_PREFIX_ . 'order_slip` os WHERE os.`id_order` = ' . (int) $idOrder
            . ' ORDER BY os.`id_order_slip` ASC'
        );
    }

    /**
     * Payments are attached to the order reference, shared by the orders of a split cart.
     *
     * @return list<array<string, mixed>>
     */
    public function payments(string $reference): array
    {
        return $this->rows(
            'SELECT op.`id_order_payment`, op.`date_add`, op.`payment_method`, op.`amount`, op.`transaction_id`, c.`iso_code` AS currency'
            . ' FROM `' . _DB_PREFIX_ . 'order_payment` op'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'currency` c ON (c.`id_currency` = op.`id_currency`)'
            . ' WHERE op.`order_reference` = \'' . pSQL($reference) . '\''
            . ' ORDER BY op.`id_order_payment` ASC'
        );
    }

    /**
     * Discounts still applied to the order (removed ones are soft-deleted by the core).
     *
     * @return list<array<string, mixed>>
     */
    public function discounts(int $idOrder): array
    {
        return $this->rows(
            'SELECT ocr.`id_order_cart_rule`, ocr.`id_cart_rule`, ocr.`id_order_invoice`, ocr.`name`, ocr.`value`, ocr.`value_tax_excl`, ocr.`free_shipping`'
            . ' FROM `' . _DB_PREFIX_ . 'order_cart_rule` ocr WHERE ocr.`id_order` = ' . (int) $idOrder . ' AND ocr.`deleted` = 0'
            . ' ORDER BY ocr.`id_order_cart_rule` ASC'
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function shipments(int $idOrder): array
    {
        return $this->rows(
            'SELECT oc.`id_order_carrier`, oc.`id_carrier`, c.`name` AS carrier, oc.`id_order_invoice`, oc.`weight`,'
            . ' oc.`shipping_cost_tax_excl`, oc.`shipping_cost_tax_incl`, oc.`tracking_number`, oc.`date_add`'
            . ' FROM `' . _DB_PREFIX_ . 'order_carrier` oc'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'carrier` c ON (c.`id_carrier` = oc.`id_carrier`)'
            . ' WHERE oc.`id_order` = ' . (int) $idOrder
            . ' ORDER BY oc.`id_order_carrier` ASC'
        );
    }

    /**
     * Status lines of the order, newest last, with whether their status sends an email.
     *
     * @return list<array<string, mixed>>
     */
    public function history(int $idOrder, int $idLang): array
    {
        return $this->rows(
            'SELECT oh.`id_order_history`, oh.`id_order_state`, oh.`date_add`, osl.`name`, osl.`template`, os.`send_email`'
            . ' FROM `' . _DB_PREFIX_ . 'order_history` oh'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'order_state` os ON (os.`id_order_state` = oh.`id_order_state`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'order_state_lang` osl ON (osl.`id_order_state` = oh.`id_order_state` AND osl.`id_lang` = ' . (int) $idLang . ')'
            . ' WHERE oh.`id_order` = ' . (int) $idOrder
            . ' ORDER BY oh.`date_add` ASC, oh.`id_order_history` ASC'
        );
    }

    /**
     * Shipping already refunded by credit slips, tax included, as the core caps a new refund with it.
     */
    public function shippingRefunded(int $idOrder): float
    {
        return (float) $this->db->getValue(
            'SELECT SUM(os.`total_shipping_tax_incl`) FROM `' . _DB_PREFIX_ . 'order_slip` os WHERE os.`id_order` = ' . (int) $idOrder
        );
    }

    /**
     * Addresses of the customer that an order may point to (not deleted).
     *
     * @return list<array<string, mixed>>
     */
    public function customerAddresses(int $idCustomer, int $idLang): array
    {
        return $this->rows(
            'SELECT a.`id_address`, a.`alias`, a.`firstname`, a.`lastname`, a.`company`, a.`address1`, a.`address2`, a.`postcode`,'
            . ' a.`city`, cl.`name` AS country'
            . ' FROM `' . _DB_PREFIX_ . 'address` a'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'country_lang` cl ON (cl.`id_country` = a.`id_country` AND cl.`id_lang` = ' . (int) $idLang . ')'
            . ' WHERE a.`id_customer` = ' . (int) $idCustomer . ' AND a.`deleted` = 0'
            . ' ORDER BY a.`id_address` ASC'
        );
    }

    /**
     * Active carriers of the shop that deliver the zone and accept one of the customer groups,
     * the choices the back office offers for an order.
     *
     * @param list<int> $groupIds
     *
     * @return list<array<string, mixed>>
     */
    public function carrierChoices(int $idShop, int $idZone, array $groupIds, int $idLang): array
    {
        if ([] === $groupIds) {
            return [];
        }

        return $this->rows(
            'SELECT DISTINCT c.`id_carrier`, c.`name`, cl.`delay`'
            . ' FROM `' . _DB_PREFIX_ . 'carrier` c'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'carrier_shop` cs ON (cs.`id_carrier` = c.`id_carrier` AND cs.`id_shop` = ' . (int) $idShop . ')'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'carrier_zone` cz ON (cz.`id_carrier` = c.`id_carrier` AND cz.`id_zone` = ' . (int) $idZone . ')'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'carrier_group` cg ON (cg.`id_carrier` = c.`id_carrier` AND cg.`id_group` IN (' . implode(',', array_map('intval', $groupIds)) . '))'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'carrier_lang` cl ON (cl.`id_carrier` = c.`id_carrier` AND cl.`id_lang` = ' . (int) $idLang . ' AND cl.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE c.`active` = 1 AND c.`deleted` = 0'
            . ' ORDER BY c.`position` ASC, c.`id_carrier` ASC'
        );
    }

    public function activeCurrencyId(string $isoCode, int $idShop): ?int
    {
        $id = (int) $this->db->getValue(
            'SELECT c.`id_currency` FROM `' . _DB_PREFIX_ . 'currency` c'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'currency_shop` cs ON (cs.`id_currency` = c.`id_currency` AND cs.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE c.`iso_code` = \'' . pSQL(strtoupper($isoCode)) . '\' AND c.`active` = 1 AND c.`deleted` = 0'
        );

        return $id > 0 ? $id : null;
    }

    public function lastCreditSlipId(int $idOrder): int
    {
        return (int) $this->db->getValue('SELECT MAX(`id_order_slip`) FROM `' . _DB_PREFIX_ . 'order_slip` WHERE `id_order` = ' . (int) $idOrder);
    }

    public function lastCartRuleIdOfCustomer(int $idCustomer): int
    {
        return (int) $this->db->getValue('SELECT MAX(`id_cart_rule`) FROM `' . _DB_PREFIX_ . 'cart_rule` WHERE `id_customer` = ' . (int) $idCustomer);
    }

    public function lastOrderCartRuleId(int $idOrder): int
    {
        return (int) $this->db->getValue('SELECT MAX(`id_order_cart_rule`) FROM `' . _DB_PREFIX_ . 'order_cart_rule` WHERE `id_order` = ' . (int) $idOrder);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function cartRuleCode(int $idCartRule): ?array
    {
        $row = $this->db->getRow(
            'SELECT cr.`id_cart_rule`, cr.`code`, cr.`reduction_amount`, cr.`reduction_tax` FROM `' . _DB_PREFIX_ . 'cart_rule` cr'
            . ' WHERE cr.`id_cart_rule` = ' . (int) $idCartRule
        );

        return is_array($row) ? $row : null;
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
