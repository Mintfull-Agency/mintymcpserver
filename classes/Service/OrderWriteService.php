<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Service;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Order\OrderEditRepository;
use Mintfull\MintyMcpServer\Order\OrderIdempotencyRepository;
use Mintfull\MintyMcpServer\Repository\CustomerRepository;
use Mintfull\MintyMcpServer\Repository\OrderRepository;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\Support\DryRun;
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

    /** Characters of an idempotency key: what a UUID, a ULID or a "crm-1234" reference is made of. */
    public const IDEMPOTENCY_KEY_PATTERN = '/^[A-Za-z0-9._:-]{8,64}$/';

    /**
     * A key reserved by a call that never finished (PHP stopped before the order was created) is
     * freed after this delay, so that the same key can be used again.
     */
    private const STALE_RESERVATION_SECONDS = 300;

    public function __construct(
        private readonly OrderRepository $orders,
        private readonly CustomerRepository $customers,
        private readonly OrderEditRepository $refunds,
        private readonly OrderIdempotencyRepository $idempotency,
        private readonly ModuleLogger $logger,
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
     * @return array<string, mixed>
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
        bool $dryRun = false,
        ?string $idempotencyKey = null,
    ): array {
        $keyHash = null;
        $requestHash = '';
        if (null !== $idempotencyKey) {
            self::assertIdempotencyKey($idempotencyKey);
            $keyHash = hash('sha256', $idempotencyKey);
            $requestHash = self::requestHash($idCustomer, $lines, $idAddressDelivery, $idAddressInvoice, $idCarrier, $paymentModuleName, $idOrderState, $cartRuleCodes, $message);
            if ($dryRun) {
                // A dry run only reads the key: it neither completes nor frees a reservation. When the
                // key already created this order, the real call returns it without checking anything
                // (replay): the dry run says so, without building a cart that stock used by that very
                // order could now refuse. This is the retry after a lost answer when the shop requires
                // a confirmation_token: the token of the first try is spent, this dry run issues a new one.
                $key = $this->keyPreview($idShop, (int) $employee->id, $keyHash, $requestHash);
                if (isset($key['idempotency_key_used_by'])) {
                    return ['dry_run' => true] + self::created(new \Order((int) $key['idempotency_key_used_by'])) + $key + [
                        'note' => 'Nothing was created: this idempotency_key already created this order. The real call with the same '
                            . 'arguments and key returns it, creates nothing and sends no email. ' . DryRun::CONFIRM,
                    ];
                }
            } else {
                $replay = $this->replay($idShop, (int) $employee->id, $keyHash, $requestHash);
                if (null !== $replay) {
                    return $replay;
                }
            }
        }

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

        if (null !== $message && '' !== trim($message)) {
            $this->assertMessage($message);
        }

        $context = \Context::getContext();
        $previous = [$context->cart, $context->customer, $context->currency, $context->country, $context->language];
        $preview = null;
        $cart = new \Cart();

        // Reserved once the arguments are known to be valid, right before the try that frees it on
        // failure; another call with the same key now waits for this one instead of creating a
        // second order.
        $token = null;
        if (null !== $keyHash && !$dryRun) {
            $token = $this->reserve($idShop, (int) $employee->id, $keyHash, $requestHash);
            if (is_array($token)) {
                return $token;
            }
        }
        $reserved = null !== $token;

        try {
            $cart->id_shop = $idShop;
            $cart->id_shop_group = (int) (new \Shop($idShop))->id_shop_group;
            $cart->id_customer = $idCustomer;
            $cart->id_lang = (int) $customer->id_lang ?: (int) \Configuration::get('PS_LANG_DEFAULT', null, null, $idShop);
            $cart->id_currency = (int) \Configuration::get('PS_CURRENCY_DEFAULT', null, null, $idShop);
            $cart->id_address_delivery = $idAddressDelivery;
            $cart->id_address_invoice = $idAddressInvoice;
            $cart->secure_key = (string) $customer->secure_key;
            $cart->id_guest = 0;

            if (!$cart->add()) {
                throw new ToolException('PrestaShop could not create the cart for this order (database error).', 'Nothing was created. Retry in a moment.');
            }
            if ($reserved) {
                $this->idempotency->attachCart($idShop, (int) $employee->id, (string) $keyHash, (string) $token, (int) $cart->id);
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
                        sprintf('The voucher "%s" cannot be applied: %s.', $code, strip_tags((string) $problem)),
                        'Remove it or check its conditions with cart_rule_get.',
                        ['cart_rule_codes' => $code]
                    );
                }
                $cart->addCartRule($idCartRule);
            }

            if (null !== $message && '' !== trim($message) && !$dryRun) {
                $this->addCartMessage($cart, $message);
            }

            $total = (float) $cart->getOrderTotal(true, \Cart::BOTH);
            if ($dryRun) {
                $preview = $this->preview($cart, $total, $idCustomer, $idCarrier, $paymentModule, $orderState, $cartRuleCodes);
            } else {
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
            }
        } catch (\Throwable $e) {
            // Leave no abandoned cart behind when the order could not be created. An order created
            // before the failure keeps the key: a retry finds it through the cart (replay).
            $hasCart = \Validate::isLoadedObject($cart);
            if (!$hasCart || !\Order::getIdByCartId((int) $cart->id)) {
                if ($hasCart) {
                    $cart->delete();
                }
                if ($reserved) {
                    $this->idempotency->release($idShop, (int) $employee->id, (string) $keyHash, (string) $token);
                }
            }
            throw $e;
        } finally {
            [$context->cart, $context->customer, $context->currency, $context->country, $context->language] = $previous;
        }

        if (null !== $preview) {
            // The cart only served to compute the order: a dry run leaves nothing behind.
            if (!$cart->delete()) {
                $this->logger->error('order_create dry run: the temporary cart could not be deleted.', ['id_cart' => (int) $cart->id, 'id_customer' => $idCustomer], (int) $employee->id);
                $preview['warnings'] = [sprintf('The temporary cart #%d could not be deleted: delete it in Orders > Shopping carts.', (int) $cart->id)];
            }

            return $preview + (null === $keyHash ? [] : $this->keyPreview($idShop, (int) $employee->id, $keyHash, $requestHash));
        }

        $idOrder = (int) $paymentModule->currentOrder;
        if ($idOrder <= 0) {
            if ($reserved) {
                $this->idempotency->release($idShop, (int) $employee->id, (string) $keyHash, (string) $token);
            }
            throw new ToolException('PrestaShop did not create the order.', 'Check the cart and payment method in the back office (Orders > Shopping carts) and retry.');
        }
        if ($reserved) {
            $this->idempotency->complete($idShop, (int) $employee->id, (string) $keyHash, (string) $token, $idOrder);
        }

        $order = new \Order($idOrder);
        $this->addMessage(
            $customer,
            $order,
            sprintf('Order created through MCP by %s %s.', (string) $employee->firstname, (string) $employee->lastname),
            true,
            $idShop,
            (int) $order->id_lang,
            (int) $employee->id
        );

        return self::created($order);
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
        bool $dryRun = false,
    ): array {
        if (null === $idOrderState && null === $trackingNumber && null === $internalNote && null === $customerMessage) {
            throw new InvalidArgumentsException('Nothing to update.', 'Pass id_order_state, tracking_number, internal_note or message_to_customer.');
        }

        if (null !== $idOrderState) {
            // Checked before anything is written, so that no other field is saved either.
            self::assertNotCancelState($idOrderState, (int) \Configuration::get('PS_OS_CANCELED', null, null, $idShop));
        }

        if (null !== $customerMessage) {
            $this->assertMessage($customerMessage);
        }

        $order = $this->load($idOrder, $idShop, $employee);
        // Every field is checked before the first write: a refused tracking number or message must not
        // leave a status already saved and its email already sent.
        $newState = null === $idOrderState ? null : $this->newState($order, $idOrderState);
        $orderCarrier = null === $trackingNumber ? null : $this->trackedShipment($order, $trackingNumber);

        if ($dryRun) {
            return $this->updatePreview($order, $newState, $orderCarrier, $trackingNumber, $internalNote, $customerMessage);
        }
        $done = [];
        $warnings = [];

        if (null !== $newState) {
            $warning = $this->changeState($order, $newState, $employee);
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
    public function cancel(int $idOrder, int $idShop, \Employee $employee, bool $confirmPaid = false, bool $dryRun = false): array
    {
        $order = $this->load($idOrder, $idShop, $employee);
        // The current status first: an order already cancelled has nothing to do, paid or not.
        $state = $this->newState($order, (int) \Configuration::get('PS_OS_CANCELED', null, null, $idShop));
        $paid = (bool) $order->hasBeenPaid() || $order->hasPayments();
        $left = $paid
            ? self::leftToRefund($this->refunds->lines($idOrder), (float) $order->total_shipping_tax_incl, $this->refunds->shippingRefunded($idOrder))
            : ['products' => 0, 'shipping' => 0.0];
        self::assertCancellable($paid, $left, $confirmPaid);
        if ($dryRun) {
            return [
                'dry_run' => true,
                'id_order' => $idOrder,
                'reference' => (string) $order->reference,
                'paid' => $paid,
                'customer_email' => (bool) $state->send_email,
                'note' => self::cancelPreviewNote($paid, $left, (bool) $state->send_email),
            ];
        }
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
     * What a status change triggers, as order_update's dry run tells it.
     *
     * @return list<string>
     *
     * @internal public for the unit tests
     */
    public static function stateEffects(bool $email, bool $invoice, bool $paid, bool $shipped, bool $delivery): array
    {
        $effects = [$email ? 'the customer receives the email of the new status' : 'no email to the customer'];
        if ($invoice) {
            $effects[] = 'the invoice is generated (its number is final)';
        }
        if ($paid) {
            $effects[] = 'the order counts as paid';
        }
        if ($shipped) {
            $effects[] = 'the order counts as shipped';
        }
        if ($delivery) {
            $effects[] = 'the delivery slip is generated';
        }

        return $effects;
    }

    /**
     * @param array{products: int, shipping: float} $left
     *
     * @internal public for the unit tests
     */
    public static function cancelPreviewNote(bool $paid, array $left, bool $sendsEmail): string
    {
        $note = 'Nothing was written. The order would get the status Canceled'
            . ($sendsEmail ? ' and the customer the email of that status' : '')
            . ' (orders and invoices are never deleted).';
        if ($paid && !self::nothingLeft($left)) {
            $note .= sprintf(' No refund would be made (%s left to refund).', self::describeLeft($left));
        }

        return $note . ' ' . DryRun::CONFIRM;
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
     * @internal public for the unit tests
     */
    public static function assertIdempotencyKey(string $key): void
    {
        if (1 !== preg_match(self::IDEMPOTENCY_KEY_PATTERN, $key)) {
            throw new InvalidArgumentsException(
                'idempotency_key must be 8 to 64 letters, digits or . _ : - characters.',
                'Generate a UUID once per order and send the same one when retrying that order.',
                ['idempotency_key' => 'invalid']
            );
        }
    }

    /**
     * Fingerprint of an order_create call: a key sent again with other arguments is a mistake,
     * not a retry.
     *
     * @param list<array{id_product: int, id_product_attribute: int, quantity: int}> $lines
     * @param list<string> $cartRuleCodes
     *
     * @internal public for the unit tests
     */
    public static function requestHash(
        int $idCustomer,
        array $lines,
        ?int $idAddressDelivery,
        ?int $idAddressInvoice,
        ?int $idCarrier,
        string $paymentModuleName,
        int $idOrderState,
        array $cartRuleCodes,
        ?string $message,
    ): string {
        return hash('sha256', (string) json_encode(
            [$idCustomer, $lines, $idAddressDelivery, $idAddressInvoice, $idCarrier, $paymentModuleName, $idOrderState, $cartRuleCodes, $message],
            JSON_THROW_ON_ERROR
        ));
    }

    /**
     * The answer of an earlier call with the same key, or null when the key is free.
     *
     * @return array<string, mixed>|null
     */
    private function replay(int $idShop, int $idEmployee, string $keyHash, string $requestHash): ?array
    {
        $entry = $this->idempotency->find($idShop, $idEmployee, $keyHash);
        if (null === $entry) {
            return null;
        }
        if (!hash_equals($entry['request_hash'], $requestHash)) {
            throw new ConflictException(
                'This idempotency_key was already used for an order_create call with other arguments: nothing was created.',
                'Use a new key for a new order; send the same key only to retry the very same call.',
                ['idempotency_key' => 'already used']
            );
        }

        $idOrder = $entry['id_order'];
        if ($idOrder <= 0 && $entry['id_cart'] > 0) {
            // The order was created but the call stopped before recording it.
            $idOrder = (int) \Order::getIdByCartId($entry['id_cart']);
            if ($idOrder > 0) {
                $this->idempotency->complete($idShop, $idEmployee, $keyHash, $entry['token'], $idOrder);
            }
        }
        if ($idOrder > 0) {
            return self::created(new \Order($idOrder)) + [
                'replayed' => true,
                'note' => 'This idempotency_key already created this order: nothing new was created and no email was sent.',
            ];
        }
        if ($entry['age_seconds'] < self::STALE_RESERVATION_SECONDS) {
            throw self::keyHeld($entry['age_seconds']);
        }

        // A call that stopped before creating anything: the key is free again.
        $this->idempotency->release($idShop, $idEmployee, $keyHash, $entry['token']);

        return null;
    }

    /**
     * Reserves the key for this call, or answers the order an earlier call created with it.
     *
     * @return string|array<string, mixed> the token of the reservation, or the answer of the earlier call
     */
    private function reserve(int $idShop, int $idEmployee, string $keyHash, string $requestHash): string|array
    {
        $token = $this->idempotency->reserve($idShop, $idEmployee, $keyHash, $requestHash);
        if (null !== $token) {
            return $token;
        }
        // Taken meanwhile: replay() answers its order, refuses while it runs, or frees a stale one.
        $replay = $this->replay($idShop, $idEmployee, $keyHash, $requestHash);
        if (null !== $replay) {
            return $replay;
        }
        $token = $this->idempotency->reserve($idShop, $idEmployee, $keyHash, $requestHash);
        if (null !== $token) {
            return $token;
        }

        // Taken by a call that has just started: it should finish soon.
        throw self::keyHeld(null);
    }

    /**
     * What the real call would do with its key, read without changing anything.
     *
     * @return array<string, mixed>
     */
    private function keyPreview(int $idShop, int $idEmployee, string $keyHash, string $requestHash): array
    {
        $entry = $this->idempotency->find($idShop, $idEmployee, $keyHash);
        if (null === $entry) {
            return [];
        }
        $idOrder = $entry['id_order'] > 0 ? $entry['id_order'] : ($entry['id_cart'] > 0 ? (int) \Order::getIdByCartId($entry['id_cart']) : 0);

        return self::describeKey($entry, $requestHash, $idOrder);
    }

    /**
     * What the real call would do with a key already in the table, as the dry run tells it.
     *
     * @param array{request_hash: string, token: string, id_cart: int, id_order: int, age_seconds: int} $entry
     * @param int $idOrder the order the key created, found through its cart if need be (0: none)
     *
     * @return array<string, mixed>
     *
     * @internal public for the unit tests
     */
    public static function describeKey(array $entry, string $requestHash, int $idOrder): array
    {
        if (!hash_equals($entry['request_hash'], $requestHash)) {
            return ['idempotency_key' => 'already used with other arguments: the real call would be refused. Use a new key for this order.'];
        }
        if ($idOrder > 0) {
            return [
                'idempotency_key_used_by' => $idOrder,
                'idempotency_key' => sprintf('already created order #%d: the real call would return that order and create nothing.', $idOrder),
            ];
        }
        if ($entry['age_seconds'] >= self::STALE_RESERVATION_SECONDS) {
            return ['idempotency_key' => 'held by a call that stopped without creating the order: the real call would free it and create the order.'];
        }

        return ['idempotency_key' => 'held by a call that has not finished: the real call would wait for it.'];
    }

    /**
     * @param int|null $ageSeconds age of the reservation; null when the call holding it has just started
     */
    private static function keyHeld(?int $ageSeconds): ConflictException
    {
        $hint = 'Call again with the same key in a few seconds: it then returns that order.';
        if (null !== $ageSeconds) {
            $hint .= sprintf(' If that call stopped without creating it, the key is freed %d seconds from now.', max(1, self::STALE_RESERVATION_SECONDS - $ageSeconds));
        }

        return new ConflictException('Another call is creating an order with this idempotency_key.', $hint);
    }

    /**
     * What order_create would create, read from the cart PrestaShop computed.
     *
     * @param list<string> $cartRuleCodes
     *
     * @return array<string, mixed>
     */
    private function preview(\Cart $cart, float $total, int $idCustomer, ?int $idCarrier, \PaymentModule $paymentModule, \OrderState $orderState, array $cartRuleCodes): array
    {
        $idLang = (int) $cart->id_lang;
        // Without id_carrier, the carrier(s) PrestaShop would select for the cart ("3," or "3,5,").
        $option = (string) ($cart->getDeliveryOption(null, false)[(int) $cart->id_address_delivery] ?? '');
        $carriers = array_values(array_filter(array_map('intval', explode(',', $option))));

        return [
            'dry_run' => true,
            'id_customer' => $idCustomer,
            'lines' => array_map(static fn (array $product): array => [
                'id_product' => (int) $product['id_product'],
                'id_product_attribute' => (int) $product['id_product_attribute'],
                'name' => (string) $product['name'],
                'attributes' => (string) ($product['attributes'] ?? ''),
                'quantity' => (int) $product['cart_quantity'],
                'unit_price_tax_incl' => Money::round($product['price_wt'] ?? 0),
                'total_tax_incl' => Money::round($product['total_wt'] ?? 0),
            ], $cart->getProducts()),
            'cart_rule_codes' => $cartRuleCodes,
            'total_products_tax_incl' => Money::round($cart->getOrderTotal(true, \Cart::ONLY_PRODUCTS)),
            'total_discounts_tax_incl' => Money::round($cart->getOrderTotal(true, \Cart::ONLY_DISCOUNTS)),
            'total_shipping_tax_incl' => Money::round($cart->getOrderTotal(true, \Cart::ONLY_SHIPPING)),
            'total_paid_tax_incl' => Money::round($total),
            'currency' => (string) \Currency::getIsoCodeById((int) $cart->id_currency),
            'id_carrier' => $idCarrier ?? ($carriers[0] ?? null),
            'id_carriers' => null === $idCarrier ? $carriers : [$idCarrier],
            'payment_module' => (string) $paymentModule->name,
            'order_state' => (string) (((array) $orderState->name)[$idLang] ?? ''),
            'note' => 'Nothing was created: the temporary cart used for the computation was deleted (modules that follow carts, such as '
                . 'abandoned cart reminders, may have seen it). The order would be validated with this payment method and status, and the '
                . 'customer would receive the order confirmation email. Stock and vouchers are checked again when the order is created. '
                . DryRun::CONFIRM,
        ];
    }

    /**
     * @return array{id_order: int, reference: string, total_paid_tax_incl: float, currency: string}
     */
    private static function created(\Order $order): array
    {
        return [
            'id_order' => (int) $order->id,
            'reference' => (string) $order->reference,
            'total_paid_tax_incl' => round((float) $order->total_paid_tax_incl, 2),
            'currency' => (string) \Currency::getIsoCodeById((int) $order->id_currency),
        ];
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
        $orderCarrier = $this->trackedShipment($order, $trackingNumber);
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

    /**
     * The shipment that receives the tracking number, once the number is known to be valid.
     */
    private function trackedShipment(\Order $order, string $trackingNumber): \OrderCarrier
    {
        if (!\Validate::isTrackingNumber($trackingNumber)) {
            throw new InvalidArgumentsException('This tracking number contains forbidden characters.', 'Use only letters, digits, spaces and - _ . / characters.', ['tracking_number' => 'invalid']);
        }

        $orderCarrier = new \OrderCarrier((int) $order->getIdOrderCarrier());
        if (!\Validate::isLoadedObject($orderCarrier)) {
            throw new ConflictException('This order has no carrier, so it cannot have a tracking number.', 'Set the carrier in the back office first.');
        }

        return $orderCarrier;
    }

    /**
     * What order_update would do, after the same checks, without writing or sending anything.
     *
     * @return array<string, mixed>
     */
    private function updatePreview(\Order $order, ?\OrderState $newState, ?\OrderCarrier $orderCarrier, ?string $trackingNumber, ?string $internalNote, ?string $customerMessage): array
    {
        $idLang = (int) $order->id_lang;
        $wouldDo = [];
        if (null !== $newState) {
            $current = new \OrderState((int) $order->current_state, $idLang);
            $wouldDo[] = sprintf(
                'status "%s" -> "%s" (%s)',
                (string) $current->name,
                (string) $newState->name,
                implode(', ', self::stateEffects(
                    (bool) $newState->send_email,
                    (bool) $newState->invoice && !$order->hasInvoice() && (bool) \Configuration::get('PS_INVOICE', null, null, (int) $order->id_shop),
                    (bool) $newState->paid && !(bool) $current->paid,
                    (bool) $newState->shipped && !(bool) $current->shipped,
                    (bool) $newState->delivery && !(bool) $current->delivery
                ))
            );
        }
        if (null !== $orderCarrier) {
            $carrier = new \Carrier((int) $orderCarrier->id_carrier, $idLang);
            $email = '' !== (string) $trackingNumber && (string) $orderCarrier->tracking_number !== $trackingNumber && $carrier->url;
            $wouldDo[] = sprintf('tracking number "%s" -> "%s" (%s)', (string) $orderCarrier->tracking_number, (string) $trackingNumber, $email ? 'the customer receives the "in transit" email' : 'no email to the customer');
        }
        if (null !== $internalNote) {
            $wouldDo[] = 'internal note replaced (visible only in the back office)';
        }
        if (null !== $customerMessage) {
            $wouldDo[] = 'message sent to the customer by email and shown in their account';
        }

        return [
            'dry_run' => true,
            'id_order' => (int) $order->id,
            'reference' => (string) $order->reference,
            'would_do' => $wouldDo,
            'note' => 'Nothing was written and no email was sent. ' . DryRun::CONFIRM,
        ];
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
        if ('' === trim($text) || !\Validate::isMessage($text) || mb_strlen($text) > 1600) {
            throw new InvalidArgumentsException('The message is empty, contains forbidden characters (< > { }) or is longer than 1600 characters.', 'Send plain text, 1600 characters maximum.', ['message' => 'invalid']);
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
