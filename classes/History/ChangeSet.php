<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * One tool call (or one revert) and the objects it changed, as stored in the history.
 */
final class ChangeSet
{
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';

    /** Why a change set cannot be undone (stored, or found when reading). */
    public const NOTE_TRUNCATED = 'too_many_objects';
    public const NOTE_DELETION = 'contains_deletion';
    public const NOTE_TOO_LARGE = 'too_large';
    public const NOTE_EXPIRED = 'expired';
    public const NOTE_REVERTED = 'already_reverted';
    /** Another undo of this set is running (or stopped without saying how it ended). */
    public const NOTE_IN_PROGRESS = 'being_undone';
    /** A write could not be recorded (error in a history hook): undoing the rest would be partial. */
    public const NOTE_INCOMPLETE = 'incomplete';
    /** The call wrote the values of several shops at once: only one shop would be put back. */
    public const NOTE_MULTISHOP = 'several_shops';
    /** Versions of a deleted customer were removed from it (GDPR): what is left would be undone partially. */
    public const NOTE_ERASED = 'personal_data_erased';

    /**
     * @param list<ChangeRecord> $records
     */
    public function __construct(
        public readonly int $id,
        public readonly int $idShop,
        public readonly int $idEmployee,
        public readonly string $employeeName,
        public readonly ?int $idToken,
        public readonly string $tokenName,
        public readonly string $tool,
        public readonly string $status,
        public readonly ?string $note,
        public readonly int $objectCount,
        public readonly ?int $revertsId,
        public readonly ?int $revertedById,
        public readonly string $date,
        public readonly array $records,
        // Long values cut (ChangeStore::outline()): enough to list and check it, never to undo it.
        public readonly bool $outline = false,
    ) {
    }

    /**
     * Why it cannot be undone, or null when it can.
     */
    public function blocker(): ?string
    {
        if (0 === $this->revertedById) {
            return self::NOTE_IN_PROGRESS;
        }
        if (null !== $this->revertedById) {
            return self::NOTE_REVERTED;
        }
        if (null !== $this->note) {
            return $this->note;
        }
        // Older versions of an object are dropped past the retention: the set is no longer whole.
        if (count($this->records) < $this->objectCount) {
            return self::NOTE_EXPIRED;
        }
        foreach ($this->records as $record) {
            if (!$record->operation->isUndoable()) {
                return self::NOTE_DELETION;
            }
            // Not kept (too large) or damaged: nothing to put back.
            if ([] === $record->payload) {
                return self::NOTE_TOO_LARGE;
            }
        }

        return null;
    }

    public function isUndoable(): bool
    {
        return null === $this->blocker() && [] !== $this->records;
    }

    // --- Deletions (phase 2) ---

    /**
     * The deletions that make this set not undoable (NOTE_DELETION), to name them in the refusal.
     *
     * @return list<ChangeRecord>
     */
    public function unrestorableDeletions(): array
    {
        return array_values(array_filter($this->records, static fn (ChangeRecord $record): bool => ChangeOperation::DELETE === $record->operation));
    }

    /**
     * Why a deletion cannot be undone (DeletionPolicy::REASON_*); older entries have none.
     */
    public static function deletionReason(ChangeRecord $record): string
    {
        return is_string($record->payload['reason'] ?? null) ? $record->payload['reason'] : DeletionPolicy::REASON_NOT_LIGHT;
    }
}
