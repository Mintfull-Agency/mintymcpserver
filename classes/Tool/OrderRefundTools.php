<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Order\CoreOrderCommands;
use Mintfull\MintyMcpServer\Order\OrderEditRepository;
use Mintfull\MintyMcpServer\Order\OrderInspector;
use Mintfull\MintyMcpServer\Order\OrderLocator;
use Mintfull\MintyMcpServer\Order\OrderRefunder;
use Mintfull\MintyMcpServer\Repository\OrderRepository;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;

/**
 * Refunds, returns and cancellations of order products (right orders.refund, never orders.update).
 * Every tool is a dry run by default: the answer shows what PrestaShop would refund.
 */
final class OrderRefundTools implements ToolProviderInterface
{
    private const CONFIRM = ' dry_run is true by default and shows the amounts PrestaShop would refund; show them to the user and call again with '
        . 'dry_run=false once they confirm. Not replayable: after a lost answer, check order_documents_list (credit_slips) before retrying.';

    public function __construct(private readonly OrderRefunder $refunder)
    {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $locator = new OrderLocator(new OrderRepository($db), new OrderInspector());

        return new self(new OrderRefunder($locator, new OrderEditRepository($db), new CoreOrderCommands($logger)));
    }

    public function getTools(): array
    {
        $order = Schema::id('Order id (see orders_search).');
        $dryRun = Schema::boolean('Only compute the refund (default true).', true);
        $generation = [
            'credit_slip' => Schema::boolean('Generate a credit slip (default true).'),
            'voucher' => Schema::boolean('Generate a voucher of the refunded amount for the customer (default false).'),
            'voucher_refund_type' => Schema::enum(
                array_keys(OrderRefunder::VOUCHER_REFUND_TYPES),
                'Only for an order paid partly with a voucher: refund the product prices, or the product prices minus the initial voucher '
                . '(default, unless the voucher is larger than the products refunded).'
            ),
        ];

        return [
            new ToolDefinition(
                'order_refund_partial',
                'Order: partial refund',
                'Refunds chosen quantities and amounts of a paid order, and part of its shipping, as "Partial refund" of the order page, with a credit '
                . 'slip and/or a voucher. Amounts are tax included or excluded as order_edit_options says (refund_amounts_tax_included). '
                . 'Stock goes back when the order is not delivered, or with restock.' . self::CONFIRM,
                [
                    'id_order' => $order,
                    'lines' => self::linesSchema(true),
                    'shipping_amount' => Schema::number('Part of the shipping to refund (default 0), at most shipping_refundable of order_edit_options.', 0.0),
                    'restock' => Schema::boolean('Put the quantities back in stock on a delivered order (default false).'),
                    'dry_run' => $dryRun,
                ] + $generation,
                ['id_order'],
                Capability::ORDERS_REFUND,
                fn (Args $args, AuthContext $ctx): array => $this->refunder->refundPartial(
                    $args->requireInt('id_order', 1),
                    self::lines($args, true, false),
                    (float) $args->float('shipping_amount', 0.0, 0.0),
                    (bool) $args->bool('restock', false),
                    (bool) $args->bool('credit_slip', true),
                    (bool) $args->bool('voucher', false),
                    $args->enum('voucher_refund_type', array_keys(OrderRefunder::VOUCHER_REFUND_TYPES)),
                    (bool) $args->bool('dry_run', true),
                    $ctx->idShop,
                    $ctx->employee
                ),
                readOnly: false,
                destructive: true,
                idempotent: false,
                // The order page requires "update" AND "delete" on Orders for refunds, returns and product cancellations.
                alsoRequires: [Capability::ORDERS_DELETE],
                openWorld: true
            ),
            new ToolDefinition(
                'order_refund_standard',
                'Order: standard refund',
                'Refunds whole quantities of lines of a paid order not delivered yet, and its shipping if asked, as "Standard refund" of the order page '
                . '(merchandise returns enabled), with a credit slip and/or a voucher; the quantities go back in stock.' . self::CONFIRM,
                [
                    'id_order' => $order,
                    'lines' => self::linesSchema(false),
                    'refund_shipping' => Schema::boolean('Also refund what is left of the shipping (default false).'),
                    'dry_run' => $dryRun,
                ] + $generation,
                ['id_order', 'lines'],
                Capability::ORDERS_REFUND,
                fn (Args $args, AuthContext $ctx): array => $this->refunder->refundStandard(
                    $args->requireInt('id_order', 1),
                    self::lines($args, false, true),
                    (bool) $args->bool('refund_shipping', false),
                    (bool) $args->bool('credit_slip', true),
                    (bool) $args->bool('voucher', false),
                    $args->enum('voucher_refund_type', array_keys(OrderRefunder::VOUCHER_REFUND_TYPES)),
                    (bool) $args->bool('dry_run', true),
                    $ctx->idShop,
                    $ctx->employee
                ),
                readOnly: false,
                destructive: true,
                idempotent: false,
                // The order page requires "update" AND "delete" on Orders for refunds, returns and product cancellations.
                alsoRequires: [Capability::ORDERS_DELETE],
                openWorld: true
            ),
            new ToolDefinition(
                'order_return_products',
                'Order: return products',
                'Records products sent back by the customer on a delivered order and refunds them (whole quantities, shipping if asked), as '
                . '"Return products" of the order page (merchandise returns enabled), with a credit slip and/or a voucher. Ask the user whether '
                . 'the goods can be sold again: restock is required.' . self::CONFIRM,
                [
                    'id_order' => $order,
                    'lines' => self::linesSchema(false),
                    'restock' => Schema::boolean('Put the returned quantities back in stock.'),
                    'refund_shipping' => Schema::boolean('Also refund what is left of the shipping (default false).'),
                    'dry_run' => $dryRun,
                ] + $generation,
                ['id_order', 'lines', 'restock'],
                Capability::ORDERS_REFUND,
                fn (Args $args, AuthContext $ctx): array => $this->refunder->returnProducts(
                    $args->requireInt('id_order', 1),
                    self::lines($args, false, true),
                    (bool) ($args->bool('restock') ?? throw new InvalidArgumentsException('Argument "restock" is required.', 'Ask the user whether the returned goods can be sold again.', ['restock' => 'required'])),
                    (bool) $args->bool('refund_shipping', false),
                    (bool) $args->bool('credit_slip', true),
                    (bool) $args->bool('voucher', false),
                    $args->enum('voucher_refund_type', array_keys(OrderRefunder::VOUCHER_REFUND_TYPES)),
                    (bool) $args->bool('dry_run', true),
                    $ctx->idShop,
                    $ctx->employee
                ),
                readOnly: false,
                destructive: true,
                idempotent: false,
                // The order page requires "update" AND "delete" on Orders for refunds, returns and product cancellations.
                alsoRequires: [Capability::ORDERS_DELETE],
                openWorld: true
            ),
            new ToolDefinition(
                'order_cancel_products',
                'Order: cancel products',
                'Removes quantities of lines from an order not paid yet, as "Cancel products" of the order page (merchandise returns enabled): '
                . 'totals and stock follow; when no product is left the order gets the status Canceled and the customer an email. '
                . 'dry_run is true by default; call again with dry_run=false once the user confirmed.',
                [
                    'id_order' => $order,
                    'lines' => self::linesSchema(false),
                    'dry_run' => Schema::boolean('Only describe the cancellation (default true).', true),
                ],
                ['id_order', 'lines'],
                Capability::ORDERS_REFUND,
                fn (Args $args, AuthContext $ctx): array => $this->refunder->cancelProducts(
                    $args->requireInt('id_order', 1),
                    self::lines($args, false, true),
                    (bool) $args->bool('dry_run', true),
                    $ctx->idShop,
                    $ctx->employee
                ),
                readOnly: false,
                destructive: true,
                idempotent: false,
                // The order page requires "update" AND "delete" on Orders for refunds, returns and product cancellations.
                alsoRequires: [Capability::ORDERS_DELETE],
                openWorld: true
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function linesSchema(bool $withAmount): array
    {
        $properties = [
            'id_order_detail' => Schema::id('Line of the order (lines[].id_order_detail of order_edit_options).'),
            'quantity' => Schema::integer('Quantity, at most quantity_refundable of the line.', 1),
        ];
        $required = ['id_order_detail', 'quantity'];
        if ($withAmount) {
            $properties['amount'] = Schema::number('Amount to refund for this line, at most quantity x unit price, in the refund tax mode.', 0.01);
            $required[] = 'amount';
        }

        return [
            'type' => 'array',
            'description' => sprintf('Lines to process (%d maximum).', OrderRefunder::MAX_LINES),
            'items' => ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false],
        ];
    }

    /**
     * @return list<array{id_order_detail: int, quantity: int, amount?: float}>
     */
    private static function lines(Args $args, bool $withAmount, bool $required): array
    {
        $raw = $args->raw('lines');
        if (null === $raw && !$required) {
            return [];
        }
        if (!is_array($raw) || !array_is_list($raw) || ($required && [] === $raw) || count($raw) > OrderRefunder::MAX_LINES) {
            throw new InvalidArgumentsException(
                sprintf('Argument "lines" must be a list of 1 to %d lines.', OrderRefunder::MAX_LINES),
                $withAmount ? 'Pass lines as [{"id_order_detail": 12, "quantity": 1, "amount": 9.90}].' : 'Pass lines as [{"id_order_detail": 12, "quantity": 1}].',
                ['lines' => 'invalid']
            );
        }

        $allowed = $withAmount ? ['id_order_detail', 'quantity', 'amount'] : ['id_order_detail', 'quantity'];
        $lines = [];
        foreach ($raw as $index => $line) {
            if (!is_array($line)) {
                throw new InvalidArgumentsException(sprintf('lines[%d] must be an object.', $index), null, ['lines' => 'invalid line']);
            }
            $unknown = array_diff(array_keys($line), $allowed);
            if ([] !== $unknown) {
                throw new InvalidArgumentsException(
                    sprintf('lines[%d]: unknown field(s) %s.', $index, implode(', ', $unknown)),
                    sprintf('A line takes %s.', implode(', ', $allowed)),
                    [sprintf('lines[%d]', $index) => 'unknown field']
                );
            }
            $lineArgs = new Args($line);
            $entry = [
                'id_order_detail' => $lineArgs->requireInt('id_order_detail', 1),
                'quantity' => $lineArgs->requireInt('quantity', 1, 100000),
            ];
            if ($withAmount) {
                $entry['amount'] = OrderEditTools::requireAmount($lineArgs, 'amount');
            }
            $lines[] = $entry;
        }

        return $lines;
    }
}
