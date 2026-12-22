<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Order\CoreOrderCommands;
use Mintfull\MintyMcpServer\Order\OrderDetailsReader;
use Mintfull\MintyMcpServer\Order\OrderEditor;
use Mintfull\MintyMcpServer\Order\OrderEditRepository;
use Mintfull\MintyMcpServer\Order\OrderInspector;
use Mintfull\MintyMcpServer\Order\OrderLocator;
use Mintfull\MintyMcpServer\Order\OrderTextValidator;
use Mintfull\MintyMcpServer\Pricing\GuardedCall;
use Mintfull\MintyMcpServer\Pricing\PriceGuard;
use Mintfull\MintyMcpServer\Pricing\PriceReader;
use Mintfull\MintyMcpServer\Repository\OrderRepository;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Service\TaxRateResolver;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\DryRun;

/**
 * Editing an order as the back-office order page does (carrier, addresses, payments, discounts,
 * invoice, status email), plus the reads those edits and the refunds need.
 */
final class OrderEditTools implements ToolProviderInterface
{
    public function __construct(
        private readonly OrderDetailsReader $reader,
        private readonly OrderEditor $editor,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $repository = new OrderEditRepository($db);
        $locator = new OrderLocator(new OrderRepository($db), new OrderInspector());
        $core = new CoreOrderCommands($logger);

        return new self(
            new OrderDetailsReader($locator, $repository, $core),
            new OrderEditor($locator, $repository, $core, new OrderTextValidator(), PriceGuard::create($db, $logger), new PriceReader(new TaxRateResolver()))
        );
    }

    public function getTools(): array
    {
        $order = Schema::id('Order id (see orders_search).');

        return [
            new ToolDefinition(
                'order_edit_options',
                'Order: what can be changed',
                'What can be done with an order right now and the identifiers each action needs (read only): its lines with id_order_detail and '
                . 'the quantities left to refund, discounts (id_order_cart_rule), shipments (id_order_carrier), invoices, status lines, '
                . 'the shipping left to refund, whether refund amounts are tax included, and which refund, return, cancel and edit tools apply. '
                . 'Call it before any order edit or refund.',
                ['id_order' => $order],
                ['id_order'],
                Capability::ORDERS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->reader->editOptions($args->requireInt('id_order', 1), $ctx->idShop, $ctx->idLang, $ctx->canReadPersonalData())
            ),
            new ToolDefinition(
                'order_documents_list',
                'Order: list documents',
                'Invoices, delivery slips and credit slips of an order with their number, date and amounts, and the payments recorded (read only). '
                . 'The PDF files themselves are not returned: they are opened from the back office. Without personal_data.read, invoice notes '
                . 'and payment transaction ids are left out (has_note, has_transaction_id and personal_data_masked tell it).',
                ['id_order' => $order],
                ['id_order'],
                Capability::ORDERS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->reader->documents(
                    $args->requireInt('id_order', 1),
                    $ctx->idShop,
                    $ctx->idLang,
                    $ctx->canReadPersonalData()
                )
            ),
            new ToolDefinition(
                'order_set_carrier',
                'Order: change the carrier',
                'Changes the carrier of an order shipment, as "Edit shipping details" of the order page: PrestaShop recomputes the shipping cost and '
                . 'the totals (answered before and after). The tracking number is kept and no email is sent. Only a carrier that delivers the order '
                . 'address for its customer is accepted. Confirm the new carrier and the new total with the user first.',
                [
                    'id_order' => $order,
                    'id_carrier' => Schema::id('New carrier (see carriers_list; a refused call lists the carriers this order can use).'),
                    'id_order_carrier' => Schema::id('Shipment to change, only needed when the order has several (see order_edit_options).'),
                ],
                ['id_order', 'id_carrier'],
                Capability::ORDERS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->editor->setCarrier(
                    $args->requireInt('id_order', 1),
                    $args->requireInt('id_carrier', 1),
                    $args->int('id_order_carrier', null, 1),
                    $ctx->idShop,
                    $ctx->idLang,
                    $ctx->employee
                ),
                readOnly: false,
                destructive: true
            ),
            new ToolDefinition(
                'order_set_address',
                'Order: change an address',
                'Points the delivery or invoice address of an order to another address of its customer, as "Select another address" of the order page: '
                . 'taxes and totals are recomputed (the country can change the tax). A refused call lists the ids and countries of the customer '
                . 'addresses; the answer shows the new address only to a connection holding personal_data.read. Confirm with the user first.',
                [
                    'id_order' => $order,
                    'address_type' => Schema::enum(['delivery', 'invoice'], 'Which address of the order.'),
                    'id_address' => Schema::id('An address of the order customer (see address_list).'),
                ],
                ['id_order', 'address_type', 'id_address'],
                Capability::ORDERS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->editor->setAddress(
                    $args->requireInt('id_order', 1),
                    (string) $args->requireEnum('address_type', ['delivery', 'invoice']),
                    $args->requireInt('id_address', 1),
                    $ctx->idShop,
                    $ctx->idLang,
                    $ctx->employee,
                    $ctx->canReadPersonalData()
                ),
                readOnly: false,
                destructive: true
            ),
            new ToolDefinition(
                'order_add_payment',
                'Order: record a payment',
                'Records a payment received for an order (bank transfer or cheque that arrived, part payment), as the Payment block of the order page. '
                . 'It does not change the order status. Not replayable: a payment recorded twice is counted twice, so check order_documents_list '
                . 'after a lost answer. Confirm the amount with the user first (dry_run=true checks the call and shows what is still owed).',
                [
                    'id_order' => $order,
                    'amount' => Schema::number('Amount received, above 0, in currency.', 0.01),
                    'payment_method' => Schema::string('Payment method, e.g. "Bank transfer" (the payment module name reads best).'),
                    'currency' => Schema::string('ISO code of the currency (default: the order currency).'),
                    'payment_date' => Schema::dateTime('Date of the payment (default: now).'),
                    'transaction_id' => Schema::string('Bank or payment processor reference.'),
                    'id_order_invoice' => Schema::id('Invoice the payment settles, needed when the order has several (see order_documents_list).'),
                    'dry_run' => Schema::boolean(DryRun::SCHEMA_DEFAULT_FALSE, false),
                ],
                ['id_order', 'amount', 'payment_method'],
                Capability::ORDERS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->editor->addPayment(
                    $args->requireInt('id_order', 1),
                    self::requireAmount($args, 'amount'),
                    $args->requireString('payment_method', 255),
                    $args->string('currency', null, 3),
                    $args->dateTime('payment_date'),
                    $args->string('transaction_id', null, 254),
                    $args->int('id_order_invoice', null, 1),
                    $ctx->idShop,
                    $ctx->employee,
                    (bool) $args->bool('dry_run', false)
                ),
                readOnly: false,
                idempotent: false,
                // Bank references are kept out of the audit log.
                logArguments: false
            ),
            new ToolDefinition(
                'order_add_discount',
                'Order: add a discount',
                'Adds a discount to an order (percentage, amount tax included or free shipping), as "Add a discount" of the order page: '
                . 'it lowers what the customer owes and the totals are recomputed. Not replayable: two identical calls apply two discounts. '
                . 'Confirm with the user first (dry_run=true checks the call without adding anything). A discount above the shop "Maximum discount (%)" '
                . '(a percentage as is, an amount against the products total tax included of the order) is refused unless confirm_over_limit is true, '
                . 'which the user must confirm first (recorded in the audit log).',
                [
                    'id_order' => $order,
                    'name' => Schema::string('Name the customer reads on the invoice.'),
                    'type' => Schema::enum(OrderEditor::DISCOUNT_TYPES, 'percent, amount_tax_incl or free_shipping.'),
                    'value' => Schema::number('Percentage (up to 100) or amount tax included; not for free_shipping.', 0.01),
                    'id_order_invoice' => Schema::id('Invoice the discount applies to, when the order has invoices.'),
                    'dry_run' => Schema::boolean(DryRun::SCHEMA_DEFAULT_FALSE, false),
                    PriceGuard::CONFIRM_ARGUMENT => PriceGuard::schema(),
                ],
                ['id_order', 'name', 'type'],
                Capability::ORDERS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->editor->addDiscount(
                    $args->requireInt('id_order', 1),
                    $args->requireString('name', 254),
                    (string) $args->requireEnum('type', OrderEditor::DISCOUNT_TYPES),
                    $args->float('value', null, 0.0),
                    $args->int('id_order_invoice', null, 1),
                    $ctx->idShop,
                    $ctx->employee,
                    (bool) $args->bool('dry_run', false),
                    GuardedCall::of('order_add_discount', $args, $ctx)
                ),
                readOnly: false,
                idempotent: false
            ),
            new ToolDefinition(
                'order_delete_discount',
                'Order: remove a discount',
                'Removes a discount from an order, as the delete action of the discounts table of the order page: it raises what the customer owes '
                . 'and the totals are recomputed. Confirm with the user first.',
                [
                    'id_order' => $order,
                    'id_order_cart_rule' => Schema::id('Discount of the order (discounts[].id_order_cart_rule of order_edit_options).'),
                ],
                ['id_order', 'id_order_cart_rule'],
                Capability::ORDERS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->editor->deleteDiscount(
                    $args->requireInt('id_order', 1),
                    $args->requireInt('id_order_cart_rule', 1),
                    $ctx->idShop,
                    $ctx->employee
                ),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
            new ToolDefinition(
                'order_generate_invoice',
                'Order: generate the invoice',
                'Generates the invoice of an order that has none yet, as "Generate invoice" of the order page (invoices must be enabled). '
                . 'The invoice number is final: confirm with the user first.',
                ['id_order' => $order],
                ['id_order'],
                Capability::ORDERS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->editor->generateInvoice($args->requireInt('id_order', 1), $ctx->idShop, $ctx->employee),
                readOnly: false,
                idempotent: false
            ),
            new ToolDefinition(
                'order_set_invoice_note',
                'Order: set the invoice note',
                'Writes the note printed on an invoice PDF (replaces the current one; empty text removes it), as the Documents tab of the order page.',
                [
                    'id_order' => $order,
                    'id_order_invoice' => Schema::id('Invoice of the order (see order_documents_list).'),
                    'note' => Schema::string('Note, plain text.'),
                ],
                ['id_order', 'id_order_invoice', 'note'],
                Capability::ORDERS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->editor->setInvoiceNote(
                    $args->requireInt('id_order', 1),
                    $args->requireInt('id_order_invoice', 1),
                    (string) $args->string('note', '', 65000),
                    $ctx->idShop,
                    $ctx->employee
                ),
                readOnly: false,
                // The note is free text that may name the customer.
                logArguments: false
            ),
            new ToolDefinition(
                'order_resend_status_email',
                'Order: resend the status email',
                'Sends the customer the email of the current order status again, as "Resend email" of the order status history. '
                . 'Every call sends an email: call it once, after the user asked for it.',
                ['id_order' => $order],
                ['id_order'],
                Capability::ORDERS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->editor->resendStatusEmail($args->requireInt('id_order', 1), $ctx->idShop, $ctx->idLang, $ctx->employee),
                readOnly: false,
                idempotent: false,
                openWorld: true
            ),
        ];
    }

    public static function requireAmount(Args $args, string $key): float
    {
        return $args->float($key, null, 0.01, 1000000000)
            ?? throw new InvalidArgumentsException(sprintf('Argument "%s" is required.', $key), null, [$key => 'required']);
    }
}
