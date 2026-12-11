<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Security\ShopAuthority;

/**
 * Order statuses and return statuses (Shop Parameters > Order Settings > Statuses).
 *
 * Statuses are shared by every shop: on a multistore installation a change requires an
 * employee who manages all of them. As in the back office, the statuses of PrestaShop and of
 * modules cannot be deleted, nor the five built-in return statuses; this module also refuses
 * to delete a status that orders or returns currently have.
 */
class OrderStateManager
{
    /** Tool argument => OrderState property. */
    public const FLAGS = [
        'counts_as_valid' => 'logable',
        'invoice' => 'invoice',
        'hidden' => 'hidden',
        'send_email' => 'send_email',
        'pdf_invoice' => 'pdf_invoice',
        'pdf_delivery' => 'pdf_delivery',
        'shipped' => 'shipped',
        'paid' => 'paid',
        'delivered' => 'delivery',
    ];
    /** Return statuses 1 to 5 are created by the installer and used by the core (OrderReturnStatesQueryBuilder). */
    public const BUILT_IN_RETURN_STATES = [1, 2, 3, 4, 5];

    public function __construct(
        private readonly OrderStateRepository $repository,
        private readonly OrderStateStore $store,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getOrderState(int $idOrderState): array
    {
        $row = $this->orderStateRow($idOrderState);
        $names = [];
        $templates = [];
        foreach ($this->repository->orderStateTranslations($idOrderState) as $translation) {
            $names[(string) $translation['iso_code']] = (string) $translation['name'];
            $templates[(string) $translation['iso_code']] = (string) $translation['template'];
        }
        $flags = [];
        foreach (self::FLAGS as $argument => $property) {
            $flags[$argument] = (bool) $row[$property];
        }
        $inUse = $this->repository->ordersInState($idOrderState);
        $refusal = $this->deletionRefusal($row, $inUse);

        return [
            'id_order_state' => $idOrderState,
            'name' => $names,
            'color' => (string) $row['color'],
            'template' => $row['send_email'] ? $templates : null,
            'module_name' => '' === (string) $row['module_name'] ? null : (string) $row['module_name'],
            'built_in' => (bool) $row['unremovable'],
            'orders_with_it' => $inUse,
            'deletable' => null === $refusal,
        ] + $flags + (null === $refusal ? [] : ['not_deletable_because' => $refusal]);
    }

    /**
     * @param array<int, string> $names by id_lang
     * @param array<string, bool> $flags by tool argument
     * @param array<int, string>|null $templates by id_lang
     *
     * @return array<string, mixed>
     */
    public function createOrderState(array $names, ?string $color, array $flags, ?array $templates, \Employee $employee): array
    {
        $this->assertManagesEveryShop($employee);
        $values = ['name' => $names] + $this->flagValues($flags);
        if (null !== $color) {
            $values['color'] = $this->color($color);
        }
        if (null !== $templates) {
            $values['template'] = $templates;
        }

        $id = $this->store->saveOrderState(null, $values);

        return ['created' => true, 'id_order_state' => $id] + $this->getOrderState($id);
    }

    /**
     * @param array<int, string>|null $names by id_lang
     * @param array<string, bool> $flags by tool argument, only those given
     * @param array<int, string>|null $templates by id_lang
     *
     * @return array<string, mixed>
     */
    public function updateOrderState(int $idOrderState, ?array $names, ?string $color, array $flags, ?array $templates, \Employee $employee): array
    {
        if (null === $names && null === $color && [] === $flags && null === $templates) {
            throw new InvalidArgumentsException('Nothing to change.', 'Pass name, color, template or one of the flags.');
        }
        $this->orderStateRow($idOrderState);
        $this->assertManagesEveryShop($employee);

        $values = $this->flagValues($flags);
        if (null !== $names) {
            $values['name'] = $names;
        }
        if (null !== $color) {
            $values['color'] = $this->color($color);
        }
        if (null !== $templates) {
            $values['template'] = $templates;
        }
        $this->store->saveOrderState($idOrderState, $values);

        return ['updated' => true] + $this->getOrderState($idOrderState);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteOrderState(int $idOrderState, bool $dryRun, \Employee $employee): array
    {
        $row = $this->orderStateRow($idOrderState);
        $inUse = $this->repository->ordersInState($idOrderState);
        $refusal = $this->deletionRefusal($row, $inUse);
        if (null !== $refusal) {
            throw new ConflictException(sprintf('Order status #%d cannot be deleted: %s.', $idOrderState, $refusal), 'Hide it from customers instead (order_state_update with hidden=true), or move the orders to another status first.');
        }
        $this->assertManagesEveryShop($employee);

        if ($dryRun) {
            return [
                'dry_run' => true,
                'id_order_state' => $idOrderState,
                'note' => 'The status would leave the lists (it stays in the history of past orders, as in the back office). Call again with the same arguments, dry_run=false and the confirmation_token of this answer once the user has confirmed.',
            ];
        }

        $this->store->deleteOrderState($idOrderState);

        return ['deleted' => true, 'id_order_state' => $idOrderState];
    }

    /**
     * @return array<string, mixed>
     */
    public function listReturnStates(int $idLang): array
    {
        return [
            'return_states' => array_map(fn (array $row): array => [
                'id_order_return_state' => (int) $row['id_order_return_state'],
                'name' => (string) $row['name'],
                'color' => (string) $row['color'],
                'built_in' => in_array((int) $row['id_order_return_state'], self::BUILT_IN_RETURN_STATES, true),
            ] + (array_key_exists('is_cancelling_return', $row) ? ['is_cancelling_return' => (bool) $row['is_cancelling_return']] : []), $this->repository->returnStates($idLang)),
            'note' => 'Return statuses follow merchandise returns requested by customers; they are not order statuses.',
        ];
    }

    /**
     * @param array<int, string> $names by id_lang
     *
     * @return array<string, mixed>
     */
    public function createReturnState(array $names, ?string $color, ?bool $cancelling, \Employee $employee): array
    {
        $this->assertManagesEveryShop($employee);
        $id = $this->store->saveReturnState(null, $this->returnValues($names, $color, $cancelling));

        return ['created' => true, 'id_order_return_state' => $id] + $this->cancellingNote($cancelling);
    }

    /**
     * @param array<int, string>|null $names by id_lang
     *
     * @return array<string, mixed>
     */
    public function updateReturnState(int $idOrderReturnState, ?array $names, ?string $color, ?bool $cancelling, \Employee $employee): array
    {
        if (null === $names && null === $color && null === $cancelling) {
            throw new InvalidArgumentsException('Nothing to change.', 'Pass name, color or is_cancelling_return.');
        }
        $this->returnStateRow($idOrderReturnState);
        $this->assertManagesEveryShop($employee);
        $this->store->saveReturnState($idOrderReturnState, $this->returnValues($names, $color, $cancelling));

        return ['updated' => true, 'id_order_return_state' => $idOrderReturnState] + $this->cancellingNote($cancelling);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteReturnState(int $idOrderReturnState, bool $dryRun, \Employee $employee): array
    {
        $this->returnStateRow($idOrderReturnState);
        if (in_array($idOrderReturnState, self::BUILT_IN_RETURN_STATES, true)) {
            throw new ConflictException(sprintf('Return status #%d is a built-in status of PrestaShop and cannot be deleted.', $idOrderReturnState), 'Rename it instead (order_return_state_update).');
        }
        $inUse = $this->repository->returnsInState($idOrderReturnState);
        if ($inUse > 0) {
            throw new ConflictException(sprintf('Return status #%d is the current status of %d merchandise return(s).', $idOrderReturnState, $inUse), 'Move those returns to another status in the back office first.');
        }
        $this->assertManagesEveryShop($employee);

        if ($dryRun) {
            return [
                'dry_run' => true,
                'id_order_return_state' => $idOrderReturnState,
                'note' => 'The return status would be deleted for good. Call again with the same arguments, dry_run=false and the confirmation_token of this answer once the user has confirmed.',
            ];
        }

        $this->store->deleteReturnState($idOrderReturnState);

        return ['deleted' => true, 'id_order_return_state' => $idOrderReturnState];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function deletionRefusal(array $row, int $ordersInState): ?string
    {
        if ((bool) $row['unremovable']) {
            return 'it is a built-in status of PrestaShop or of a module';
        }
        if ('' !== (string) $row['module_name']) {
            return sprintf('it belongs to the module %s', (string) $row['module_name']);
        }
        if ($ordersInState > 0) {
            return sprintf('%d order(s) currently have it', $ordersInState);
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function orderStateRow(int $idOrderState): array
    {
        return $this->repository->orderState($idOrderState)
            ?? throw new NotFoundException(sprintf('Order status #%d does not exist.', $idOrderState), 'List the statuses with order_states_list.');
    }

    /**
     * @return array<string, mixed>
     */
    private function returnStateRow(int $idOrderReturnState): array
    {
        return $this->repository->returnState($idOrderReturnState)
            ?? throw new NotFoundException(sprintf('Return status #%d does not exist.', $idOrderReturnState), 'List them with order_return_states_list.');
    }

    /**
     * @param array<string, bool> $flags
     *
     * @return array<string, bool>
     */
    private function flagValues(array $flags): array
    {
        $values = [];
        foreach ($flags as $argument => $value) {
            $values[self::FLAGS[$argument]] = $value;
        }

        return $values;
    }

    /**
     * @param array<int, string>|null $names
     *
     * @return array<string, mixed>
     */
    private function returnValues(?array $names, ?string $color, ?bool $cancelling): array
    {
        $values = [];
        if (null !== $names) {
            $values['name'] = $names;
        }
        if (null !== $color) {
            $values['color'] = $this->color($color);
        }
        if (null !== $cancelling) {
            $values['is_cancelling_return'] = $cancelling;
        }

        return $values;
    }

    /**
     * @return array<string, string>
     */
    private function cancellingNote(?bool $cancelling): array
    {
        return null !== $cancelling && !$this->store->supportsCancellingReturn()
            ? ['warning' => 'This PrestaShop version has no "cancelling return" setting: is_cancelling_return was ignored.']
            : [];
    }

    private function color(string $color): string
    {
        if (1 !== preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            throw new InvalidArgumentsException('color must be a hex code like #32CD32.', 'Pass #RRGGBB.', ['color' => 'invalid']);
        }

        return $color;
    }

    /**
     * Statuses are shared by every shop of the installation.
     */
    private function assertManagesEveryShop(\Employee $employee): void
    {
        if (\Shop::getTotalShops(false) > 1) {
            ShopAuthority::assertManagesAll(array_map('intval', \Shop::getShops(false, null, true)), $employee, 'status');
        }
    }
}
