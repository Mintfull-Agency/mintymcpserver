<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Order\CoreOrderCommands;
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

/**
 * Products of an order (Products block of the order page): add, change, remove a line.
 *
 * Only listed where the core lets order lines be edited outside the back office: from
 * PrestaShop 9.2 the line handlers also need the shipment services of the back-office container.
 */
final class OrderLineTools implements ToolProviderInterface
{
    /** Lists the tools even where the core cannot run them: only to reserve their names. */
    private bool $ignoreAvailability = false;

    public function __construct(
        private readonly OrderEditor $editor,
        private readonly CoreOrderCommands $core,
    ) {
    }

    /**
     * The same provider listing its tools whatever the core version, so that their names stay
     * built-in (ToolRegistry::reserveNamesOf) where the line handlers are missing: no other module
     * may then register a tool under one of these names.
     */
    public function forNameReservation(): self
    {
        $provider = clone $this;
        $provider->ignoreAvailability = true;

        return $provider;
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $core = new CoreOrderCommands($logger);
        $locator = new OrderLocator(new OrderRepository($db), new OrderInspector());

        return new self(
            new OrderEditor($locator, new OrderEditRepository($db), $core, new OrderTextValidator(), PriceGuard::create($db, $logger), new PriceReader(new TaxRateResolver())),
            $core
        );
    }

    public function getTools(): array
    {
        if (!$this->ignoreAvailability && !$this->core->canEditLines()) {
            return [];
        }

        $order = Schema::id('Order id (see orders_search).');
        $prices = [
            'unit_price_tax_excl' => Schema::number('Unit price tax excluded, in the order currency.', 0.0),
            'unit_price_tax_incl' => Schema::number('Unit price tax included, in the order currency. Given alone, the other one is worked out with the tax rate.', 0.0),
            PriceGuard::CONFIRM_ARGUMENT => PriceGuard::schema(),
        ];
        $limitHelp = ' A unit price that takes more than the shop "Maximum discount (%)" off what the customer of the order pays now for the product '
            . '(reductions running included, tax excluded, on the shop and in the currency of the order) is refused unless confirm_over_limit is true, which the user must confirm first (recorded in the audit log).';

        return [
            new ToolDefinition(
                'order_add_product',
                'Order: add a product',
                'Adds a product to an order that has not been shipped, as "Add a product" of the order page: stock and totals follow. '
                . 'Give the unit price (catalog price from product_get). Not replayable. Confirm the product, quantity and price with the user first.' . $limitHelp,
                [
                    'id_order' => $order,
                    'id_product' => Schema::id('Product id.'),
                    'id_product_attribute' => Schema::integer('Combination id, required for a product with combinations.', 0),
                    'quantity' => Schema::integer('Quantity.', 1, 10000),
                    'id_order_invoice' => Schema::id('Existing invoice of the order to put the line on; left out on an invoiced order, a new invoice is made.'),
                    'free_shipping' => Schema::boolean('Free shipping on the new invoice (only when id_order_invoice is left out on an invoiced order).'),
                ] + $prices,
                ['id_order', 'id_product', 'quantity'],
                Capability::ORDERS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->editor->addProduct(
                    $args->requireInt('id_order', 1),
                    $args->requireInt('id_product', 1),
                    (int) $args->int('id_product_attribute', 0, 0),
                    $args->requireInt('quantity', 1, 10000),
                    $args->float('unit_price_tax_excl', null, 0.0),
                    $args->float('unit_price_tax_incl', null, 0.0),
                    $args->int('id_order_invoice', null, 1),
                    (bool) $args->bool('free_shipping', false),
                    $ctx->idShop,
                    $ctx->employee,
                    GuardedCall::of('order_add_product', $args, $ctx)
                ),
                readOnly: false,
                idempotent: false
            ),
            new ToolDefinition(
                'order_update_product',
                'Order: change a product line',
                'Changes the quantity, the unit price or the invoice of a line of an order that has not been delivered, as the Edit action of '
                . 'the order page; values are absolute, fields left out are kept, stock and totals follow. Confirm with the user first. '
                . 'To give money back for products the customer will not receive, use the refund tools instead.' . $limitHelp,
                [
                    'id_order' => $order,
                    'id_order_detail' => Schema::id('Line of the order (see order_edit_options).'),
                    'quantity' => Schema::integer('New quantity, at least 1 (order_delete_product removes the line).', 1, 10000),
                    'id_order_invoice' => Schema::id('Move the line to this invoice of the order.'),
                ] + $prices,
                ['id_order', 'id_order_detail'],
                Capability::ORDERS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->editor->updateProduct(
                    $args->requireInt('id_order', 1),
                    $args->requireInt('id_order_detail', 1),
                    $args->int('quantity', null, 0, 10000),
                    $args->float('unit_price_tax_excl', null, 0.0),
                    $args->float('unit_price_tax_incl', null, 0.0),
                    $args->int('id_order_invoice', null, 1),
                    $ctx->idShop,
                    $ctx->employee,
                    GuardedCall::of('order_update_product', $args, $ctx)
                ),
                readOnly: false,
                destructive: true
            ),
            new ToolDefinition(
                'order_delete_product',
                'Order: remove a product line',
                'Removes a line from an order that has not been delivered, as the Delete action of the order page: no credit slip, no voucher, '
                . 'the totals are recomputed. dry_run is true by default and describes the line; call again with dry_run=false once the user confirmed. '
                . 'The last line cannot be removed (cancel the order instead).',
                [
                    'id_order' => $order,
                    'id_order_detail' => Schema::id('Line of the order (see order_edit_options).'),
                    'dry_run' => Schema::boolean('Only describe the removal (default true).', true),
                ],
                ['id_order', 'id_order_detail'],
                Capability::ORDERS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->editor->deleteProduct(
                    $args->requireInt('id_order', 1),
                    $args->requireInt('id_order_detail', 1),
                    (bool) $args->bool('dry_run', true),
                    $ctx->idShop,
                    $ctx->employee
                ),
                readOnly: false,
                destructive: true,
                idempotent: false,
                // The Delete action of the order page requires "delete" on Orders.
                alsoRequires: [Capability::ORDERS_DELETE]
            ),
        ];
    }
}
