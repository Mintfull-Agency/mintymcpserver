<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

use Mintfull\MintyMcpServer\Support\Money;

/**
 * What can be done with an order right now (the buttons the order page shows) with the
 * identifiers each action needs, and the documents of the order.
 */
class OrderDetailsReader
{
    public function __construct(
        private readonly OrderLocator $locator,
        private readonly OrderEditRepository $repository,
        private readonly CoreOrderCommands $core,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function editOptions(int $idOrder, int $idShop, int $idLang, bool $revealPersonalData): array
    {
        $facts = $this->locator->read($idOrder, $idShop);
        $orderShop = (int) $facts['id_shop'];
        $returnsEnabled = 1 === (int) \Configuration::get('PS_ORDER_RETURN', null, null, $orderShop);
        $invoicesEnabled = (bool) \Configuration::get('PS_INVOICE', null, null, $orderShop);
        $paid = $facts['paid'] || $facts['has_payments'];
        $taxIncluded = (bool) $facts['refund_tax_included'];
        $canEditLines = $this->core->canEditLines();

        return [
            'id_order' => $idOrder,
            'reference' => $facts['reference'],
            'currency' => $facts['currency'],
            'status' => ['id_order_state' => $facts['current_state'], 'name' => $facts['state_name']],
            'paid' => (bool) $facts['paid'],
            'has_payments' => (bool) $facts['has_payments'],
            'shipped' => (bool) $facts['shipped'],
            'delivered' => (bool) $facts['delivered'],
            'has_invoice' => (bool) $facts['has_invoice'],
            'merchandise_returns_enabled' => $returnsEnabled,
            'refund_amounts_tax_included' => $taxIncluded,
            'shipping_refundable' => OrderRefunder::refundableShipping($facts, $this->repository->shippingRefunded($idOrder)),
            'has_order_discounts' => $facts['total_discounts'] > 0,
            'available_actions' => [
                'order_refund_partial' => $paid,
                'order_refund_standard' => $returnsEnabled && $paid && !$facts['delivered'],
                'order_return_products' => $returnsEnabled && $facts['delivered'],
                'order_cancel_products' => $returnsEnabled && !$paid && !$facts['delivered'],
                'order_add_product' => $canEditLines && !$facts['shipped'],
                'order_update_product' => $canEditLines && !$facts['delivered'],
                'order_delete_product' => $canEditLines && !$facts['delivered'],
                'order_generate_invoice' => $invoicesEnabled && !$facts['has_invoice'],
            ],
            'lines' => array_map(static fn (array $line): array => self::line($line), $this->repository->lines($idOrder)),
            'discounts' => array_map(static fn (array $row): array => [
                'id_order_cart_rule' => (int) $row['id_order_cart_rule'],
                'id_cart_rule' => (int) $row['id_cart_rule'],
                'name' => (string) $row['name'],
                'value_tax_incl' => Money::round($row['value']),
                'value_tax_excl' => Money::round($row['value_tax_excl']),
                'free_shipping' => (bool) $row['free_shipping'],
                'id_order_invoice' => (int) $row['id_order_invoice'] ?: null,
            ], $this->repository->discounts($idOrder)),
            'shipments' => array_map(static fn (array $row): array => [
                'id_order_carrier' => (int) $row['id_order_carrier'],
                'id_carrier' => (int) $row['id_carrier'],
                'carrier' => (string) $row['carrier'],
                'weight' => round((float) $row['weight'], 3),
                'shipping_tax_incl' => Money::round($row['shipping_cost_tax_incl']),
                'shipping_tax_excl' => Money::round($row['shipping_cost_tax_excl']),
                'id_order_invoice' => (int) $row['id_order_invoice'] ?: null,
            ] + ($revealPersonalData ? ['tracking_number' => (string) $row['tracking_number']] : []), $this->repository->shipments($idOrder)),
            'invoices' => array_values(array_map(
                static fn (array $row): array => ['id_order_invoice' => (int) $row['id_order_invoice'], 'number' => (int) $row['number']],
                array_filter($this->repository->invoices($idOrder), static fn (array $row): bool => (int) $row['number'] > 0)
            )),
            'history' => array_map(static fn (array $row): array => [
                'id_order_history' => (int) $row['id_order_history'],
                'id_order_state' => (int) $row['id_order_state'],
                'status' => (string) $row['name'],
                'date' => (string) $row['date_add'],
                'sends_email' => (bool) $row['send_email'],
            ], $this->repository->history($idOrder, $idLang)),
            'totals' => $facts['totals'],
            'note' => $canEditLines ? null : 'This PrestaShop version edits order lines together with their shipments: add, change or remove products in the back office.',
        ];
    }

    /**
     * Without personal_data.read, the invoice notes (free text that may name the customer) and the
     * payment transaction ids (bank or payer references) are left out: only their presence is told.
     *
     * @return array<string, mixed>
     */
    public function documents(int $idOrder, int $idShop, int $idLang, bool $revealPersonalData): array
    {
        $facts = $this->locator->read($idOrder, $idShop);
        $orderShop = (int) $facts['id_shop'];
        $invoicePrefix = (string) \Configuration::get('PS_INVOICE_PREFIX', $idLang, null, $orderShop);
        $deliveryPrefix = (string) \Configuration::get('PS_DELIVERY_PREFIX', $idLang, null, $orderShop);
        $slipPrefix = (string) \Configuration::get('PS_CREDIT_SLIP_PREFIX', $idLang, null, $orderShop);
        $invoices = $this->repository->invoices($idOrder);

        $invoiceRows = array_filter($invoices, static fn (array $row): bool => (int) $row['number'] > 0);
        $deliveryRows = array_filter($invoices, static fn (array $row): bool => (int) $row['delivery_number'] > 0);

        return [
            'id_order' => $idOrder,
            'reference' => $facts['reference'],
            'currency' => $facts['currency'],
            'personal_data_masked' => !$revealPersonalData,
            'invoices' => array_values(array_map(static fn (array $row): array => [
                'id_order_invoice' => (int) $row['id_order_invoice'],
                'number' => $invoicePrefix . sprintf('%06d', (int) $row['number']),
                'date' => (string) $row['date_add'],
                'total_paid_tax_excl' => Money::round($row['total_paid_tax_excl']),
                'total_paid_tax_incl' => Money::round($row['total_paid_tax_incl']),
                'has_note' => '' !== (string) $row['note'],
            ] + ($revealPersonalData ? ['note' => (string) $row['note']] : []), $invoiceRows)),
            'delivery_slips' => array_values(array_map(static fn (array $row): array => [
                'id_order_invoice' => (int) $row['id_order_invoice'],
                'number' => $deliveryPrefix . sprintf('%06d', (int) $row['delivery_number']),
                'date' => (string) $row['delivery_date'],
            ], $deliveryRows)),
            'credit_slips' => array_map(static fn (array $row): array => [
                'id_order_slip' => (int) $row['id_order_slip'],
                'number' => $slipPrefix . sprintf('%06d', (int) $row['id_order_slip']),
                'date' => (string) $row['date_add'],
                'products_tax_excl' => Money::round($row['total_products_tax_excl']),
                'products_tax_incl' => Money::round($row['total_products_tax_incl']),
                'shipping_tax_excl' => Money::round($row['total_shipping_tax_excl']),
                'shipping_tax_incl' => Money::round($row['total_shipping_tax_incl']),
                'amount' => Money::round($row['amount']),
                'partial' => (bool) $row['partial'],
            ], $this->repository->creditSlips($idOrder)),
            'payments' => array_map(static fn (array $row): array => [
                'id_order_payment' => (int) $row['id_order_payment'],
                'date' => (string) $row['date_add'],
                'payment_method' => (string) $row['payment_method'],
                'amount' => Money::round($row['amount']),
                'currency' => (string) $row['currency'],
                'has_transaction_id' => '' !== (string) $row['transaction_id'],
            ] + ($revealPersonalData ? ['transaction_id' => (string) $row['transaction_id']] : []), $this->repository->payments((string) $facts['reference'])),
            'note' => 'PDF files are not returned: open them from the back office (Orders > order > Documents).',
        ];
    }

    /**
     * @param array<string, mixed> $line
     *
     * @return array<string, mixed>
     */
    public static function line(array $line): array
    {
        $quantity = (int) $line['product_quantity'];
        $refunded = (int) $line['product_quantity_refunded'];
        $returned = (int) $line['product_quantity_return'];

        return [
            'id_order_detail' => (int) $line['id_order_detail'],
            'id_product' => (int) $line['product_id'],
            'id_product_attribute' => (int) $line['product_attribute_id'],
            'name' => (string) $line['product_name'],
            'reference' => (string) $line['product_reference'],
            'quantity' => $quantity,
            'quantity_refunded' => $refunded,
            'quantity_returned' => $returned,
            'quantity_refundable' => max(0, $quantity - $refunded - $returned),
            'unit_price_tax_excl' => Money::round($line['unit_price_tax_excl']),
            'unit_price_tax_incl' => Money::round($line['unit_price_tax_incl']),
            'id_order_invoice' => (int) $line['id_order_invoice'] ?: null,
        ];
    }
}
