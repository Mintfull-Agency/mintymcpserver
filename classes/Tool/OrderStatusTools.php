<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Order\OrderStateManager;
use Mintfull\MintyMcpServer\Order\OrderStateRepository;
use Mintfull\MintyMcpServer\Order\OrderStateStore;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Order statuses and return statuses (Shop Parameters > Order Settings > Statuses).
 * Listing order statuses is order_states_list; these tools read one in full and manage them.
 */
final class OrderStatusTools implements ToolProviderInterface
{
    private const NAME_MAX = 64;

    public function __construct(
        private readonly OrderStateManager $manager,
        private readonly LanguageResolver $languages,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(new OrderStateManager(new OrderStateRepository($db), new OrderStateStore()), new LanguageResolver());
    }

    public function getTools(): array
    {
        $flags = [];
        $flagHelp = [
            'counts_as_valid' => 'Consider the order as validated (counted in sales).',
            'invoice' => 'Let the customer download the invoice.',
            'hidden' => 'Hide this status in the customer account.',
            'send_email' => 'Email the customer when the order gets this status (needs template).',
            'pdf_invoice' => 'Attach the invoice PDF to that email.',
            'pdf_delivery' => 'Attach the delivery slip PDF to that email.',
            'shipped' => 'Set the order as shipped.',
            'paid' => 'Set the order as paid.',
            'delivered' => 'Set the order as delivered.',
        ];
        foreach ($flagHelp as $flag => $help) {
            $flags[$flag] = Schema::boolean($help);
        }
        $stateFields = [
            'name' => Schema::translatable('Name of the status (a string fills every language).'),
            'color' => Schema::string('Colour, hex code #RRGGBB.'),
            'template' => Schema::translatable('Email template, a file name of the mails folder such as "payment" (a string fills every language).'),
        ] + $flags;
        $returnFields = [
            'name' => Schema::translatable('Name of the return status (a string fills every language).'),
            'color' => Schema::string('Colour, hex code #RRGGBB.'),
            'is_cancelling_return' => Schema::boolean('This status cancels the return (PrestaShop 9.1 and later).'),
        ];
        $orderState = Schema::id('Order status id (see order_states_list).');
        $returnState = Schema::id('Return status id (see order_return_states_list).');
        $dryRun = Schema::boolean('Only check whether it can be deleted (default true).', true);

        return [
            new ToolDefinition(
                'order_state_get',
                'Order status: read',
                'One order status in full (read only): names and email templates per language, colour, the flags that say what reaching it sets off, '
                . 'whether it is built-in, how many orders have it, and whether it can be deleted.',
                ['id_order_state' => $orderState],
                ['id_order_state'],
                Capability::ORDER_STATUSES_READ,
                fn (Args $args, AuthContext $ctx): array => $this->manager->getOrderState($args->requireInt('id_order_state', 1))
            ),
            new ToolDefinition(
                'order_state_create',
                'Order status: create',
                'Creates an order status, as "Add new order status" of the back office. Statuses are shared by every shop. Confirm the name and flags with the user first.',
                $stateFields,
                ['name'],
                Capability::ORDER_STATUSES_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->manager->createOrderState(
                    $this->names($args, $ctx, true),
                    $args->string('color', null, 7),
                    $this->flags($args),
                    $this->templates($args, $ctx),
                    $ctx->employee
                ),
                readOnly: false,
                idempotent: false
            ),
            new ToolDefinition(
                'order_state_update',
                'Order status: update',
                'Changes an order status: only the fields given (names per language, colour, template, flags). It applies to every shop and to the '
                . 'orders that will get it from now on. Confirm with the user first.',
                ['id_order_state' => $orderState] + $stateFields,
                ['id_order_state'],
                Capability::ORDER_STATUSES_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->manager->updateOrderState(
                    $args->requireInt('id_order_state', 1),
                    $this->names($args, $ctx, false),
                    $args->string('color', null, 7),
                    $this->flags($args),
                    $this->templates($args, $ctx),
                    $ctx->employee
                ),
                readOnly: false
            ),
            new ToolDefinition(
                'order_state_delete',
                'Order status: delete',
                'Deletes an order status created by the merchant (it stays in the history of past orders). Statuses of PrestaShop or of a module, '
                . 'and statuses that orders currently have, are refused. dry_run is true by default; call again with dry_run=false once the user confirmed.',
                ['id_order_state' => $orderState, 'dry_run' => $dryRun],
                ['id_order_state'],
                Capability::ORDER_STATUSES_DELETE,
                fn (Args $args, AuthContext $ctx): array => $this->manager->deleteOrderState(
                    $args->requireInt('id_order_state', 1),
                    (bool) $args->bool('dry_run', true),
                    $ctx->employee
                ),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
            new ToolDefinition(
                'order_return_states_list',
                'Return statuses: list',
                'Lists the statuses of merchandise returns (read only), with their colour and whether they are built-in. They are not order statuses.',
                ['language' => Schema::language()],
                [],
                Capability::ORDER_STATUSES_READ,
                fn (Args $args, AuthContext $ctx): array => $this->manager->listReturnStates(
                    $this->languages->resolveIdLang($args->string('language', null, 5), $ctx->idShop, $ctx->idLang)
                )
            ),
            new ToolDefinition(
                'order_return_state_create',
                'Return status: create',
                'Creates a merchandise return status. Statuses are shared by every shop. Confirm with the user first.',
                $returnFields,
                ['name'],
                Capability::ORDER_STATUSES_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->manager->createReturnState(
                    $this->names($args, $ctx, true),
                    $args->string('color', null, 7),
                    $args->bool('is_cancelling_return'),
                    $ctx->employee
                ),
                readOnly: false,
                idempotent: false
            ),
            new ToolDefinition(
                'order_return_state_update',
                'Return status: update',
                'Changes a merchandise return status: only the fields given. Confirm with the user first.',
                ['id_order_return_state' => $returnState] + $returnFields,
                ['id_order_return_state'],
                Capability::ORDER_STATUSES_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->manager->updateReturnState(
                    $args->requireInt('id_order_return_state', 1),
                    $this->names($args, $ctx, false),
                    $args->string('color', null, 7),
                    $args->bool('is_cancelling_return'),
                    $ctx->employee
                ),
                readOnly: false
            ),
            new ToolDefinition(
                'order_return_state_delete',
                'Return status: delete',
                'Deletes a merchandise return status for good. The five built-in ones and those that returns currently have are refused. '
                . 'dry_run is true by default; call again with dry_run=false once the user confirmed.',
                ['id_order_return_state' => $returnState, 'dry_run' => $dryRun],
                ['id_order_return_state'],
                Capability::ORDER_STATUSES_DELETE,
                fn (Args $args, AuthContext $ctx): array => $this->manager->deleteReturnState(
                    $args->requireInt('id_order_return_state', 1),
                    (bool) $args->bool('dry_run', true),
                    $ctx->employee
                ),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
        ];
    }

    /**
     * @return array<int, string>|null null when not given and not required
     */
    private function names(Args $args, AuthContext $ctx, bool $required): ?array
    {
        if (!$args->has('name')) {
            if ($required) {
                throw new InvalidArgumentsException('Argument "name" is required.', 'Pass a name, or one per language ISO code.', ['name' => 'required']);
            }

            return null;
        }

        return $this->languages->toLangValues($args->raw('name'), 'name', $ctx->idShop, $ctx->idLang, true, self::NAME_MAX);
    }

    /**
     * @return array<int, string>|null
     */
    private function templates(Args $args, AuthContext $ctx): ?array
    {
        return $args->has('template')
            ? $this->languages->toLangValues($args->raw('template'), 'template', $ctx->idShop, $ctx->idLang, true, 64)
            : null;
    }

    /**
     * @return array<string, bool> only the flags given
     */
    private function flags(Args $args): array
    {
        $flags = [];
        foreach (array_keys(OrderStateManager::FLAGS) as $flag) {
            $value = $args->bool($flag);
            if (null !== $value) {
                $flags[$flag] = $value;
            }
        }

        return $flags;
    }
}
