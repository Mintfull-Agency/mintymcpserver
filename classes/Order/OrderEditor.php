<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Pricing\GuardedCall;
use Mintfull\MintyMcpServer\Pricing\LimitBreach;
use Mintfull\MintyMcpServer\Pricing\PriceGuard;
use Mintfull\MintyMcpServer\Pricing\PriceReader;
use Mintfull\MintyMcpServer\Support\DryRun;
use Mintfull\MintyMcpServer\Support\Money;

/**
 * Edits an order as the back-office order page does: carrier, addresses, payments, product
 * lines, discounts, invoice and status email. Every check the page makes is made first, so that
 * nothing is written when one fails; the change itself is run by the core handler.
 */
class OrderEditor
{
    public const DISCOUNT_TYPES = ['percent', 'amount_tax_incl', 'free_shipping'];

    public function __construct(
        private readonly OrderLocator $locator,
        private readonly OrderEditRepository $repository,
        private readonly CoreOrderCommands $core,
        private readonly OrderTextValidator $texts,
        private readonly PriceGuard $guard,
        private readonly PriceReader $prices,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function setCarrier(int $idOrder, int $idCarrier, ?int $idOrderCarrier, int $idShop, int $idLang, \Employee $employee): array
    {
        $facts = $this->locator->forWrite($idOrder, $idShop, $employee);
        $shipments = $this->repository->shipments($idOrder);
        if ([] === $shipments) {
            throw new ConflictException('This order has no shipment, so it has no carrier to change.', 'Virtual orders are not shipped.');
        }

        $shipment = $this->pickShipment($shipments, $idOrderCarrier);
        $previous = ['id_carrier' => (int) $shipment['id_carrier'], 'name' => (string) $shipment['carrier']];
        if ($previous['id_carrier'] === $idCarrier) {
            return ['changed' => false, 'reason' => 'The shipment already uses this carrier.', 'id_order' => $idOrder, 'carrier' => $previous];
        }

        $scope = $this->locator->inspector()->deliveryScope((int) $facts['id_address_delivery'], (int) $facts['id_customer']);
        $choices = $this->repository->carrierChoices((int) $facts['id_shop'], $scope['id_zone'], $scope['groups'], $idLang);
        $chosen = null;
        foreach ($choices as $choice) {
            if ((int) $choice['id_carrier'] === $idCarrier) {
                $chosen = ['id_carrier' => $idCarrier, 'name' => (string) $choice['name']];
            }
        }
        if (null === $chosen) {
            throw new InvalidArgumentsException(
                sprintf('Carrier #%d cannot deliver this order (zone of the delivery address, customer groups, shop). Carriers it can use: %s.', $idCarrier, self::describe($choices, 'id_carrier', 'name')),
                'Pick one of these carriers.',
                ['id_carrier' => 'not available for this order']
            );
        }

        // The core handler then writes the given tracking number on the order's first shipment
        // (Order::getIdOrderCarrier()): giving back that one's number leaves it unchanged, without email.
        $this->core->changeCarrier($idOrder, (int) $shipment['id_order_carrier'], $idCarrier, (string) $shipments[0]['tracking_number']);

        return [
            'changed' => true,
            'id_order' => $idOrder,
            'id_order_carrier' => (int) $shipment['id_order_carrier'],
            'previous_carrier' => $previous,
            'carrier' => $chosen,
            'previous_totals' => $facts['totals'],
            'totals' => $this->totalsAfter($idOrder),
            'currency' => $facts['currency'],
            'note' => 'Shipping cost and totals were recomputed by PrestaShop. No email was sent to the customer.',
        ];
    }

    /**
     * @param 'delivery'|'invoice' $type
     *
     * @return array<string, mixed>
     */
    public function setAddress(int $idOrder, string $type, int $idAddress, int $idShop, int $idLang, \Employee $employee, bool $revealPersonalData): array
    {
        $facts = $this->locator->forWrite($idOrder, $idShop, $employee);
        $current = (int) ('delivery' === $type ? $facts['id_address_delivery'] : $facts['id_address_invoice']);
        $addresses = $this->repository->customerAddresses((int) $facts['id_customer'], $idLang);

        $chosen = null;
        foreach ($addresses as $address) {
            if ((int) $address['id_address'] === $idAddress) {
                $chosen = $address;
            }
        }
        if (null === $chosen) {
            // Error messages are written to the audit log: ids and countries only, never the address itself.
            $list = array_map(static fn (array $address): string => sprintf('#%d (%s)', (int) $address['id_address'], (string) $address['country']), $addresses);
            throw new InvalidArgumentsException(
                sprintf('Address #%d is not an address of the customer of this order. Their addresses: %s.', $idAddress, [] === $list ? 'none' : implode(', ', $list)),
                sprintf('Pick one of these addresses (address_list with id_customer=%d shows them), or create one first (address_create).', (int) $facts['id_customer']),
                ['id_address' => 'not an address of this customer']
            );
        }
        if ($current === $idAddress) {
            return ['changed' => false, 'reason' => sprintf('The order already uses this %s address.', $type), 'id_order' => $idOrder];
        }

        if ('delivery' === $type) {
            $this->core->changeDeliveryAddress($idOrder, $idAddress);
        } else {
            $this->core->changeInvoiceAddress($idOrder, $idAddress);
        }

        return [
            'changed' => true,
            'id_order' => $idOrder,
            'address_type' => $type,
            'previous_id_address' => $current,
            'address' => self::address($chosen, $revealPersonalData),
            'personal_data_masked' => !$revealPersonalData,
            'previous_totals' => $facts['totals'],
            'totals' => $this->totalsAfter($idOrder),
            'currency' => $facts['currency'],
            'note' => 'Taxes and totals were recomputed by PrestaShop for the new address.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function addPayment(
        int $idOrder,
        float $amount,
        string $method,
        ?string $currencyIso,
        ?string $date,
        ?string $transactionId,
        ?int $idOrderInvoice,
        int $idShop,
        \Employee $employee,
        bool $dryRun = false,
    ): array {
        $method = trim($method);
        if ('' === $method || !$this->texts->isName($method)) {
            throw new InvalidArgumentsException('The payment method contains forbidden characters (< > = { }).', 'Use the name of the payment module, e.g. "Bank transfer".', ['payment_method' => 'invalid']);
        }

        $facts = $this->locator->forWrite($idOrder, $idShop, $employee);
        $idCurrency = (int) $facts['id_currency'];
        if (null !== $currencyIso && strtoupper($currencyIso) !== $facts['currency']) {
            $idCurrency = $this->repository->activeCurrencyId($currencyIso, (int) $facts['id_shop']) ?? throw new InvalidArgumentsException(
                sprintf('"%s" is not an active currency of this shop.', $currencyIso),
                sprintf('Leave currency out to use the order currency (%s).', $facts['currency']),
                ['currency' => 'unknown or inactive']
            );
        }

        $idOrderInvoice = $facts['has_invoice'] ? $this->invoiceForPayment($idOrder, $idOrderInvoice) : null;
        if ($dryRun) {
            $remaining = max(0.0, Money::round($facts['totals']['paid_tax_incl'] - $facts['total_paid_real']));
            // Only comparable in the order currency.
            $overpaid = $idCurrency === (int) $facts['id_currency'] && Money::round($amount) > $remaining;

            return [
                'dry_run' => true,
                'id_order' => $idOrder,
                'amount' => Money::round($amount),
                'currency' => null === $currencyIso ? $facts['currency'] : strtoupper($currencyIso),
                'payment_method' => $method,
                'id_order_invoice' => $idOrderInvoice,
                'total_paid_real' => $facts['total_paid_real'],
                'total_paid_tax_incl' => $facts['totals']['paid_tax_incl'],
                'remaining' => $remaining,
                'order_currency' => $facts['currency'],
                'note' => ($overpaid ? sprintf('The amount is above what is left to pay (%.2f %s): check it with the user. ', $remaining, $facts['currency']) : '')
                    . 'Nothing was recorded; remaining is what the order still owes before this payment, in order_currency. '
                    . 'A payment recorded twice is counted twice. ' . DryRun::CONFIRM,
            ];
        }
        $this->core->addPayment(
            $idOrder,
            $date ?? date('Y-m-d H:i:s'),
            $method,
            number_format($amount, 6, '.', ''),
            $idCurrency,
            (int) $employee->id,
            $idOrderInvoice,
            $transactionId
        );

        $after = $this->locator->inspector()->facts($idOrder) ?? $facts;

        return [
            'added' => true,
            'id_order' => $idOrder,
            'amount' => Money::round($amount),
            'currency' => null === $currencyIso ? $facts['currency'] : strtoupper($currencyIso),
            'payment_method' => $method,
            'id_order_invoice' => $idOrderInvoice,
            'total_paid_real' => $after['total_paid_real'],
            'total_paid_tax_incl' => $after['totals']['paid_tax_incl'],
            'remaining' => max(0.0, Money::round($after['totals']['paid_tax_incl'] - $after['total_paid_real'])),
            'order_currency' => $facts['currency'],
            'note' => 'The order status was not changed: set it with order_update when the order is fully paid.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function addProduct(
        int $idOrder,
        int $idProduct,
        int $idProductAttribute,
        int $quantity,
        ?float $priceTaxExcl,
        ?float $priceTaxIncl,
        ?int $idOrderInvoice,
        bool $freeShipping,
        int $idShop,
        \Employee $employee,
        ?GuardedCall $call = null,
    ): array {
        $this->assertLinesEditable();
        $facts = $this->locator->forWrite($idOrder, $idShop, $employee);
        if ($facts['shipped']) {
            throw new ConflictException('This order has been shipped: products cannot be added to it any more.', 'Create a new order for the extra products (order_create).');
        }

        $product = $this->locator->inspector()->product($idProduct, $idProductAttribute, (int) $facts['id_lang'], (int) $facts['id_shop']);
        if (!$product['exists']) {
            throw new NotFoundException(sprintf('Product #%d does not exist in the shop of this order.', $idProduct), 'Find it with products_search.');
        }
        if ($product['has_combinations'] && 0 === $idProductAttribute) {
            throw new InvalidArgumentsException(sprintf('Product #%d "%s" has combinations: choose one.', $idProduct, $product['name']), 'Pass id_product_attribute (see product_get).', ['id_product_attribute' => 'required']);
        }
        if (!$product['combination_ok']) {
            throw new InvalidArgumentsException(sprintf('Combination #%d is not a combination of product #%d.', $idProductAttribute, $idProduct), 'Pick one of the combinations listed by product_get.', ['id_product_attribute' => 'not of this product']);
        }

        if ($facts['has_invoice']) {
            if (null !== $idOrderInvoice) {
                $this->assertInvoiceOfOrder($idOrder, $idOrderInvoice);
                if ($freeShipping) {
                    throw new InvalidArgumentsException('free_shipping only applies when the product goes to a new invoice.', 'Leave id_order_invoice out, or free_shipping.', ['free_shipping' => 'only with a new invoice']);
                }
            }
        } elseif (null !== $idOrderInvoice || $freeShipping) {
            throw new InvalidArgumentsException('This order has no invoice yet: id_order_invoice and free_shipping do not apply.', 'Leave them out.', ['id_order_invoice' => 'order without invoice']);
        }

        foreach ($this->repository->lines($idOrder) as $line) {
            if ((int) $line['product_id'] === $idProduct && (int) $line['product_attribute_id'] === $idProductAttribute
                && (!$facts['has_invoice'] || null === $idOrderInvoice || (int) $line['id_order_invoice'] === $idOrderInvoice)) {
                throw new ConflictException(
                    sprintf('This product is already in the order (line #%d).', (int) $line['id_order_detail']),
                    'Change its quantity with order_update_product instead.'
                );
            }
        }

        [$excl, $incl] = $this->prices($priceTaxExcl, $priceTaxIncl, fn (): float => $this->locator->inspector()->productTaxRate($idProduct, self::taxAddress($facts)));
        $breaches = array_values(array_filter([$this->unitPriceBreach(
            $facts,
            $idProduct,
            $idProductAttribute,
            $quantity,
            $excl,
            sprintf('the unit price of product #%d%s on order #%d', $idProduct, $idProductAttribute > 0 ? sprintf(' (combination #%d)', $idProductAttribute) : '', $idOrder)
        )]));
        $this->enforceLimits($breaches, $call);
        $this->core->addProduct($idOrder, $idProduct, $idProductAttribute, $incl, $excl, $quantity, $idOrderInvoice, $freeShipping);

        $added = null;
        foreach ($this->repository->lines($idOrder) as $line) {
            if ((int) $line['product_id'] === $idProduct && (int) $line['product_attribute_id'] === $idProductAttribute) {
                $added = OrderDetailsReader::line($line);
            }
        }

        return [
            'added' => true,
            'id_order' => $idOrder,
            'line' => $added,
            'previous_totals' => $facts['totals'],
            'totals' => $this->totalsAfter($idOrder),
            'currency' => $facts['currency'],
        ] + PriceGuard::report($breaches, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function updateProduct(
        int $idOrder,
        int $idOrderDetail,
        ?int $quantity,
        ?float $priceTaxExcl,
        ?float $priceTaxIncl,
        ?int $idOrderInvoice,
        int $idShop,
        \Employee $employee,
        ?GuardedCall $call = null,
    ): array {
        if (null === $quantity && null === $priceTaxExcl && null === $priceTaxIncl && null === $idOrderInvoice) {
            throw new InvalidArgumentsException('Nothing to change.', 'Pass quantity, unit_price_tax_excl, unit_price_tax_incl or id_order_invoice.');
        }
        if (0 === $quantity) {
            throw new InvalidArgumentsException('A quantity of 0 removes the line.', 'Use order_delete_product to remove it.', ['quantity' => 'must be at least 1']);
        }
        $this->assertLinesEditable();
        $facts = $this->locator->forWrite($idOrder, $idShop, $employee);
        if ($facts['delivered']) {
            throw new ConflictException('This order has been delivered: its products cannot be changed any more.', 'Use order_return_products or order_refund_partial instead.');
        }
        $line = $this->line($idOrder, $idOrderDetail);
        if (null !== $idOrderInvoice) {
            $this->assertInvoiceOfOrder($idOrder, $idOrderInvoice);
        }

        if (null === $priceTaxExcl && null === $priceTaxIncl) {
            [$excl, $incl] = [(float) $line['unit_price_tax_excl'], (float) $line['unit_price_tax_incl']];
        } else {
            [$excl, $incl] = $this->prices($priceTaxExcl, $priceTaxIncl, fn (): float => $this->locator->inspector()->lineTaxRate($idOrderDetail));
        }
        $newQuantity = $quantity ?? (int) $line['product_quantity'];
        $currentInvoice = (int) $line['id_order_invoice'] ?: null;

        $changes = [];
        if ($newQuantity !== (int) $line['product_quantity']) {
            $changes[] = ['field' => 'quantity', 'old' => (int) $line['product_quantity'], 'new' => $newQuantity];
        }
        if (abs($excl - (float) $line['unit_price_tax_excl']) > 0.000001) {
            $changes[] = ['field' => 'unit_price_tax_excl', 'old' => Money::round($line['unit_price_tax_excl']), 'new' => Money::round($excl)];
            $changes[] = ['field' => 'unit_price_tax_incl', 'old' => Money::round($line['unit_price_tax_incl']), 'new' => Money::round($incl)];
        }
        if (null !== $idOrderInvoice && $idOrderInvoice !== $currentInvoice) {
            $changes[] = ['field' => 'id_order_invoice', 'old' => $currentInvoice, 'new' => $idOrderInvoice];
        }
        if ([] === $changes) {
            return ['changed' => false, 'reason' => 'The line already has these values.', 'id_order' => $idOrder, 'line' => OrderDetailsReader::line($line)];
        }

        $breaches = [];
        // A line whose price goes up gets no new discount, however low it was.
        if ($excl < (float) $line['unit_price_tax_excl'] - 0.000001) {
            $breaches = array_values(array_filter([$this->unitPriceBreach(
                $facts,
                (int) $line['product_id'],
                (int) $line['product_attribute_id'],
                $newQuantity,
                $excl,
                sprintf('the unit price of line #%d of order #%d', $idOrderDetail, $idOrder)
            )]));
        }
        $this->enforceLimits($breaches, $call);
        $this->core->updateProduct($idOrder, $idOrderDetail, $incl, $excl, $newQuantity, $idOrderInvoice ?? $currentInvoice);

        return [
            'changed' => true,
            'id_order' => $idOrder,
            'changes' => $changes,
            'line' => OrderDetailsReader::line($this->line($idOrder, $idOrderDetail)),
            'previous_totals' => $facts['totals'],
            'totals' => $this->totalsAfter($idOrder),
            'currency' => $facts['currency'],
        ] + PriceGuard::report($breaches, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteProduct(int $idOrder, int $idOrderDetail, bool $dryRun, int $idShop, \Employee $employee): array
    {
        $this->assertLinesEditable();
        $facts = $this->locator->forWrite($idOrder, $idShop, $employee);
        if ($facts['delivered']) {
            throw new ConflictException('This order has been delivered: its products cannot be removed any more.', 'Use order_return_products or order_refund_partial instead.');
        }
        $line = $this->line($idOrder, $idOrderDetail);
        if (1 === count($this->repository->lines($idOrder))) {
            throw new ConflictException('This is the last product of the order: removing it would leave an empty order.', 'Cancel the whole order instead (order_cancel).');
        }

        if ($dryRun) {
            return [
                'dry_run' => true,
                'id_order' => $idOrder,
                'would_delete' => OrderDetailsReader::line($line),
                'note' => 'The line would be removed without credit slip nor voucher, and the totals recomputed. Call again with the same arguments, dry_run=false and the confirmation_token of this answer once the user has confirmed.',
            ];
        }

        $this->core->deleteProduct($idOrder, $idOrderDetail);

        return [
            'deleted' => true,
            'id_order' => $idOrder,
            'line' => OrderDetailsReader::line($line),
            'previous_totals' => $facts['totals'],
            'totals' => $this->totalsAfter($idOrder),
            'currency' => $facts['currency'],
        ];
    }

    /**
     * @param value-of<self::DISCOUNT_TYPES> $type
     *
     * @return array<string, mixed>
     */
    public function addDiscount(int $idOrder, string $name, string $type, ?float $value, ?int $idOrderInvoice, int $idShop, \Employee $employee, bool $dryRun = false, ?GuardedCall $call = null): array
    {
        $name = trim($name);
        if ('' === $name || mb_strlen($name) > 254 || !$this->texts->isName($name)) {
            throw new InvalidArgumentsException('The discount name is empty, too long (254 characters) or contains < > = { }.', 'Give a short plain name, e.g. "Commercial gesture".', ['name' => 'invalid']);
        }
        if ('free_shipping' === $type && null !== $value) {
            throw new InvalidArgumentsException('A free shipping discount takes no value.', 'Leave value out.', ['value' => 'not for free_shipping']);
        }
        if ('free_shipping' !== $type && (null === $value || $value <= 0)) {
            throw new InvalidArgumentsException('value must be above 0.', 'Give the percentage or the amount tax included.', ['value' => 'required, above 0']);
        }
        if ('percent' === $type && $value > 100) {
            throw new InvalidArgumentsException('A percentage cannot exceed 100.', 'Give a value from 0.01 to 100.', ['value' => 'above 100']);
        }

        $facts = $this->locator->forWrite($idOrder, $idShop, $employee);
        if (null !== $idOrderInvoice) {
            if (!$facts['has_invoice']) {
                throw new InvalidArgumentsException('This order has no invoice: id_order_invoice does not apply.', 'Leave it out.', ['id_order_invoice' => 'order without invoice']);
            }
            $this->assertInvoiceOfOrder($idOrder, $idOrderInvoice);
        }
        $breaches = $this->orderDiscountBreaches($facts, $type, $value, sprintf('the new discount "%s" of order #%d', $name, $idOrder));
        $confirmed = null !== $call && $call->confirmed;
        if ($dryRun) {
            return PriceGuard::report($breaches, $confirmed) + ([] !== $breaches && !$confirmed ? ['would_be_refused' => true] : []) + [
                'dry_run' => true,
                'id_order' => $idOrder,
                'name' => $name,
                'type' => $type,
                'value' => null === $value ? null : Money::round($value),
                'id_order_invoice' => $idOrderInvoice,
                'totals' => $facts['totals'],
                'currency' => $facts['currency'],
                'note' => 'Nothing was written; totals are the current ones, PrestaShop recomputes them when the discount is added. '
                    . 'Two identical calls apply two discounts. ' . DryRun::CONFIRM,
            ];
        }

        $this->enforceLimits($breaches, $call);
        $before = $this->repository->lastOrderCartRuleId($idOrder);
        $coreType = match ($type) {
            'percent' => 'percent',
            'amount_tax_incl' => 'amount',
            default => 'free_shipping',
        };
        $this->core->addDiscount($idOrder, $name, $coreType, null === $value ? null : number_format($value, 6, '.', ''), $idOrderInvoice);

        $discount = null;
        foreach ($this->repository->discounts($idOrder) as $row) {
            if ((int) $row['id_order_cart_rule'] > $before) {
                $discount = self::discount($row);
            }
        }

        return [
            'added' => true,
            'id_order' => $idOrder,
            'discount' => $discount,
            'previous_totals' => $facts['totals'],
            'totals' => $this->totalsAfter($idOrder),
            'currency' => $facts['currency'],
        ] + PriceGuard::report($breaches, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteDiscount(int $idOrder, int $idOrderCartRule, int $idShop, \Employee $employee): array
    {
        $facts = $this->locator->forWrite($idOrder, $idShop, $employee);
        $discount = null;
        foreach ($this->repository->discounts($idOrder) as $row) {
            if ((int) $row['id_order_cart_rule'] === $idOrderCartRule) {
                $discount = self::discount($row);
            }
        }
        if (null === $discount) {
            throw new NotFoundException(sprintf('Order #%d has no discount #%d (or it was already removed).', $idOrder, $idOrderCartRule), 'List the discounts with order_edit_options.');
        }

        $this->core->deleteDiscount($idOrder, $idOrderCartRule);

        return [
            'deleted' => true,
            'id_order' => $idOrder,
            'discount' => $discount,
            'previous_totals' => $facts['totals'],
            'totals' => $this->totalsAfter($idOrder),
            'currency' => $facts['currency'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function generateInvoice(int $idOrder, int $idShop, \Employee $employee): array
    {
        $facts = $this->locator->forWrite($idOrder, $idShop, $employee);
        if (!\Configuration::get('PS_INVOICE', null, null, (int) $facts['id_shop'])) {
            throw new ConflictException('Invoices are disabled on this shop.', 'Enable them in Orders > Invoices, then retry.');
        }
        if ($facts['has_invoice']) {
            throw new ConflictException('This order already has an invoice.', 'See it with order_documents_list.');
        }

        $this->core->generateInvoice($idOrder);

        $invoices = array_values(array_filter($this->repository->invoices($idOrder), static fn (array $row): bool => (int) $row['number'] > 0));
        $last = [] === $invoices ? null : $invoices[count($invoices) - 1];

        return [
            'generated' => null !== $last,
            'id_order' => $idOrder,
            'id_order_invoice' => null === $last ? null : (int) $last['id_order_invoice'],
            'number' => null === $last ? null : (int) $last['number'],
            'note' => 'The PDF is available in the back office (Orders > order > Documents).',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function setInvoiceNote(int $idOrder, int $idOrderInvoice, string $note, int $idShop, \Employee $employee): array
    {
        if (!$this->texts->isCleanText($note)) {
            throw new InvalidArgumentsException('The note contains a script or a script link.', 'Send plain text.', ['note' => 'invalid']);
        }
        $this->locator->forWrite($idOrder, $idShop, $employee);
        $this->assertInvoiceOfOrder($idOrder, $idOrderInvoice);

        $this->core->setInvoiceNote($idOrderInvoice, $note);

        return ['updated' => true, 'id_order' => $idOrder, 'id_order_invoice' => $idOrderInvoice, 'note' => 'The note appears on the invoice PDF.'];
    }

    /**
     * @return array<string, mixed>
     */
    public function resendStatusEmail(int $idOrder, int $idShop, int $idLang, \Employee $employee): array
    {
        $facts = $this->locator->forWrite($idOrder, $idShop, $employee);
        $current = null;
        foreach ($this->repository->history($idOrder, $idLang) as $row) {
            if ((int) $row['id_order_state'] === (int) $facts['current_state']) {
                $current = $row;
            }
        }
        if (null === $current) {
            throw new ConflictException('The current status of this order has no history line to resend.', 'Change the status with order_update instead.');
        }
        if (!(bool) $current['send_email']) {
            throw new ConflictException(sprintf('The status "%s" sends no email.', (string) $current['name']), 'Write to the customer with order_update (message_to_customer) instead.');
        }

        $this->core->resendStatusEmail($idOrder, (int) $current['id_order_state'], (int) $current['id_order_history']);

        return [
            'sent' => true,
            'id_order' => $idOrder,
            'status' => (string) $current['name'],
            'id_order_history' => (int) $current['id_order_history'],
            'template' => (string) $current['template'],
        ];
    }

    private function assertLinesEditable(): void
    {
        if (!$this->core->canEditLines()) {
            throw new ToolException(
                'This PrestaShop version edits order lines together with their shipments, which only the back office can do.',
                'Change the products of this order in the back office (Orders > order > Products).'
            );
        }
    }

    /**
     * @param list<array<string, mixed>> $shipments
     *
     * @return array<string, mixed>
     */
    private function pickShipment(array $shipments, ?int $idOrderCarrier): array
    {
        if (null === $idOrderCarrier) {
            if (count($shipments) > 1) {
                throw new InvalidArgumentsException(
                    sprintf('This order has %d shipments: %s.', count($shipments), self::describe($shipments, 'id_order_carrier', 'carrier')),
                    'Pass id_order_carrier to choose one.',
                    ['id_order_carrier' => 'required']
                );
            }

            return $shipments[0];
        }

        foreach ($shipments as $shipment) {
            if ((int) $shipment['id_order_carrier'] === $idOrderCarrier) {
                return $shipment;
            }
        }

        throw new InvalidArgumentsException(
            sprintf('#%d is not a shipment of this order. Its shipments: %s.', $idOrderCarrier, self::describe($shipments, 'id_order_carrier', 'carrier')),
            'Pass one of these id_order_carrier.',
            ['id_order_carrier' => 'not a shipment of this order']
        );
    }

    private function invoiceForPayment(int $idOrder, ?int $idOrderInvoice): int
    {
        $invoices = array_values(array_filter($this->repository->invoices($idOrder), static fn (array $row): bool => (int) $row['number'] > 0));
        if (null === $idOrderInvoice) {
            if (1 === count($invoices)) {
                return (int) $invoices[0]['id_order_invoice'];
            }
            throw new InvalidArgumentsException(
                sprintf('This order has several invoices: %s.', self::describe($invoices, 'id_order_invoice', 'number')),
                'Pass id_order_invoice to say which one the payment settles.',
                ['id_order_invoice' => 'required']
            );
        }
        $this->assertInvoiceOfOrder($idOrder, $idOrderInvoice);

        return $idOrderInvoice;
    }

    private function assertInvoiceOfOrder(int $idOrder, int $idOrderInvoice): void
    {
        foreach ($this->repository->invoices($idOrder) as $invoice) {
            if ((int) $invoice['id_order_invoice'] === $idOrderInvoice) {
                return;
            }
        }

        throw new InvalidArgumentsException(
            sprintf('#%d is not an invoice of order #%d.', $idOrderInvoice, $idOrder),
            'List the invoices with order_documents_list.',
            ['id_order_invoice' => 'not an invoice of this order']
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function line(int $idOrder, int $idOrderDetail): array
    {
        foreach ($this->repository->lines($idOrder) as $line) {
            if ((int) $line['id_order_detail'] === $idOrderDetail) {
                return $line;
            }
        }

        throw new NotFoundException(sprintf('Order #%d has no line #%d.', $idOrder, $idOrderDetail), 'List the lines with order_edit_options.');
    }

    /**
     * A discount of an order against "Maximum discount (%)" of the shop of the order: a percentage as
     * is, an amount tax included against the products total tax included of the order (100 % at most;
     * an order without products total cannot be measured). Free shipping is not a discount on prices.
     *
     * @param array<string, mixed> $facts
     *
     * @return list<LimitBreach>
     */
    private function orderDiscountBreaches(array $facts, string $type, ?float $value, string $subject): array
    {
        $idShop = (int) $facts['id_shop'];
        if ('percent' === $type) {
            return array_values(array_filter([$this->guard->discount($idShop, $subject, (float) $value)]));
        }
        if ('amount_tax_incl' !== $type) {
            return [];
        }
        $total = (float) ($facts['totals']['products_tax_incl'] ?? 0.0);
        $breach = $total > 0
            ? $this->guard->discount($idShop, $subject, min(100.0, (float) $value / $total * 100))
            : $this->guard->unmeasured($idShop, $subject, 'the order has no products total to compare the amount with');

        return null === $breach ? [] : [$breach];
    }

    /**
     * A unit price tax excluded, in the order currency, against what the customer of the order pays now
     * for that quantity on the shop of the order, every reduction running included: the catalog price of
     * a product on sale is not a discount. A product at 0 has nothing to discount; a currency without a
     * rate cannot be measured.
     *
     * @param array<string, mixed> $facts
     */
    private function unitPriceBreach(array $facts, int $idProduct, int $idProductAttribute, int $quantity, float $priceTaxExcl, string $subject): ?LimitBreach
    {
        $idShop = (int) $facts['id_shop'];
        $idCurrency = (int) $facts['id_currency'];
        if (null === $this->prices->conversionRate($idCurrency, $idShop)) {
            return $this->guard->unmeasured($idShop, $subject, 'the currency of the order has no conversion rate on its shop');
        }
        $current = $this->prices->sellingPrice($idProduct, $idProductAttribute, $quantity, (int) $facts['id_customer'], $idCurrency, $idShop);

        return null === $current ? null : $this->guard->discount($idShop, $subject, PriceGuard::percentOff($current, $priceTaxExcl));
    }

    /**
     * Right before the write, every other check passed: refuses the breaches the call did not confirm,
     * records those it did.
     *
     * @param list<LimitBreach> $breaches
     */
    private function enforceLimits(array $breaches, ?GuardedCall $call): void
    {
        if ([] === $breaches) {
            return;
        }
        if (null === $call) {
            throw PriceGuard::refusal($breaches);
        }
        $this->guard->enforce($breaches, $call);
    }

    /**
     * Unit prices of a line: the one given, the other worked out with the tax rate.
     *
     * @param \Closure(): float $taxRate percent
     *
     * @return array{float, float} tax excluded, tax included
     */
    private function prices(?float $priceTaxExcl, ?float $priceTaxIncl, \Closure $taxRate): array
    {
        if (null === $priceTaxExcl && null === $priceTaxIncl) {
            throw new InvalidArgumentsException(
                'Give the unit price of the line.',
                'Pass unit_price_tax_excl or unit_price_tax_incl (the catalog price is shown by product_get).',
                ['unit_price_tax_excl' => 'required']
            );
        }
        if (null !== $priceTaxExcl && null !== $priceTaxIncl) {
            if ($priceTaxIncl + 0.000001 < $priceTaxExcl) {
                throw new InvalidArgumentsException(
                    'unit_price_tax_incl is below unit_price_tax_excl.',
                    'Give only one of them: the other is worked out with the tax rate of the line.',
                    ['unit_price_tax_incl' => 'below the price tax excluded']
                );
            }

            return [$priceTaxExcl, $priceTaxIncl];
        }
        $rate = $taxRate();
        if (null !== $priceTaxExcl) {
            return [$priceTaxExcl, round($priceTaxExcl * (1 + $rate / 100), 6)];
        }

        return [round((float) $priceTaxIncl / (1 + $rate / 100), 6), (float) $priceTaxIncl];
    }

    /**
     * @return array<string, float>
     */
    private function totalsAfter(int $idOrder): array
    {
        $after = $this->locator->inspector()->facts($idOrder);

        return null === $after ? [] : $after['totals'];
    }

    /**
     * @param array<string, mixed> $facts
     */
    private static function taxAddress(array $facts): int
    {
        return 'id_address_invoice' === \Configuration::get('PS_TAX_ADDRESS_TYPE', null, null, (int) $facts['id_shop'])
            ? (int) $facts['id_address_invoice']
            : (int) $facts['id_address_delivery'];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function discount(array $row): array
    {
        return [
            'id_order_cart_rule' => (int) $row['id_order_cart_rule'],
            'id_cart_rule' => (int) $row['id_cart_rule'],
            'name' => (string) $row['name'],
            'value_tax_incl' => Money::round($row['value']),
            'value_tax_excl' => Money::round($row['value_tax_excl']),
            'free_shipping' => (bool) $row['free_shipping'],
            'id_order_invoice' => (int) $row['id_order_invoice'] ?: null,
        ];
    }

    /**
     * @param array<string, mixed> $address
     *
     * @return array<string, mixed>
     */
    private static function address(array $address, bool $reveal): array
    {
        $data = ['id_address' => (int) $address['id_address'], 'country' => (string) $address['country']];
        if ($reveal) {
            $data += [
                'alias' => (string) $address['alias'],
                'firstname' => (string) $address['firstname'],
                'lastname' => (string) $address['lastname'],
                'company' => (string) $address['company'],
                'address1' => (string) $address['address1'],
                'address2' => (string) $address['address2'],
                'postcode' => (string) $address['postcode'],
                'city' => (string) $address['city'],
            ];
        }

        return $data;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private static function describe(array $rows, string $idKey, string $labelKey): string
    {
        if ([] === $rows) {
            return 'none';
        }

        return implode(', ', array_map(static fn (array $row): string => sprintf('#%d %s', (int) $row[$idKey], (string) $row[$labelKey]), $rows));
    }
}
