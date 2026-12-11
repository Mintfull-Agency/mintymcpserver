<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\History\BatchRevert;
use Mintfull\MintyMcpServer\History\ChangeReverter;
use Mintfull\MintyMcpServer\History\ChangeSet;
use Mintfull\MintyMcpServer\History\ChangeSetPresenter;
use Mintfull\MintyMcpServer\History\ChangeStore;
use Mintfull\MintyMcpServer\History\DeletionPolicy;
use Mintfull\MintyMcpServer\History\HistoryAccess;
use Mintfull\MintyMcpServer\History\PrestaShopObjects;
use Mintfull\MintyMcpServer\History\RevertFailed;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\RightInterface;
use Mintfull\MintyMcpServer\Support\Args;

/**
 * History of the changes made through the MCP server, and their undo.
 *
 * No right of their own: each change set is shown and undone only with the rights of the tool that
 * made it (HistoryAccess), so these tools never give more power than the original write.
 */
final class HistoryTools implements ToolProviderInterface
{
    public const LIST_TOOL = 'changes_list';
    public const REVERT_TOOL = 'change_revert';
    public const BATCH_TOOL = 'changes_revert_batch';

    public function __construct(
        private readonly ChangeStore $store,
        private readonly ChangeReverter $reverter,
        private readonly HistoryAccess $access,
        private readonly ?BatchRevert $batch = null,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger, ToolRegistry $registry): self
    {
        $store = new ChangeStore($db);
        $reverter = new ChangeReverter($store, new PrestaShopObjects(), $logger);
        $access = new HistoryAccess($store, $registry);

        return new self($store, $reverter, $access, new BatchRevert($store, $reverter, $access));
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                self::LIST_TOOL,
                'History: list the changes made through MCP',
                'The last changes made on this shop through this MCP server, newest first: date, tool, employee, objects and fields changed '
                . '(operation "product_links": the categories, tags, accessories or features of a product, named in fields), '
                . 'and whether each one can still be undone with change_revert (a deletion says why it cannot be recreated, or what its recreation '
                . 'does not put back). Kept: the last ' . ChangeStore::KEEP_PER_OBJECT . ' versions of each object, '
                . ChangeStore::KEEP_DAYS . ' days at most. Stock changes are listed with the quantity each line moved by, module switches '
                . 'with the shops concerned. Not recorded: orders, refunds, payments and cache. '
                . 'Give object_type and object_id to see the history of one object (object_type as returned here, e.g. "Product").',
                [
                    'object_type' => Schema::string('Type of object, as returned by this tool (e.g. "Product", "Category", "CMS", "Configuration").'),
                    'object_id' => Schema::id('Id of the object (with object_type).'),
                    'this_connection_only' => Schema::boolean('true to list only the changes made through this connection (this conversation, or this access key).'),
                    'last_minutes' => Schema::integer('Only the changes of the last N minutes (e.g. 30 for "what you just did").', 1, 43200),
                ] + Schema::pagination(10, 10),
                [],
                null,
                fn (Args $args, AuthContext $ctx): array => $this->listChanges($args, $ctx)
            ),
            new ToolDefinition(
                self::REVERT_TOOL,
                'History: undo a change',
                'Put back the values a change replaced (change_id from changes_list, or from the answer of the tool that made it): changed fields '
                . 'get their old values, the categories, tags, accessories and features of a product get their former list back (a custom feature '
                . 'value deleted by the change is created again with its texts), created objects are removed, configuration values are restored, '
                . 'and deleted light objects are recreated with the same id, languages and shops (brand, supplier, address, cart rule with its '
                . 'conditions, CMS page with its footer links, empty CMS category, SEO page). Logos and the carts that used a deleted address are '
                . 'not put back: say so (not_restored). Refused when a value or a list was changed again since (back office, later change), or '
                . 'when the id of a deleted object is taken again: the later changes are named so they can be undone first. A stock change is '
                . 'undone by the opposite stock movement in your employee name, whatever was sold since (the quantity is not checked; a stock '
                . 'shared with other shops is listed in the preview). A module switch is put back on the same shops, unless it was switched again '
                . 'since; refused when it needs a confirmation (payment, carrier or critical module to disable, overrides, this MCP module): use '
                . 'module_set_active then. Deleting a product, category, customer, feature, attribute or catalog price rule cannot be undone (it '
                . 'takes other data with it), nor orders, refunds and e-mails. Run it first with dry_run true (the default) and show the user what '
                . 'will be put back, then with dry_run false after their go. The undo is itself recorded, so it can be undone too, except when it '
                . 'removed objects the change had created.',
                [
                    'change_id' => Schema::id('Change id, from changes_list.'),
                    'dry_run' => Schema::boolean('true (default) to show what would be put back without changing anything.', true),
                ],
                ['change_id'],
                null,
                fn (Args $args, AuthContext $ctx): array => $this->revert($args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
            new ToolDefinition(
                self::BATCH_TOOL,
                'History: undo a whole request',
                'Undo several changes at once, for instance everything one request changed (find them with changes_list, this_connection_only '
                . 'true and last_minutes). The changes are undone newest first; a value changed again by a newer change of the same batch is '
                . 'fine, since that change is undone before it. A change and its own undo, both given, cancel out (cancelled_out). Run it first with dry_run true (the default): it says, change by change, what would be '
                . 'put back and what blocks. Show that to the user and wait for their go before dry_run false. With dry_run false it stops at the first refusal: the changes before it stay undone (each undo can '
                . 'be undone too), the others are listed as not undone. Same rights as change_revert, ' . BatchRevert::MAX_CHANGES . ' changes at most.',
                [
                    'change_ids' => Schema::idList('Ids of the changes to undo, from changes_list (any order).'),
                    'dry_run' => Schema::boolean('true (default) to show the plan without changing anything.', true),
                ],
                ['change_ids'],
                null,
                fn (Args $args, AuthContext $ctx): array => $this->revertBatch($args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function revertBatch(Args $args, AuthContext $ctx): array
    {
        $ids = $args->intList('change_ids', BatchRevert::MAX_CHANGES) ?? [];
        if ([] === $ids || null === $this->batch) {
            throw new InvalidArgumentsException('Give the ids of the changes to undo in change_ids.', 'Find them with changes_list (this_connection_only true, last_minutes).');
        }
        if (false !== $args->bool('dry_run', true)) {
            $plan = $this->batch->plan($ctx->idShop, $ids, $ctx->employee, self::rightsOf($ctx));
            foreach ($plan['changes'] as $index => $item) {
                $plan['changes'][$index] = $this->presentBatchItem($item, $ctx);
            }

            return ['dry_run' => true] + $plan;
        }

        $result = $this->batch->apply($ctx->idShop, $ids, $ctx->employee, self::rightsOf($ctx), $ctx->token->id, $ctx->idLang);
        if (null !== $result['stopped_at']) {
            $result['stopped_at'] = $this->presentBatchItem($result['stopped_at'], $ctx);
        }

        return ['dry_run' => false, 'complete' => null === $result['stopped_at']] + $result;
    }

    /**
     * Values of the preview masked as change_revert does (personal data, secrets).
     *
     * @param array<string, mixed> $item
     *
     * @return array<string, mixed>
     */
    private function presentBatchItem(array $item, AuthContext $ctx): array
    {
        if (isset($item['denial']) && is_array($item['denial'])) {
            [$message] = self::denialMessage($item['denial']);
            $item['denial'] = $message;
        }
        if (!isset($item['objects']) || !is_array($item['objects'])) {
            return $item;
        }
        $set = $this->store->find($ctx->idShop, (int) $item['change_id']);
        $preview = ChangeSetPresenter::preview(
            ['change_id' => (int) $item['change_id'], 'can_revert' => (bool) $item['can_revert'], 'blocker' => null, 'later_change_ids' => [], 'objects' => $item['objects']],
            null !== $set && $this->access->showsValues($set),
            $ctx->canReadPersonalData()
        );
        $item['objects'] = $preview['objects'];

        return $item;
    }

    /**
     * @return array<string, mixed>
     */
    private function listChanges(Args $args, AuthContext $ctx): array
    {
        $type = $args->string('object_type', null, 128);
        $id = $args->int('object_id', null, 0);
        $objectRef = null;
        if (null !== $type && '' !== $type) {
            if ('Configuration' === $type || null === $id) {
                throw new InvalidArgumentsException(
                    'Filter on one object: give object_type and object_id (configuration values cannot be filtered).',
                    'Call changes_list without object_type to see every change, configuration ones included.'
                );
            }
            $objectRef = $type . ':' . $id;
        }
        $limit = $args->limit(10, 10);
        $page = intdiv($args->offset(), $limit) + 1;
        $mine = $ctx->employee->isSuperAdmin() ? null : (int) $ctx->employee->id;

        $result = $this->store->page(
            $ctx->idShop,
            $mine,
            $objectRef,
            $page,
            $limit,
            true === $args->bool('this_connection_only', false) ? $ctx->token->id : null,
            $args->int('last_minutes', null, 1, 43200)
        );
        $changes = [];
        $hidden = 0;
        foreach ($result['sets'] as $set) {
            if (null !== $this->access->denial($set, $ctx->employee, self::rightsOf($ctx))) {
                ++$hidden;
                continue;
            }
            $changes[] = ChangeSetPresenter::summary($set, $ctx->canReadPersonalData());
        }

        return [
            'total' => $result['total'],
            'changes' => $changes,
            'hidden_without_rights' => $hidden,
            'kept' => sprintf('Last %d versions of each object, %d days at most.', ChangeStore::KEEP_PER_OBJECT, ChangeStore::KEEP_DAYS),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function revert(Args $args, AuthContext $ctx): array
    {
        $set = $this->store->find($ctx->idShop, $args->requireInt('change_id', 1));
        if (null === $set) {
            throw new NotFoundException(
                'This change is not in the history of this shop.',
                sprintf('Find it with %s: only the last %d versions of each object are kept, %d days at most.', self::LIST_TOOL, ChangeStore::KEEP_PER_OBJECT, ChangeStore::KEEP_DAYS)
            );
        }
        $denial = $this->access->denial($set, $ctx->employee, self::rightsOf($ctx));
        if (null !== $denial) {
            throw new ForbiddenException(...self::denialMessage($denial));
        }

        $showValues = $this->access->showsValues($set);
        if (false !== $args->bool('dry_run', true)) {
            $preview = ChangeSetPresenter::preview($this->reverter->preview($set, (int) $ctx->employee->id, $ctx->employee->isSuperAdmin()), $showValues, $ctx->canReadPersonalData());
            if (!$preview['can_revert']) {
                throw self::refusal($set, $preview, $ctx->canReadPersonalData());
            }

            return ['dry_run' => true] + $preview;
        }

        try {
            $result = $this->reverter->revert($set, (int) $ctx->employee->id, $ctx->token->id, $ctx->idLang, $ctx->employee->isSuperAdmin());
        } catch (RevertFailed $e) {
            if (null === $e->partialChangeId && !$e->preview['can_revert']) {
                throw self::refusal($set, ChangeSetPresenter::preview($e->preview, $showValues, $ctx->canReadPersonalData()), $ctx->canReadPersonalData());
            }

            throw new ToolException(
                sprintf('The undo of change %d stopped half way: %s', $set->id, $e->getMessage()),
                null === $e->partialChangeId
                    ? 'Nothing was put back. Check the objects in the back office.'
                    : sprintf('What was already put back is recorded as change %1$d: change_revert with change_id %1$d cancels it. The rest of change %2$d is not undone and cannot be undone automatically any more: fix it by hand. Check the objects in the back office.', $e->partialChangeId, $set->id)
            );
        }

        $revert = null === $result['revert_change_id'] ? null : $this->store->find($ctx->idShop, $result['revert_change_id']);

        return [
            'dry_run' => false,
            'reverted_change_id' => $set->id,
            'revert_change_id' => $result['revert_change_id'],
            'undo_this_undo' => null !== $revert && $revert->isUndoable()
                ? sprintf('change_revert with change_id %d puts the values of change %d back.', $revert->id, $set->id)
                : 'This undo cannot itself be undone (it removed what the change had created): recreate it with the matching tool if needed.',
        ] + ChangeSetPresenter::preview($result['preview'], $showValues, $ctx->canReadPersonalData());
    }

    /**
     * @return \Closure(RightInterface): bool
     */
    private static function rightsOf(AuthContext $ctx): \Closure
    {
        return static fn (RightInterface $right): bool => $ctx->can($right);
    }

    /**
     * @param array{reason: string, right: string|null} $denial
     *
     * @return array{0: string, 1: string}
     */
    private static function denialMessage(array $denial): array
    {
        return match ($denial['reason']) {
            HistoryAccess::DENIED_NOT_YOURS => [
                'This change was made by another employee: only they, or a super administrator, can undo it.',
                'Ask them, or a super administrator, to undo it from the History tab of the module.',
            ],
            HistoryAccess::DENIED_UNKNOWN_TOOL => [
                'The tool that made this change is no longer available (module removed, or its original change is too old), so the rights to undo it cannot be checked.',
                'A super administrator can undo it from the History tab of the module.',
            ],
            HistoryAccess::DENIED_UNCOVERED_OBJECT => [
                sprintf('Undoing this change would create or delete a %s, which no right of this connection covers.', (string) $denial['right']),
                'A super administrator can undo it from the History tab of the module.',
            ],
            default => [
                sprintf('Undoing this change needs the right "%s", as the tools that create, update or delete these objects.', (string) $denial['right']),
                'Ask the shop administrator for this right on your connection, or undo it from the back office.',
            ],
        };
    }

    /**
     * @param array{change_id: int, can_revert: bool, blocker: string|null, later_change_ids: list<int>, objects: list<array<string, mixed>>} $preview
     */
    private static function refusal(ChangeSet $set, array $preview, bool $showPersonal): ConflictException
    {
        $conflicts = [];
        foreach ($preview['objects'] as $object) {
            foreach (is_array($object['conflicts'] ?? null) ? $object['conflicts'] : [] as $conflict) {
                $field = is_array($conflict) ? (string) ($conflict['field'] ?? '') : '';
                $conflicts[(string) $object['type'] . ' ' . (int) $object['id'] . ('' === $field ? '' : ' ' . $field)] = is_array($conflict) ? (string) ($conflict['reason'] ?? '') : '';
            }
        }

        $recreation = self::recreationConflicts($preview);
        $overlaps = self::overlappingPrices($preview);
        // Another price written since: undoing later changes would not lift it, only changing that price would.
        $overlapHint = 'Show the user the other specific price; if they want this one back, change or delete the other one first (specific_price_update, specific_price_delete), then undo again. Nothing was changed.';
        if ('changed_since' === $preview['blocker'] && '' !== $recreation) {
            return new ConflictException(
                sprintf('A deleted object cannot be recreated: %s.', $recreation),
                match (true) {
                    '' !== $overlaps => $overlapHint,
                    [] === $preview['later_change_ids'] => 'This happened outside MCP (back office). Show the user what stands in the way; nothing was changed.',
                    default => sprintf('Undo the later changes first (change_id %s, newest first), then this one.', implode(', ', $preview['later_change_ids'])),
                },
                $conflicts
            );
        }

        if ('changed_since' === $preview['blocker'] && '' !== $overlaps) {
            return new ConflictException(
                sprintf('Putting the old values back would make specific prices overlap: %s. PrestaShop would pick one of them by its dates only.', $overlaps),
                $overlapHint,
                $conflicts
            );
        }

        [$message, $hint] = match ($preview['blocker']) {
            ChangeSet::NOTE_REVERTED => [
                sprintf('Change %d was already undone by change %d.', $set->id, (int) $set->revertedById),
                sprintf('To put its values back again, undo change %d.', (int) $set->revertedById),
            ],
            ChangeSet::NOTE_IN_PROGRESS => [
                sprintf('Change %d is being undone already, or an undo of it stopped without saying how it ended.', $set->id),
                'Check the objects with changes_list and the back office before doing anything else.',
            ],
            ChangeSet::NOTE_TRUNCATED => [
                'This change touched too many objects to be undone automatically: it is listed for traceability only.',
                'Fix the objects by hand, or with the tools that changed them.',
            ],
            ChangeSet::NOTE_TOO_LARGE => [
                'One of the values of this change, or all of them together, are too large to be kept, so it cannot be undone automatically.',
                'Fix the objects by hand, or with the tools that changed them.',
            ],
            ChangeSet::NOTE_DELETION => [
                sprintf('This change deleted objects that cannot be recreated: %s.', self::unrestorableDeletions($set, $showPersonal)),
                'Recreate them with the matching create tool, and put the other objects of the change back by hand if the user wants.',
            ],
            ChangeSet::NOTE_INCOMPLETE => [
                'Part of this change could not be recorded, so undoing the rest would leave the shop half way.',
                'Fix the objects by hand, or with the tools that changed them.',
            ],
            ChangeSet::NOTE_MULTISHOP => [
                'This change wrote the values of several shops at once: undoing it here would only fix this shop.',
                'Fix the other shops by hand, or with the tools that changed them, shop by shop.',
            ],
            ChangeSet::NOTE_ERASED => [
                'Part of this change concerned a customer who was deleted since: their versions were removed from the history (GDPR), so the rest cannot be undone as a whole.',
                'Fix the other objects by hand, or with the tools that changed them.',
            ],
            // Stock (phase 2)
            ChangeReverter::BLOCKER_STOCK_PACK => [
                'This pack takes its quantity from the products it holds: it has no stock of its own to move back.',
                'Change the stock of the products of the pack instead, with stock_set_quantity.',
            ],
            ChangeReverter::BLOCKER_STOCK_SHOPS => [
                'This stock is shared with shops your employee account cannot manage.',
                'Undo it from the back office with an account allowed on all the shops of the group.',
            ],
            // Modules (phase 2)
            ChangeReverter::BLOCKER_USE_MODULE_TOOL => [
                'Switching this module back needs an explicit confirmation (payment, carrier or critical module, core overrides, or this MCP module itself), which an undo cannot give.',
                'Use module_set_active (dry_run true first, then acknowledge_impact once the user agreed), or Modules > Module Manager in the back office.',
            ],
            ChangeReverter::BLOCKER_MODULE_NOT_ALLOWED => [
                'Your employee profile is not allowed to configure this module on every shop concerned.',
                'Ask an administrator for the "Configure" right on this module (Advanced Parameters > Team > Permissions > Modules) and for the shops concerned.',
            ],
            ChangeReverter::BLOCKER_SHOPS => [
                'Undoing this change would write objects or values shared with shops your employee account cannot manage, or that left this shop.',
                'Undo it from the back office with an account that manages all the shops concerned.',
            ],
            ChangeReverter::BLOCKER_OTHER_SHOP => [
                'Part of this change was written for another shop: it cannot be undone from this one.',
                'Fix that value from the other shop, by hand or with the tool that changed it.',
            ],
            ChangeReverter::BLOCKER_ACCOUNT => [
                'This change created a customer account: an undo never removes it, the customer may already use it.',
                'Use customer_delete after checking with the user, it applies the checks of the back office.',
            ],
            ChangeSet::NOTE_EXPIRED => [
                sprintf('This change is too old: only the last %d versions of each object are kept, %d days at most.', ChangeStore::KEEP_PER_OBJECT, ChangeStore::KEEP_DAYS),
                'Fix the objects by hand, or with the tools that changed them.',
            ],
            default => [
                'Some values were changed again since this change: undoing it would overwrite that newer work.',
                [] === $preview['later_change_ids']
                    ? 'They were changed outside MCP (back office). Show the user the differences and fix them by hand if they agree.'
                    : sprintf('Undo the later changes first (change_id %s, newest first), then this one.', implode(', ', $preview['later_change_ids'])),
            ],
        };

        return new ConflictException($message, $hint, $conflicts);
    }

    // --- Deletions (phase 2) ---

    /**
     * What stands in the way of recreating the deleted objects of a preview, or ''.
     *
     * @param array{objects: list<array<string, mixed>>} $preview
     */
    private static function recreationConflicts(array $preview): string
    {
        $found = [];
        foreach ($preview['objects'] as $object) {
            if ('recreate' !== ($object['action'] ?? null)) {
                continue;
            }
            foreach (is_array($object['conflicts'] ?? null) ? $object['conflicts'] : [] as $conflict) {
                $found[] = sprintf('%s %d (%s)', (string) $object['type'], (int) $object['id'], match (is_array($conflict) ? ($conflict['reason'] ?? '') : '') {
                    DeletionPolicy::CONFLICT_EXISTS_AGAIN => 'an object with this id exists again',
                    DeletionPolicy::CONFLICT_OWNER_DELETED => 'what it belonged to was deleted since',
                    DeletionPolicy::CONFLICT_LINKED_ROWS_EXIST => 'the ids of its conditions are taken again',
                    DeletionPolicy::CONFLICT_LINK_BLOCK_CHANGED => 'a footer link block that listed it was changed since',
                    DeletionPolicy::CONFLICT_OVERLAPPING_PRICE => sprintf('specific price #%s was written since for the same buyers, quantity and an overlapping period', implode(', #', self::conflictIds($conflict))),
                    default => 'changed since',
                });
            }
        }

        return implode('; ', $found);
    }

    /**
     * Specific prices an undo would make overlap, or ''.
     *
     * @param array{objects: list<array<string, mixed>>} $preview
     */
    private static function overlappingPrices(array $preview): string
    {
        $found = [];
        foreach ($preview['objects'] as $object) {
            foreach (is_array($object['conflicts'] ?? null) ? $object['conflicts'] : [] as $conflict) {
                if (is_array($conflict) && DeletionPolicy::CONFLICT_OVERLAPPING_PRICE === ($conflict['reason'] ?? null)) {
                    $found[] = sprintf('%s %d with #%s', (string) $object['type'], (int) $object['id'], implode(', #', self::conflictIds($conflict)));
                }
            }
        }

        return implode('; ', $found);
    }

    /**
     * @return list<int>
     */
    private static function conflictIds(mixed $conflict): array
    {
        $ids = is_array($conflict) && is_array($conflict['ids'] ?? null) ? $conflict['ids'] : [];

        return array_values(array_map('intval', $ids));
    }

    /**
     * The deletions that block the undo, each with its reason: "Product 12 "Pull" (...)".
     */
    private static function unrestorableDeletions(ChangeSet $set, bool $showPersonal): string
    {
        $names = [];
        foreach ($set->unrestorableDeletions() as $record) {
            $names[] = sprintf(
                '%s %d%s (%s)',
                $record->objectType,
                $record->objectId,
                '' === $record->label ? '' : ' "' . ChangeSetPresenter::label($record->objectType, $record->label, $showPersonal) . '"',
                match (ChangeSet::deletionReason($record)) {
                    DeletionPolicy::REASON_CART_RULE_CONDITIONS => 'cart rule conditions on it were removed with it',
                    DeletionPolicy::REASON_NOT_EMPTY => 'it was deleted with its pages and sub-categories',
                    DeletionPolicy::REASON_PARTIAL => 'it was only taken off some shops, the others keep it',
                    DeletionPolicy::REASON_SNAPSHOT_FAILED => 'its state could not be read before the deletion',
                    DeletionPolicy::REASON_TOO_MANY_LINKS => 'too many carts or rows were linked to it to keep them',
                    DeletionPolicy::REASON_ERASED => 'the customer was deleted: nothing of them is kept (GDPR)',
                    default => 'deleting a ' . $record->objectType . ' also removes data the history does not keep',
                }
            );
        }

        return [] === $names ? 'unknown objects' : implode('; ', $names);
    }
}
