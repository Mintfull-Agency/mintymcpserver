<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Service;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Order\OrderEditRepository;
use Mintfull\MintyMcpServer\Repository\CustomerRepository;
use Mintfull\MintyMcpServer\Repository\OrderRepository;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\Support\Money;

/**
 * Order writes, following the PrestaShop 9 back-office handlers step by step so that the same
 * objects, hooks and emails are involved: a Cart validated by a PaymentModule for creation,
 * OrderHistory for statuses, OrderCarrier for tracking numbers, CustomerThread for messages.
 *
 * Orders are never deleted: French accounting rules require invoices and their numbering to
 * stay complete. "Deleting" an order means cancelling it (status Canceled), as in the back office.
 */
class OrderWriteService
{
    public const MAX_LINES = 50;

    public function __construct(
        private readonly OrderRepository $orders,
        private readonly CustomerRepository $customers,
        private readonly OrderEditRepository $refunds,
    ) {
    }

    /**
     * Payment methods, statuses and carriers to choose from when creating an order.
     *
     * @return array<string, mixed>
     */
    public function formOptions(int $idShop, int $idLang): array
    {
        $payments = [];
        foreach (\PaymentModule::getInstalledPaymentModules() as $row) {
            $module = \Module::getInstanceByName((string) $row['name']);
            if ($module instanceof \PaymentModule && $module->active) {
                $payments[] = ['payment_module' => (string) $row['name'], 'name' => (string) $module->displayName];
            }
        }

        return [
            'payment_modules' => $payments,
            'order_states' => array_map(static fn (array $state): array => [
                'id_order_state' => (int) $state['id_order_state'],
                'name' => (string) $state['name'],
                'paid' => (bool) $state['paid'],
            ], \OrderState::getOrderStates($idLang)),
            'carriers' => array_map(static fn (array $carrier): array => [
                'id_carrier' => (int) $carrier['id_carrier'],
                'name' => (string) $carrier['name'],
                'delay' => (string) ($carrier['delay'] ?? ''),
            ], \Carrier::getCarriers($idLang, true, false, false, null, \Carrier::ALL_CARRIERS)),
            'note' => 'Prices, taxes, discounts and shipping are computed by PrestaShop from the cart, as in the back office.',
        ];
    }

    /**
     * @param list<array{id_product: int, id_product_attribute: int, quantity: int}> $lines
     * @param list<string> $cartRuleCodes
     *
     * @return array{id_order: int, reference: string, total_paid_tax_incl: float, currency: string}
     */
    public function create(
        int $idCustomer,
        array $lines,
        ?int $idAddressDelivery,
        ?int $idAddressInvoice,
        ?int $idCarrier,
        string $paymentModuleName,
        int $idOrderState,
        array $cartRuleCodes,
        ?string $message,
        int $idShop,
        \Employee $employee,
    ): array {
        if (!$this->customers->isVisibleInShop($idCustomer, $idShop)) {
            throw new NotFoundException(sprintf('Customer #%d does not exist in this shop.', $idCustomer), 'Find or create the customer first (customers_search, customer_create).');
        }
        $customer = new \Customer($idCustomer);
        ShopAuthority::assertManagesAll([(int) $customer->id_shop], $employee, 'customer');

        $paymentModule = \Module::getInstanceByName($paymentModuleName);
        if (!$paymentModule instanceof \PaymentModule || !$paymentModule->active) {
            throw new InvalidArgumentsException(
                sprintf('"%s" is not an active payment method of this shop.', $paymentModuleName),
                'Pick one of the payment_modules returned by order_create_options.',
                ['payment_module' => 'unknown or inactive']
            );
        }
        $orderState = new \OrderState($idOrderState);
        if (!\Validate::isLoadedObject($orderState) || $orderState->deleted) {
            throw new InvalidArgumentsException(sprintf('Order status #%d does not exist.', $idOrderState), 'Pick one of the order_states returned by order_create_options.', ['id_order_state' => 'unknown']);
        }

        $addresses = $customer->getAddresses((int) $customer->id_lang);
        if ([] === $addresses) {
            throw new InvalidArgumentsException(
                'This customer has no address, so the order cannot be shipped or invoiced.',
                'Create an address first with address_create, then retry.'
            );
        }
        $addressIds = array_map(static fn (array $row): int => (int) $row['id_address'], $addresses);
        $idAddressDelivery ??= $addressIds[0];
        $idAddressInvoice ??= $idAddressDelivery;
        foreach (['id_address_delivery' => $idAddressDelivery, 'id_address_invoice' => $idAddressInvoice] as $argument => $idAddress) {
            if (!in_array($idAddress, $addressIds, true)) {
                throw new InvalidArgumentsException(
                    sprintf('Address #%d is not an active address of customer #%d.', $idAddress, $idCustomer),
                    'Use address_list to see the customer addresses.',
                    [$argument => 'not an address of this customer']
                );
            }
        }

        $context = \Context::getContext();
        $previous = [$context->cart, $context->customer, $context->currency, $context->country, $context->language];

        $cart = new \Cart();
        $cart->id_shop = $idShop;
        $cart->id_shop_group = (int) (new \Shop($idShop))->id_shop_group;
        $cart->id_customer = $idCustomer;
        $cart->id_lang = (int) $customer->id_lang ?: (int) \Configuration::get('PS_LANG_DEFAULT', null, null, $idShop);
        $cart->id_currency = (int) \Configuration::get('PS_CURRENCY_DEFAULT', null, null, $idShop);
        $cart->id_address_delivery = $idAddressDelivery;
        $cart->id_address_invoice = $idAddressInvoice;
        $cart->secure_key = (string) $customer->secure_key;
        $cart->id_guest = 0;

        try {
            if (!$cart->add()) {
                throw new ToolException('PrestaShop could not create the cart for this order (database error).', 'Nothing was created. Retry in a moment.');
            }

            $context->cart = $cart;
            $context->customer = $customer;
            $context->currency = new \Currency((int) $cart->id_currency);
            $context->language = new \Language((int) $cart->id_lang);
            $context->country = new \Country((int) (new \Address($idAddressDelivery))->id_country);

            $this->addLines($cart, $lines, $idShop);

            if (null !== $idCarrier) {
                $cart->setDeliveryOption([$idAddressDelivery => $idCarrier . ',']);
                $cart->update();
                if (!array_key_exists($idCarrier . ',', (array) ($cart->getDeliveryOptionList()[$idAddressDelivery] ?? []))) {
                    throw new InvalidArgumentsException(
                        sprintf('Carrier #%d cannot deliver this cart to this address.', $idCarrier),
                        'Pick another carrier, or omit id_carrier to let PrestaShop choose the default one.',
                        ['id_carrier' => 'not available for this cart']
                    );
                }
            }

            foreach ($cartRuleCodes as $code) {
                $idCartRule = (int) \CartRule::getIdByCode($code);
                $cartRule = new \CartRule($idCartRule, (int) $cart->id_lang);
                // With display_error=true the core returns the reason as a string, false when valid.
                $problem = $idCartRule > 0 ? $cartRule->checkValidity($context, false, true) : 'unknown code';
                if ($idCartRule <= 0 || is_string($problem)) {
                    throw new InvalidArgumentsException(
                        sprintf('The voucher "%s" cannot be applied: %s.', $code, is_string($problem) ? strip_tags($problem) : 'unknown code'),
                        'Remove it or check its conditions with cart_rule_get.',
                        ['cart_rule_codes' => $code]
                    );
                }
                $cart->addCartRule($idCartRule);
            }

            if (null !== $message && '' !== trim($message)) {
                $this->addCartMessage($cart, $message);
            }

            $total = (float) $cart->getOrderTotal(true, \Cart::BOTH);
            $paymentModule->validateOrder(
                (int) $cart->id,
                $idOrderState,
                $total,
                (string) $paymentModule->displayName,
                '',
                [],
                null,
                false,
                (string) $cart->secure_key,
                new \Shop($idShop)
            );
        } catch (\Throwable $e) {
            // Leave no abandoned cart behind when the order could not be created.
            if (\Validate::isLoadedObject($cart) && !\Order::getIdByCartId((int) $cart->id)) {
                $cart->delete();
            }
            throw $e;
        } finally {
            [$context->cart, $context->customer, $context->currency, $context->country, $context->language] = $previous;
        }

        $idOrder = (int) $paymentModule->currentOrder;
        if ($idOrder <= 0) {
            throw new ToolException('PrestaShop did not create the order.', 'Check the cart and payment method in the back office (Orders > Shopping carts) and retry.');
        }

        $order = new \Order($idOrder);
        $this->addMessage(
            $customer,
            $order,
            sprintf('Order created through Claude (MCP) by %s %s.', (string) $employee->firstname, (string) $employee->lastname),
            true,
            $idShop,
            (int) $order->id_lang,
            (int) $employee->id
        );

        return [
            'id_order' => $idOrder,
            'reference' => (string) $order->reference,
            'total_paid_tax_incl' => round((float) $order->total_paid_tax_incl, 2),
            'currency' => (string) \Currency::getIsoCodeById((int) $order->id_currency),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function update(
        int $idOrder,
        ?int $idOrderState,
        ?string $trackingNumber,
        ?string $internalNote,
        ?string $customerMessage,
        int $idShop,
        \Employee $employee,
    ): array {
        if (null === $idOrderState && null === $trackingNumber && null === $internalNote && null === $customerMessage) {
            throw new InvalidArgumentsException('Nothing to update.', 'Pass id_order_state, tracking_number, internal_note or message_to_customer.');
        }

        if (null !== $idOrderState) {
            // Checked before anything is written, so that no other field is saved either.
            self::assertNotCancelState($idOrderState, (int) \Configuration::get('PS_OS_CANCELED', null, null, $idShop));
        }

        $order = $this->load($idOrder, $idShop, $employee);
        $done = [];
        $warnings = [];

        if (null !== $idOrderState) {
            $warning = $this->changeState($order, $this->newState($order, $idOrderState), $employee);
            $done[] = 'status changed';
            if (null !== $warning) {
                $warnings[] = $warning;
            }
            $order = new \Order($idOrder);
        }

        if (null !== $trackingNumber) {
            $this->setTrackingNumber($order, $trackingNumber, $idShop);
            $done[] = 'tracking number saved (the customer receives the "in transit" email when the carrier has a tracking URL)';
        }

        if (null !== $internalNote) {
            $order->note = $internalNote;
            if (!$order->update()) {
                throw new ToolException('PrestaShop could not save the internal note (database error).', 'Retry in a moment.');
            }
            $done[] = 'internal note saved (visible only in the back office)';
        }

        if (null !== $customerMessage) {
            $customer = new \Customer((int) $order->id_customer);
            $this->addMessage($customer, $order, $customerMessage, false, $idShop, (int) $order->id_lang, (int) $employee->id);
            $done[] = 'message added to the order (visible in the customer account)';
            if (!$this->mailMessage($customer, $order, $customerMessage)) {
                $warnings[] = 'The email notifying the customer of the message could not be sent: check Advanced Parameters > E-mail.';
            }
        }

        return ['updated' => true, 'id_order' => $idOrder, 'done' => $done] + ([] === $warnings ? [] : ['warnings' => $warnings]);
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(int $idOrder, int $idShop, \Employee $employee, bool $confirmPaid = false): array
    {
        $order = $this->load($idOrder, $idShop, $employee);
        // The current status first: an order already cancelled has nothing to do, paid or not.
        $state = $this->newState($order, (int) \Configuration::get('PS_OS_CANCELED', null, null, $idShop));
        $paid = (bool) $order->hasBeenPaid() || $order->hasPayments();
        $left = $paid
            ? self::leftToRefund($this->refunds->lines($idOrder), (float) $order->total_shipping_tax_incl, $this->refunds->shippingRefunded($idOrder))
            : ['products' => 0, 'shipping' => 0.0];
        self::assertCancellable($paid, $left, $confirmPaid);
        $warning = $this->changeState($order, $state, $employee);

        return [
            'cancelled' => true,
            'id_order' => $idOrder,
            'note' => self::cancelNote($paid, $left),
        ] + (null === $warning ? [] : ['warnings' => [$warning]]);
    }

    /**
     * order_update requires a weaker right than order_cancel and skips its paid-order check:
     * cancelling goes through order_cancel only.
     *
     * @internal public for the unit tests
     */
    public static function assertNotCancelState(int $idOrderState, int $idCanceledState): void
    {
        if ($idCanceledState > 0 && $idOrderState === $idCanceledState) {
            throw new ConflictException(
                'order_update does not cancel orders: nothing was written.',
                'Use order_cancel: it checks whether the order has been paid and refunded before cancelling it.',
                ['id_order_state' => 'status Canceled']
            );
        }
    }

    /**
     * What the refund tools could still give back, with the bounds of the back office: product
     * units neither refunded nor returned, and the shipping not covered by earlier credit slips
     * (as order_edit_options reports them in lines[].quantity_refundable and shipping_refundable).
     *
     * @param list<array<string, mixed>> $lines rows of OrderEditRepository::lines()
     *
     * @return array{products: int, shipping: float}
     *
     * @internal public for the unit tests
     */
    public static function leftToRefund(array $lines, float $shippingTaxIncl, float $shippingRefunded): array
    {
        $products = 0;
        foreach ($lines as $line) {
            $products += max(0, (int) $line['product_quantity'] - (int) $line['product_quantity_refunded'] - (int) $line['product_quantity_return']);
        }

        return ['products' => $products, 'shipping' => max(0.0, Money::round($shippingTaxIncl - $shippingRefunded))];
    }

    /**
     * The back office lets a paid order be cancelled, but the status change alone refunds nothing:
     * no credit slip, no voucher, the money stays with the shop. An agent acting on a chat sentence
     * must say it means it, otherwise it is sent to the refund tools. An order already refunded
     * in full has nothing left to give back, so it is cancelled without confirmation.
     *
     * @param array{products: int, shipping: float} $left
     *
     * @internal public for the unit tests
     */
    public static function assertCancellable(bool $paid, array $left, bool $confirmPaid): void
    {
        if (!$paid || $confirmPaid || self::nothingLeft($left)) {
            return;
        }

        throw new ConflictException(
            sprintf(
                'This order has been paid and is not fully refunded (%s left to refund): cancelling it changes its status only and refunds nothing (no credit slip, no voucher).',
                self::describeLeft($left)
            ),
            'To refund the customer, read available_actions with order_edit_options and use the refund tool it allows: '
            . 'order_refund_partial (any paid order) or order_refund_standard (merchandise returns enabled, order not delivered). '
            . 'Refunds made outside PrestaShop (bank transfer, payment provider) are not seen here: in that case, or to cancel '
            . 'without any refund, confirm with the user and call order_cancel again with confirm_paid=true.'
        );
    }

    /**
     * @param array{products: int, shipping: float} $left
     *
     * @internal public for the unit tests
     */
    public static function cancelNote(bool $paid, array $left): string
    {
        $note = 'The order is kept with the status Canceled (orders and invoices are never deleted).';
        if (!$paid) {
            return $note;
        }
        if (self::nothingLeft($left)) {
            return $note . ' It had already been refunded in full (credit slips or vouchers): nothing was left to refund.';
        }

        return $note . sprintf(' No refund was made (%s left to refund): to refund the customer, read available_actions with order_edit_options ', self::describeLeft($left))
            . 'and use the refund tool it allows (order_refund_partial or order_refund_standard).';
    }

    /**
     * @param array{products: int, shipping: float} $left
     */
    private static function nothingLeft(array $left): bool
    {
        return $left['products'] <= 0 && $left['shipping'] <= 0.0;
    }

    /**
     * @param array{products: int, shipping: float} $left
     */
    private static function describeLeft(array $left): string
    {
        $parts = [];
        if ($left['products'] > 0) {
            $parts[] = sprintf('%d product unit(s)', $left['products']);
        }
        if ($left['shipping'] > 0.0) {
            $parts[] = sprintf('%.2f of shipping tax incl.', $left['shipping']);
        }

        return implode(' and ', $parts);
    }

    /**
     * @param list<array{id_product: int, id_product_attribute: int, quantity: int}> $lines
     */
    private function addLines(\Cart $cart, array $lines, int $idShop): void
    {
        if ([] === $lines) {
            throw new InvalidArgumentsException('An order needs at least one product.', 'Pass products as [{"id_product": 12, "quantity": 2}].', ['products' => 'empty']);
        }

        foreach ($lines as $index => $line) {
            $product = new \Product($line['id_product'], false, (int) $cart->id_lang, $idShop);
            $label = sprintf('products[%d]', $index);
            if (!\Validate::isLoadedObject($product) || !$product->active) {
                throw new InvalidArgumentsException(sprintf('Product #%d does not exist or is disabled.', $line['id_product']), 'Check it with product_get.', [$label => 'unknown or disabled product']);
            }
            if ($product->hasCombinations() && 0 === $line['id_product_attribute']) {
                throw new InvalidArgumentsException(
                    sprintf('Product #%d "%s" has combinations: choose one.', $line['id_product'], (string) $product->name),
                    'Pass id_product_attribute with one of the combinations listed by product_get.',
                    [$label => 'combination required']
                );
            }

            // Stock and availability are checked by the core, exactly as for a customer cart.
            $result = $cart->updateQty($line['quantity'], $line['id_product'], $line['id_product_attribute'] ?: null, false, 'up', 0, new \Shop($idShop), false, false);
            if (true !== $result) {
                $reason = match (true) {
                    -1 === $result => sprintf('the minimum quantity is %d', (int) $product->minimal_quantity),
                    default => 'not enough stock, or the product cannot be ordered',
                };
                throw new InvalidArgumentsException(
                    sprintf('Product #%d "%s" cannot be added with quantity %d: %s.', $line['id_product'], (string) $product->name, $line['quantity'], $reason),
                    'Lower the quantity, pick another combination, or update the stock first.',
                    [$label => $reason]
                );
            }
        }
    }

    /**
     * The status to move the order to: it must exist and differ from the current one.
     */
    private function newState(\Order $order, int $idOrderState): \OrderState
    {
        $state = new \OrderState($idOrderState, (int) $order->id_lang);
        if (!\Validate::isLoadedObject($state) || $state->deleted) {
            throw new InvalidArgumentsException(sprintf('Order status #%d does not exist.', $idOrderState), 'Pick a status with order_states_list.', ['id_order_state' => 'unknown']);
        }
        if ((int) $order->current_state === $idOrderState) {
            throw new ConflictException(sprintf('The order already has the status "%s".', (string) $state->name), 'Nothing to do.');
        }

        return $state;
    }

    /**
     * @return string|null a warning when the status is saved but its email could not be sent
     */
    private function changeState(\Order $order, \OrderState $state, \Employee $employee): ?string
    {
        $idOrderState = (int) $state->id;
        $history = new \OrderHistory();
        $history->id_order = (int) $order->id;
        $history->id_employee = (int) $employee->id;
        $history->changeIdOrderState($idOrderState, $order, !$order->hasInvoice());

        $templateVars = [];
        if ($idOrderState === (int) \Configuration::get('PS_OS_SHIPPING') && $order->getShippingNumber()) {
            $carrier = new \Carrier((int) $order->id_carrier, (int) $order->id_lang);
            $templateVars = ['{followup}' => str_replace('@', (string) $order->getShippingNumber(), (string) $carrier->url)];
        }

        if ($history->addWithemail(true, $templateVars)) {
            return null;
        }
        if ((int) $history->id > 0) {
            // OrderHistory saved the status; only the email of the status failed.
            return sprintf('The status "%s" is saved, but its email to the customer could not be sent: check Advanced Parameters > E-mail.', (string) $state->name);
        }

        throw new ToolException('PrestaShop could not record the new status.', 'Check the order in the back office before retrying.');
    }

    private function setTrackingNumber(\Order $order, string $trackingNumber, int $idShop): void
    {
        if (!\Validate::isTrackingNumber($trackingNumber)) {
            throw new InvalidArgumentsException('This tracking number contains forbidden characters.', 'Use only letters, digits, spaces and - _ . / characters.', ['tracking_number' => 'invalid']);
        }

        $orderCarrier = new \OrderCarrier((int) $order->getIdOrderCarrier());
        if (!\Validate::isLoadedObject($orderCarrier)) {
            throw new ConflictException('This order has no carrier, so it cannot have a tracking number.', 'Set the carrier in the back office first.');
        }
        $previous = (string) $orderCarrier->tracking_number;
        // Since PrestaShop 8 the tracking number lives on OrderCarrier only (Order::getShippingNumber reads it).
        $orderCarrier->tracking_number = $trackingNumber;
        if (!$orderCarrier->update()) {
            throw new ToolException('PrestaShop could not save the tracking number (database error).', 'Retry in a moment.');
        }

        $customer = new \Customer((int) $order->id_customer);
        $carrier = new \Carrier((int) $orderCarrier->id_carrier, (int) $order->id_lang);
        if ('' !== $trackingNumber && $previous !== $trackingNumber && $carrier->url) {
            $orderCarrier->sendInTransitEmail($order);
        }
        \Hook::exec('actionAdminOrdersTrackingNumberUpdate', [
            'order' => $order,
            'customer' => $customer,
            'carrier' => $carrier,
        ], null, false, true, false, $idShop);
    }

    private function addMessage(\Customer $customer, \Order $order, string $text, bool $private, int $idShop, int $idLang, ?int $idEmployee): void
    {
        $this->assertMessage($text);

        $idThread = (int) \CustomerThread::getIdCustomerThreadByEmailAndIdOrder((string) $customer->email, (int) $order->id);
        if ($idThread <= 0) {
            $thread = new \CustomerThread();
            $thread->id_contact = 0;
            $thread->id_customer = (int) $customer->id;
            $thread->id_shop = $idShop;
            $thread->id_order = (int) $order->id;
            $thread->id_lang = $idLang;
            $thread->email = (string) $customer->email;
            $thread->status = 'open';
            $thread->token = \Tools::passwdGen(12);
            $thread->add();
            $idThread = (int) $thread->id;
        }

        $customerMessage = new \CustomerMessage();
        $customerMessage->id_customer_thread = $idThread;
        $customerMessage->id_employee = (int) $idEmployee;
        $customerMessage->message = $text;
        $customerMessage->private = $private;
        $customerMessage->add();
    }

    /**
     * Message typed with a new order: stored on the cart, as the back office does; PaymentModule
     * then copies it to the order when the order is validated.
     */
    private function addCartMessage(\Cart $cart, string $text): void
    {
        $this->assertMessage($text);

        $message = new \Message();
        $message->message = $text;
        $message->id_cart = (int) $cart->id;
        $message->id_customer = (int) $cart->id_customer;
        $message->save();
    }

    private function assertMessage(string $text): void
    {
        if (!\Validate::isMessage($text) || mb_strlen($text) > 1600) {
            throw new InvalidArgumentsException('The message contains forbidden characters (< > { }) or is longer than 1600 characters.', 'Send plain text, 1600 characters maximum.', ['message' => 'invalid']);
        }
    }

    private function mailMessage(\Customer $customer, \Order $order, string $text): bool
    {
        $language = $order->getAssociatedLanguage();
        $message = (int) \Configuration::get('PS_MAIL_TYPE', null, null, (int) $order->id_shop) !== \Mail::TYPE_TEXT
            ? \Tools::nl2br(\Tools::htmlentitiesUTF8($text))
            : $text;

        $sent = \Mail::Send(
            (int) $language->getId(),
            'order_merchant_comment',
            \Context::getContext()->getTranslator()->trans('New message regarding your order', [], 'Emails.Subject', $language->locale),
            [
                '{lastname}' => (string) $customer->lastname,
                '{firstname}' => (string) $customer->firstname,
                '{id_order}' => (int) $order->id,
                '{order_name}' => $order->getUniqReference(),
                '{message}' => $message,
            ],
            (string) $customer->email,
            trim($customer->firstname . ' ' . $customer->lastname),
            null,
            null,
            null,
            null,
            _PS_MAIL_DIR_,
            false,
            (int) $order->id_shop
        );

        return (bool) $sent;
    }

    private function load(int $idOrder, int $idShop, \Employee $employee): \Order
    {
        if (!$this->orders->isVisibleInShop($idOrder, $idShop)) {
            throw new NotFoundException(sprintf('Order #%d does not exist in this shop.', $idOrder), 'Find the right id with orders_search.');
        }
        $order = new \Order($idOrder);
        // Shop groups may share orders: changing one also requires authority on its own shop.
        ShopAuthority::assertManagesAll([(int) $order->id_shop], $employee, 'order');

        return $order;
    }
}
