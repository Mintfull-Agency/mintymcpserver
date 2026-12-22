<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Service\OrderService;
use Mintfull\MintyMcpServer\Service\OrderWriteService;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\DryRun;

final class OrderTools implements ToolProviderInterface
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly OrderWriteService $writer,
    ) {
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'orders_search',
                'Search orders',
                'Lists orders (read only), newest first by default, with totals in the order currency and current status. '
                . 'valid=true keeps only orders counted in sales (paid or being processed). Customer names and emails are masked '
                . 'unless this connection holds personal_data.read. id_cart_rule keeps the orders that used this voucher '
                . '(get its id with cart_rules_search), so a question about one code reads only its orders.',
                [
                    'date_from' => Schema::dateTime('Orders placed on or after.'),
                    'date_to' => Schema::dateTime('Orders placed on or before.'),
                    'id_order_state' => Schema::id('Current status id (see order_states_list).'),
                    'id_customer' => Schema::id('Orders of this customer.'),
                    'reference' => Schema::string('Exact order reference (e.g. XKBKNABJK).'),
                    'payment' => Schema::string('Payment method name contains this text.'),
                    'id_cart_rule' => Schema::id('Orders that used this voucher (cart rule id, see cart_rules_search).'),
                    'valid' => Schema::boolean('Only valid (true) or only invalid (false) orders.'),
                    'sort' => Schema::enum(['date_desc', 'date_asc', 'total_desc'], 'Sort order, date_desc by default.'),
                ] + Schema::pagination(),
                [],
                Capability::ORDERS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->orders->search(
                    [
                        'date_from' => $args->dateTime('date_from'),
                        'date_to' => $args->dateTime('date_to', true),
                        'id_order_state' => $args->int('id_order_state', null, 1),
                        'id_customer' => $args->int('id_customer', null, 1),
                        'reference' => $args->string('reference', null, 32),
                        'payment' => $args->string('payment', null, 64),
                        'id_cart_rule' => $args->int('id_cart_rule', null, 1),
                        'valid' => $args->bool('valid'),
                    ],
                    $ctx->idShop,
                    $ctx->idLang,
                    $args->limit(),
                    $args->offset(),
                    (string) $args->enum('sort', ['date_desc', 'date_asc', 'total_desc'], 'date_desc'),
                    $ctx->canReadPersonalData()
                ),
                logArguments: false
            ),
            new ToolDefinition(
                'order_get',
                'Get an order',
                'Returns an order (read only): lines, totals, discounts, carrier and tracking number, invoice and status history. '
                . 'Addresses are only returned when this connection holds personal_data.read.',
                [
                    'id_order' => Schema::id('Order id.'),
                    'reference' => Schema::string('Order reference, used when id_order is not given.'),
                ],
                [],
                Capability::ORDERS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->orders->get(
                    $args->int('id_order', null, 1),
                    $args->string('reference', null, 32),
                    $ctx->idShop,
                    $ctx->idLang,
                    $ctx->canReadPersonalData()
                ),
                logArguments: false
            ),
            new ToolDefinition(
                'order_states_list',
                'List order statuses',
                'Lists the order statuses with their flags (paid, shipped, delivered, counted as valid).',
                [],
                [],
                Capability::ORDERS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->orders->states($ctx->idLang)
            ),
            new ToolDefinition(
                'order_create_options',
                'Order creation options',
                'Lists what order_create needs: active payment methods, order statuses and carriers. Call it before order_create.',
                [],
                [],
                Capability::ORDERS_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->writer->formOptions($ctx->idShop, $ctx->idLang)
            ),
            new ToolDefinition(
                'order_create',
                'Create an order',
                'Creates an order for an existing customer, like "Orders > Add new order" in the back office: PrestaShop builds a cart, '
                . 'checks stock and vouchers, computes prices, taxes and shipping, then validates it with the chosen payment method '
                . '(the customer receives the usual confirmation email). Get payment_module, id_order_state and carriers from order_create_options, '
                . 'and the addresses from address_list. Give dry_run=true first to show the user the lines, prices, shipping and total '
                . 'PrestaShop computes (it builds then deletes a temporary cart, which modules following carts may see), then call again '
                . 'with dry_run=false once they confirm. Not replayable: pass an idempotency_key '
                . '(a new UUID per order) and send the same key when retrying after a lost answer, so the order is not created twice. '
                . 'When the shop requires a confirmation_token, the token of the lost call is spent: run dry_run=true again with the same '
                . 'arguments and idempotency key first (it says whether that key already created the order), then the write with its new '
                . 'confirmation_token returns the order already created instead of a second one.',
                [
                    'id_customer' => Schema::id('Customer id.'),
                    'products' => [
                        'type' => 'array',
                        'description' => 'Order lines (50 maximum).',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'id_product' => Schema::id('Product id.'),
                                'id_product_attribute' => Schema::integer('Combination id, required for products with combinations.', 0),
                                'quantity' => Schema::integer('Quantity.', 1, 10000),
                            ],
                            'required' => ['id_product', 'quantity'],
                        ],
                    ],
                    'payment_module' => Schema::string('Technical name of the payment method, e.g. ps_wirepayment (see order_create_options).'),
                    'id_order_state' => Schema::id('Initial status (see order_create_options), e.g. awaiting payment or payment accepted.'),
                    'id_address_delivery' => Schema::id('Delivery address. Defaults to the first address of the customer.'),
                    'id_address_invoice' => Schema::id('Invoice address. Defaults to the delivery address.'),
                    'id_carrier' => Schema::id('Carrier. Defaults to the one PrestaShop selects for the cart.'),
                    'cart_rule_codes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Voucher codes to apply.'],
                    'message' => Schema::string('Message from the customer attached to the order.'),
                    'dry_run' => Schema::boolean(DryRun::SCHEMA_DEFAULT_FALSE, false),
                    'idempotency_key' => Schema::string(
                        'Unique key of this order (8 to 64 letters, digits or . _ : -, e.g. a UUID). Sent again with the same arguments, '
                        . 'it returns the order already created instead of creating another one. Kept 30 days.'
                    ),
                ],
                ['id_customer', 'products', 'payment_module', 'id_order_state'],
                Capability::ORDERS_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->writer->create(
                    $args->requireInt('id_customer', 1),
                    $this->lines($args),
                    $args->int('id_address_delivery', null, 1),
                    $args->int('id_address_invoice', null, 1),
                    $args->int('id_carrier', null, 1),
                    $args->requireString('payment_module', 64),
                    $args->requireInt('id_order_state', 1),
                    $this->codes($args),
                    $args->string('message', null, 1600),
                    $ctx->idShop,
                    $ctx->employee,
                    (bool) $args->bool('dry_run', false),
                    $args->string('idempotency_key', null, 64)
                ),
                readOnly: false,
                idempotent: false,
                logArguments: false,
                openWorld: true
            ),
            new ToolDefinition(
                'order_update',
                'Update an order',
                'Changes the status of an order (the customer receives the email of the new status, if it has one), sets the tracking number '
                . '(with the "in transit" email when the carrier has a tracking URL), writes the internal note (back office only) '
                . 'or sends a message to the customer (email + customer account). Products and prices are changed in the back office. '
                . 'The status Canceled is refused: cancel an order with order_cancel. Give dry_run=true to show the user what would '
                . 'change and which emails would be sent first.',
                [
                    'id_order' => Schema::id('Order id.'),
                    'id_order_state' => Schema::id('New status (see order_states_list), except Canceled (use order_cancel).'),
                    'tracking_number' => Schema::string('Carrier tracking number.'),
                    'internal_note' => Schema::string('Internal note, visible only in the back office (replaces the current one).'),
                    'message_to_customer' => Schema::string('Message sent to the customer by email and shown in their account.'),
                    'dry_run' => Schema::boolean(DryRun::SCHEMA_DEFAULT_FALSE, false),
                ],
                ['id_order'],
                Capability::ORDERS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->writer->update(
                    $args->requireInt('id_order', 1),
                    $args->int('id_order_state', null, 1),
                    $args->string('tracking_number', null, 64),
                    $args->string('internal_note', null, 65000),
                    $args->string('message_to_customer', null, 1600),
                    $ctx->idShop,
                    $ctx->employee,
                    (bool) $args->bool('dry_run', false)
                ),
                readOnly: false,
                destructive: true,
                idempotent: false,
                logArguments: false,
                openWorld: true
            ),
            new ToolDefinition(
                'order_cancel',
                'Cancel an order',
                'Cancels an order (status Canceled, the customer is notified as for the back office). Orders are never deleted: '
                . 'invoices and their numbering must stay complete. Cancelling refunds nothing: a paid order that is not fully refunded '
                . 'is refused unless confirm_paid=true. To refund it, use the refund tool that available_actions of order_edit_options '
                . 'allows (order_refund_partial, or order_refund_standard while not delivered with merchandise returns enabled); '
                . 'to remove products from an unpaid order use order_cancel_products. Runs as a dry run by default: show the user what '
                . 'it would do, then call again with dry_run=false once they confirm.',
                [
                    'id_order' => Schema::id('Order id.'),
                    'confirm_paid' => Schema::boolean('Cancel a paid order that is not fully refunded, without any refund (default false).'),
                    'dry_run' => Schema::boolean(DryRun::SCHEMA_DEFAULT_TRUE, true),
                ],
                ['id_order'],
                Capability::ORDERS_DELETE,
                fn (Args $args, AuthContext $ctx): array => $this->writer->cancel(
                    $args->requireInt('id_order', 1),
                    $ctx->idShop,
                    $ctx->employee,
                    (bool) $args->bool('confirm_paid', false),
                    (bool) $args->bool('dry_run', true)
                ),
                readOnly: false,
                destructive: true,
                idempotent: false,
                // The back office cancels an order with "update" AND "delete" on the Orders page.
                alsoRequires: [Capability::ORDERS_UPDATE],
                openWorld: true
            ),
        ];
    }

    /**
     * @return list<array{id_product: int, id_product_attribute: int, quantity: int}>
     */
    private function lines(Args $args): array
    {
        $raw = $args->raw('products');
        if (!is_array($raw) || !array_is_list($raw) || [] === $raw || count($raw) > OrderWriteService::MAX_LINES) {
            throw new InvalidArgumentsException(
                sprintf('Argument "products" must be a list of 1 to %d lines.', OrderWriteService::MAX_LINES),
                'Pass products as [{"id_product": 12, "quantity": 2}].',
                ['products' => 'invalid']
            );
        }

        $lines = [];
        foreach ($raw as $index => $line) {
            if (!is_array($line)) {
                throw new InvalidArgumentsException(sprintf('products[%d] must be an object.', $index), 'Pass {"id_product": 12, "quantity": 2}.', ['products' => 'invalid line']);
            }
            $lineArgs = new Args($line);
            $lines[] = [
                'id_product' => $lineArgs->requireInt('id_product', 1),
                'id_product_attribute' => (int) $lineArgs->int('id_product_attribute', 0, 0),
                'quantity' => $lineArgs->requireInt('quantity', 1, 10000),
            ];
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function codes(Args $args): array
    {
        $raw = $args->raw('cart_rule_codes');
        if (null === $raw) {
            return [];
        }
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > 10) {
            throw new InvalidArgumentsException('Argument "cart_rule_codes" must be a list of up to 10 codes.', 'Pass ["SUMMER10"].', ['cart_rule_codes' => 'invalid']);
        }

        $codes = array_values(array_map(static fn (mixed $code): string => trim((string) $code), $raw));
        if (in_array('', $codes, true)) {
            throw new InvalidArgumentsException('Voucher codes cannot be empty.', 'Remove the empty code from cart_rule_codes.', ['cart_rule_codes' => 'empty code']);
        }

        return $codes;
    }
}
