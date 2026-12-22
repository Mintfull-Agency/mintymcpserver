<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Service;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Repository\OrderRepository;
use Mintfull\MintyMcpServer\Support\Money;
use Mintfull\MintyMcpServer\Support\PersonalDataMasker;

/**
 * Read-only access to orders. Customer identity and addresses follow the personal data rule.
 */
class OrderService
{
    public function __construct(private readonly OrderRepository $orders)
    {
    }

    /**
     * @param array{date_from?: ?string, date_to?: ?string, id_order_state?: ?int, id_customer?: ?int, reference?: ?string, valid?: ?bool, payment?: ?string, id_cart_rule?: ?int} $filters
     *
     * @return array<string, mixed>
     */
    public function search(array $filters, int $idShop, int $idLang, int $limit, int $offset, string $sort, bool $revealPersonalData): array
    {
        $result = $this->orders->search($filters, $idShop, $idLang, $limit, $offset, $sort);

        return [
            'total' => $result['total'],
            'limit' => $limit,
            'offset' => $offset,
            'personal_data_masked' => !$revealPersonalData,
            'orders' => array_map(static fn (array $row): array => [
                'id_order' => (int) $row['id_order'],
                'reference' => (string) $row['reference'],
                'date' => (string) $row['date_add'],
                'customer' => [
                    'id_customer' => (int) $row['id_customer'],
                    'name' => PersonalDataMasker::fullName((string) $row['firstname'], (string) $row['lastname'], $revealPersonalData),
                    'email' => $revealPersonalData ? (string) $row['email'] : PersonalDataMasker::email((string) $row['email']),
                ],
                'total_paid_tax_incl' => Money::round($row['total_paid_tax_incl']),
                'total_paid_tax_excl' => Money::round($row['total_paid_tax_excl']),
                'total_products_tax_excl' => Money::round($row['total_products']),
                'total_shipping_tax_incl' => Money::round($row['total_shipping_tax_incl']),
                'total_discounts_tax_incl' => Money::round($row['total_discounts_tax_incl']),
                'currency' => (string) $row['currency'],
                'payment' => (string) $row['payment'],
                'id_order_state' => (int) $row['current_state'],
                'state' => (string) $row['state'],
                'valid' => (bool) $row['valid'],
            ], $result['rows']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(?int $idOrder, ?string $reference, int $idShop, int $idLang, bool $revealPersonalData): array
    {
        $sameReference = [];
        if (null === $idOrder) {
            if (null === $reference || '' === trim($reference)) {
                throw new InvalidArgumentsException('Pass either id_order or reference.');
            }
            $ids = $this->orders->idsByReference(trim($reference), $idShop);
            if ([] === $ids) {
                throw new NotFoundException(sprintf('No order with reference %s in this shop.', $reference));
            }
            $idOrder = $ids[0];
            $sameReference = array_slice($ids, 1);
        }

        if (!$this->orders->isVisibleInShop($idOrder, $idShop)) {
            throw new NotFoundException(sprintf('Order #%d does not exist in this shop.', $idOrder));
        }

        $order = new \Order($idOrder);
        if (!\Validate::isLoadedObject($order)) {
            throw new NotFoundException(sprintf('Order #%d does not exist.', $idOrder));
        }

        $customer = new \Customer((int) $order->id_customer);
        $currency = new \Currency((int) $order->id_currency);
        $deliveryAddress = new \Address((int) $order->id_address_delivery, $idLang);
        $invoiceAddress = new \Address((int) $order->id_address_invoice, $idLang);
        $shipping = $this->orders->shipping($idOrder);
        $state = new \OrderState((int) $order->current_state, $idLang);

        $data = [
            'id_order' => (int) $order->id,
            'reference' => (string) $order->reference,
            'other_orders_with_same_reference' => $sameReference,
            'date' => (string) $order->date_add,
            'personal_data_masked' => !$revealPersonalData,
            'state' => ['id_order_state' => (int) $order->current_state, 'name' => (string) $state->name],
            'valid' => (bool) $order->valid,
            'payment' => (string) $order->payment,
            'currency' => (string) $currency->iso_code,
            'customer' => [
                'id_customer' => (int) $customer->id,
                'name' => PersonalDataMasker::fullName((string) $customer->firstname, (string) $customer->lastname, $revealPersonalData),
                'email' => $revealPersonalData ? (string) $customer->email : PersonalDataMasker::email((string) $customer->email),
                'is_guest' => (bool) $customer->is_guest,
            ],
            'totals' => [
                'products_tax_excl' => Money::round($order->total_products),
                'products_tax_incl' => Money::round($order->total_products_wt),
                'discounts_tax_excl' => Money::round($order->total_discounts_tax_excl),
                'discounts_tax_incl' => Money::round($order->total_discounts_tax_incl),
                'shipping_tax_excl' => Money::round($order->total_shipping_tax_excl),
                'shipping_tax_incl' => Money::round($order->total_shipping_tax_incl),
                'wrapping_tax_incl' => Money::round($order->total_wrapping_tax_incl),
                'paid_tax_excl' => Money::round($order->total_paid_tax_excl),
                'paid_tax_incl' => Money::round($order->total_paid_tax_incl),
                'paid_real' => Money::round($order->total_paid_real),
            ],
            'lines' => array_map(static fn (array $line): array => [
                'id_product' => (int) $line['product_id'],
                'id_product_attribute' => (int) $line['product_attribute_id'],
                'name' => (string) $line['product_name'],
                'reference' => (string) $line['product_reference'],
                'ean13' => (string) $line['product_ean13'],
                'quantity' => (int) $line['product_quantity'],
                'quantity_refunded' => (int) $line['product_quantity_refunded'],
                'quantity_returned' => (int) $line['product_quantity_return'],
                'unit_price_tax_excl' => Money::round($line['unit_price_tax_excl']),
                'unit_price_tax_incl' => Money::round($line['unit_price_tax_incl']),
                'total_tax_excl' => Money::round($line['total_price_tax_excl']),
                'total_tax_incl' => Money::round($line['total_price_tax_incl']),
            ], $this->orders->lines($idOrder)),
            'cart_rules' => array_map(static fn (array $rule): array => [
                'id_cart_rule' => (int) $rule['id_cart_rule'],
                'name' => (string) $rule['name'],
                'value_tax_incl' => Money::round($rule['value']),
                'value_tax_excl' => Money::round($rule['value_tax_excl']),
                'free_shipping' => (bool) $rule['free_shipping'],
            ], $this->orders->cartRules($idOrder)),
            'shipping' => [
                'carrier' => (string) ($shipping['carrier'] ?? ''),
                'delivery_country' => (string) $deliveryAddress->country,
            ],
            'invoice' => [
                'number' => (int) $order->invoice_number,
                'date' => '0000-00-00 00:00:00' === $order->invoice_date ? null : (string) $order->invoice_date,
            ],
            'history' => array_map(static fn (array $row): array => [
                'date' => (string) $row['date_add'],
                'id_order_state' => (int) $row['id_order_state'],
                'state' => (string) $row['state'],
            ], $this->orders->history($idOrder, $idLang)),
        ];

        if ($revealPersonalData) {
            $data['delivery_address'] = self::address($deliveryAddress);
            $data['invoice_address'] = self::address($invoiceAddress);
            $data['gift_message'] = (string) $order->gift_message;
            // Public carrier tracking pages reveal the delivery address area.
            $data['shipping']['tracking_number'] = (string) ($shipping['tracking_number'] ?? '');
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function states(int $idLang): array
    {
        return [
            'order_states' => array_map(static fn (array $row): array => [
                'id_order_state' => (int) $row['id_order_state'],
                'name' => (string) $row['name'],
                'paid' => (bool) $row['paid'],
                'shipped' => (bool) $row['shipped'],
                'delivered' => (bool) $row['delivery'],
                'counts_as_valid' => (bool) $row['logable'],
            ], $this->orders->states($idLang)),
        ];
    }

    /**
     * @return array<string, string>|null
     */
    private static function address(\Address $address): ?array
    {
        if (!\Validate::isLoadedObject($address)) {
            return null;
        }

        return [
            'firstname' => (string) $address->firstname,
            'lastname' => (string) $address->lastname,
            'company' => (string) $address->company,
            'address1' => (string) $address->address1,
            'address2' => (string) $address->address2,
            'postcode' => (string) $address->postcode,
            'city' => (string) $address->city,
            'country' => (string) $address->country,
            'phone' => (string) $address->phone,
            'phone_mobile' => (string) $address->phone_mobile,
            'vat_number' => (string) $address->vat_number,
        ];
    }
}
