<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

use Mintfull\MintyMcpServer\Security\RightInterface;

/**
 * Undoes several change sets at once: everything one request made through MCP changed.
 *
 * The plan treats the batch as a whole: a value changed again by a newer set of the same batch is
 * fine, since that set is undone first. A change and its own undo, both in the batch, cancel out
 * and are left as they are. The undo then runs newest first, planned again at each step, and stops
 * at the first refusal: what was undone stays undone (each undo is its own change set, so it can
 * be undone too), what follows is left untouched and listed.
 */
class BatchRevert
{
    public const MAX_CHANGES = 50;

    /** Conflicts a newer change of the batch can explain: its undo, run first, lifts them. */
    private const FIELD_CONFLICTS = ['field_changed_since', 'value_changed_since', 'links_changed_since'];

    /** @var array<int, ChangeSet|null> sets read once per plan or apply, for what does not change while it runs */
    private array $read = [];

    public function __construct(
        private readonly ChangeStore $store,
        private readonly ChangeReverter $reverter,
        private readonly HistoryAccess $access,
    ) {
    }

    /**
     * @param list<int> $changeIds
     * @param \Closure(RightInterface): bool $can
     *
     * @return array{can_revert: bool, changes: list<array<string, mixed>>, cancelled_out: list<array{change_id: int, undone_by: int}>}
     */
    public function plan(int $idShop, array $changeIds, \Employee $employee, \Closure $can): array
    {
        $this->read = [];
        [$ids, $cancelled] = $this->withoutCancellingPairs($idShop, self::newestFirst($changeIds), $employee, $can);
        $items = [];
        // Only pairs that cancel out: nothing to write, nothing in the way.
        $canRevert = [] !== $ids || [] !== $cancelled;
        $mayUndo = array_merge($this->mayUndo($idShop, $ids, $employee, $can), self::idsOf($cancelled));
        foreach ($ids as $position => $id) {
            $item = $this->planOne($idShop, $id, array_slice($ids, 0, $position), $mayUndo, $employee, $can);
            $canRevert = $canRevert && $item['can_revert'];
            $items[] = $item;
        }

        return ['can_revert' => $canRevert, 'changes' => $items, 'cancelled_out' => $cancelled];
    }

    /**
     * @param list<int> $changeIds
     * @param \Closure(RightInterface): bool $can
     *
     * @return array{reverted: list<array{change_id: int, revert_change_id: int|null}>, stopped_at: array<string, mixed>|null, not_reverted: list<int>, cancelled_out: list<array{change_id: int, undone_by: int}>}
     */
    public function apply(int $idShop, array $changeIds, \Employee $employee, \Closure $can, ?int $idToken, int $idLang): array
    {
        $this->read = [];
        [$ids, $cancelled] = $this->withoutCancellingPairs($idShop, self::newestFirst($changeIds), $employee, $can);
        $reverted = [];
        // The sets of the batch the employee may undo, and the undos made so far: not later work of
        // someone else. A set of another employee given in the batch does not count, so listing
        // ids cannot tell which of them changed an object.
        // A change and its undo that cancel out are settled too (both checked for access).
        $settled = array_merge($this->mayUndo($idShop, $ids, $employee, $can), self::idsOf($cancelled));
        foreach ($ids as $position => $id) {
            // Planned again at each step: the newer sets are undone by now, what is left is real.
            $item = $this->planOne($idShop, $id, [], $settled, $employee, $can);
            $set = $item['can_revert'] ? $this->store->find($idShop, $id) : null;
            $stop = ['reverted' => $reverted, 'stopped_at' => $item, 'not_reverted' => array_slice($ids, $position), 'cancelled_out' => $cancelled];
            if (null === $set) {
                return $stop;
            }
            try {
                $result = $this->reverter->revert($set, (int) $employee->id, $idToken, $idLang, $employee->isSuperAdmin(), $settled);
            } catch (RevertFailed $e) {
                $stop['stopped_at']['can_revert'] = false;
                $stop['stopped_at']['blocker'] = (string) ($e->preview['blocker'] ?? 'stopped');
                $stop['stopped_at']['stopped_because'] = $e->getMessage();
                $stop['stopped_at']['partial_change_id'] = $e->partialChangeId;

                return $stop;
            }
            $reverted[] = ['change_id' => $id, 'revert_change_id' => $result['revert_change_id']];
            if (null !== $result['revert_change_id']) {
                $settled[] = $result['revert_change_id'];
            }
        }

        return ['reverted' => $reverted, 'stopped_at' => null, 'not_reverted' => [], 'cancelled_out' => $cancelled];
    }

    /**
     * @param list<int> $newer the sets of the batch undone before this one, not undone yet
     * @param list<int> $settled later sets that are not someone else's work (see ChangeReverter::preview())
     * @param \Closure(RightInterface): bool $can
     *
     * @return array<string, mixed>
     */
    private function planOne(int $idShop, int $id, array $newer, array $settled, \Employee $employee, \Closure $can): array
    {
        $set = $this->store->find($idShop, $id);
        if (null === $set) {
            return ['change_id' => $id, 'can_revert' => false, 'blocker' => 'not_found'];
        }
        $denial = $this->access->denial($set, $employee, $can);
        if (null !== $denial) {
            return ['change_id' => $id, 'can_revert' => false, 'blocker' => 'denied', 'denial' => $denial];
        }
        // As change_revert: only a super administrator sees the later changes of other employees.
        // The others' changes still block the undo itself, checked again at each step of apply().
        $preview = $this->reverter->preview($set, (int) $employee->id, $employee->isSuperAdmin(), $settled);
        $blocker = $preview['blocker'];
        $outside = $preview['later_change_ids'];
        $newer = array_values(array_intersect($newer, $settled));
        if ('changed_since' === $blocker && [] === $outside && $this->explainedByNewer($idShop, $set, $preview, $newer)) {
            // Changed again only by newer sets of this batch, undone before it.
            $blocker = null;
        }
        $item = [
            'change_id' => $id,
            'tool' => $set->tool,
            'can_revert' => null === $blocker,
            'blocker' => $blocker,
            // Cut now as the answer will be: 50 previews of long texts would not fit in memory.
            'objects' => ChangeSetPresenter::cutValues($preview['objects']),
        ];
        if (null !== $blocker && [] !== $outside) {
            $item['later_changes_outside_batch'] = $outside;
        }

        return $item;
    }

    /**
     * The sets of the batch the employee may see and undo.
     *
     * @param list<int> $ids
     * @param \Closure(RightInterface): bool $can
     *
     * @return list<int>
     */
    private function mayUndo(int $idShop, array $ids, \Employee $employee, \Closure $can): array
    {
        return array_values(array_filter($ids, function (int $id) use ($idShop, $employee, $can): bool {
            $set = $this->readOnce($idShop, $id);

            return null !== $set && null === $this->access->denial($set, $employee, $can);
        }));
    }

    /**
     * Every conflict comes from a newer set of the batch that wrote the same field (or value, or
     * links) of the same object. A conflict no set explains is work done outside MCP, a deleted
     * object or a rule of the object: undoing the batch would not lift it.
     *
     * @param array{objects: list<array<string, mixed>>} $preview
     * @param list<int> $newer
     */
    private function explainedByNewer(int $idShop, ChangeSet $set, array $preview, array $newer): bool
    {
        $written = [];
        foreach ($newer as $idNewer) {
            foreach ($this->readOnce($idShop, $idNewer)->records ?? [] as $record) {
                $written[$record->objectRef()] = array_merge($written[$record->objectRef()] ?? [], $record->changedFields());
            }
        }
        foreach ($set->records as $index => $record) {
            $conflicts = $preview['objects'][$index]['conflicts'] ?? [];
            foreach (is_array($conflicts) ? $conflicts : [] as $conflict) {
                $reason = is_array($conflict) ? ($conflict['reason'] ?? null) : null;
                $ref = $record->objectRef();
                $explained = match (true) {
                    // Same value written again: its field for an object, the record itself for a
                    // configuration value or a kind of links (their ref names them).
                    'field_changed_since' === $reason => in_array((string) ($conflict['field'] ?? ''), $written[$ref] ?? [], true),
                    in_array($reason, self::FIELD_CONFLICTS, true) => isset($written[$ref]),
                    // A created object written again by a newer set (its fields, links or stock).
                    // A row of a module table deleted, then inserted again (or the reverse) by a newer set.
                    in_array($reason, [DeletionPolicy::CONFLICT_EXISTS_AGAIN, 'deleted_since'], true) && TableRow::isRowType($record->objectType) => isset($written[$ref]),
                    'edited_since_creation' === $reason => [] !== array_filter(
                        array_keys($written),
                        static fn (string $newerRef): bool => $newerRef === $ref || str_starts_with($newerRef, $ref . ':')
                    ),
                    default => false,
                };
                if (!$explained) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * A change and the undo of it, both asked: they cancel out, nothing to write. Taken from the
     * newest, so that a chain (change, undo, undo of the undo) leaves the one that still counts.
     *
     * Only between sets the employee may undo: the link between two sets is not told otherwise.
     *
     * @param list<int> $ids newest first
     * @param \Closure(RightInterface): bool $can
     *
     * @return array{0: list<int>, 1: list<array{change_id: int, undone_by: int}>}
     */
    private function withoutCancellingPairs(int $idShop, array $ids, \Employee $employee, \Closure $can): array
    {
        $left = array_fill_keys($ids, true);
        $cancelled = [];
        foreach ($ids as $id) {
            if (!isset($left[$id])) {
                continue;
            }
            $undo = $this->readOnce($idShop, $id);
            // A whole undo, still in place: a stopped or undone one does not cancel the change out.
            $revertsId = null !== $undo && ChangeSet::STATUS_DONE === $undo->status && null === $undo->revertedById ? $undo->revertsId : null;
            $undone = null === $revertsId || !isset($left[$revertsId]) ? null : $this->readOnce($idShop, $revertsId);
            if (null === $undo || null === $undone || $undone->revertedById !== $id
                || null !== $this->access->denial($undo, $employee, $can) || null !== $this->access->denial($undone, $employee, $can)) {
                continue;
            }
            unset($left[$id], $left[$revertsId]);
            $cancelled[] = ['change_id' => $revertsId, 'undone_by' => $id];
        }

        return [array_keys($left), $cancelled];
    }

    private function readOnce(int $idShop, int $id): ?ChangeSet
    {
        if (!array_key_exists($id, $this->read)) {
            // Outlines: up to 50 sets of long texts stay cheap; each undo loads its set in full.
            $this->read[$id] = $this->store->findOutline($idShop, $id);
        }

        return $this->read[$id];
    }

    /**
     * @param list<array{change_id: int, undone_by: int}> $pairs
     *
     * @return list<int>
     */
    private static function idsOf(array $pairs): array
    {
        return array_merge(array_column($pairs, 'change_id'), array_column($pairs, 'undone_by'));
    }

    /**
     * @param list<int> $changeIds
     *
     * @return list<int>
     */
    private static function newestFirst(array $changeIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $changeIds), static fn (int $id): bool => $id > 0)));
        rsort($ids);

        return array_slice($ids, 0, self::MAX_CHANGES);
    }
}
