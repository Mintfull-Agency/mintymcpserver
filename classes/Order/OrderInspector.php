<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

use Mintfull\MintyMcpServer\Support\Money;

/**
 * Reads the state of an order through the core methods the back office relies on
 * (Order::hasBeenPaid(), hasBeenDelivered()...), so that modules hooked on
 * actionOrderHasBeenDelivered / actionOrderHasBeenShipped are honoured.
 */
class OrderInspector
{
    /**
     * @return array<string, mixed>|null null when the order does not exist
     */
    public function facts(int $idOrder): ?array
    {
        $order = new \Order($idOrder);
        if (!\Validate::isLoadedObject($order)) {
            return null;
        }

        $customer = new \Customer((int) $order->id_customer);
        $state = new \OrderState((int) $order->current_state, (int) $order->id_lang);

        return [
            'id_order' => (int) $order->id,
            'reference' => (string) $order->reference,
            'id_shop' => (int) $order->id_shop,
            'id_lang' => (int) $order->id_lang,
            'id_customer' => (int) $order->id_customer,
            'id_currency' => (int) $order->id_currency,
            'currency' => (string) \Currency::getIsoCodeById((int) $order->id_currency),
            'id_carrier' => (int) $order->id_carrier,
            'id_address_delivery' => (int) $order->id_address_delivery,
            'id_address_invoice' => (int) $order->id_address_invoice,
            'current_state' => (int) $order->current_state,
            'state_name' => (string) $state->name,
            'valid' => (bool) $order->valid,
            'paid' => (bool) $order->hasBeenPaid(),
            'has_payments' => $order->hasPayments(),
            'shipped' => (bool) $order->hasBeenShipped(),
            'delivered' => (bool) $order->hasBeenDelivered(),
            'has_invoice' => $order->hasInvoice(),
            // The back office takes refund amounts in the price display mode of the customer's default group.
            'refund_tax_included' => PS_TAX_INC === (int) \Group::getPriceDisplayMethod((int) $customer->id_default_group),
            'total_discounts' => Money::round($order->total_discounts),
            'total_paid_real' => Money::round($order->total_paid_real),
            'totals' => self::totals($order),
        ];
    }

    /**
     * @return array<string, float>
     */
    public static function totals(\Order $order): array
    {
        return [
            'products_tax_excl' => Money::round($order->total_products),
            'products_tax_incl' => Money::round($order->total_products_wt),
            'discounts_tax_incl' => Money::round($order->total_discounts_tax_incl),
            'shipping_tax_excl' => Money::round($order->total_shipping_tax_excl),
            'shipping_tax_incl' => Money::round($order->total_shipping_tax_incl),
            'paid_tax_excl' => Money::round($order->total_paid_tax_excl),
            'paid_tax_incl' => Money::round($order->total_paid_tax_incl),
        ];
    }

    /**
     * Zone of the delivery address and groups of the customer: what decides the carriers an order may use.
     *
     * @return array{id_zone: int, groups: list<int>}
     */
    public function deliveryScope(int $idAddressDelivery, int $idCustomer): array
    {
        return [
            'id_zone' => (int) \Address::getZoneById($idAddressDelivery),
            'groups' => array_values(array_map('intval', \Customer::getGroupsStatic($idCustomer))),
        ];
    }

    /**
     * Tax rate (percent) of an order line, as recorded when the order was placed.
     */
    public function lineTaxRate(int $idOrderDetail): float
    {
        return (float) (new \OrderDetail($idOrderDetail))->getTaxCalculator()->getTotalRate();
    }

    /**
     * Tax rate (percent) a product gets for an address of the order.
     */
    public function productTaxRate(int $idProduct, int $idAddress): float
    {
        return (float) \Tax::getProductTaxRate($idProduct, $idAddress);
    }

    /**
     * A product as the order page search finds it: one sold by the shop of the order.
     *
     * @return array{exists: bool, has_combinations: bool, combination_ok: bool, name: string}
     */
    public function product(int $idProduct, int $idProductAttribute, int $idLang, int $idShop): array
    {
        $product = new \Product($idProduct, false, $idLang, $idShop);
        if (!\Validate::isLoadedObject($product) || !$product->isAssociatedToShop($idShop)) {
            return ['exists' => false, 'has_combinations' => false, 'combination_ok' => false, 'name' => ''];
        }
        $combinationOk = 0 === $idProductAttribute
            || (int) (new \Combination($idProductAttribute))->id_product === $idProduct;

        return [
            'exists' => true,
            'has_combinations' => (bool) $product->hasCombinations(),
            'combination_ok' => $combinationOk,
            'name' => (string) $product->name,
        ];
    }
}
