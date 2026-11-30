<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\ChangeSet;
use Mintfull\MintyMcpServer\History\ChangeStore;

/**
 * ChangeStore kept in memory: change sets as the reverter and the access rules read them.
 */
final class InMemoryChangeStore extends ChangeStore
{
    /** @var array<int, ChangeSet> */
    public array $sets = [];

    /** @var list<int> */
    public array $later = [];

    private int $nextId = 100;

    public function __construct()
    {
        parent::__construct(new \Db());
    }

    /**
     * @param list<ChangeRecord> $records
     */
    public function add(int $id, array $records, string $tool = 'product_update', int $idEmployee = 1, ?int $revertsId = null, ?int $revertedById = null, ?string $note = null, ?int $objectCount = null): ChangeSet
    {
        return $this->sets[$id] = new ChangeSet(
            $id,
            1,
            $idEmployee,
            'Jane Doe',
            5,
            'Claude',
            $tool,
            ChangeSet::STATUS_DONE,
            $note,
            $objectCount ?? count($records),
            $revertsId,
            $revertedById,
            '2026-11-21 10:00:00',
            $records
        );
    }

    public function save(int $idShop, int $idEmployee, ?int $idToken, string $tool, string $status, array $records, ?string $note, ?int $revertsId = null, bool $keepEmpty = false): ?int
    {
        if ([] === $records && !$keepEmpty) {
            return null;
        }
        $id = $this->nextId++;
        $this->add($id, $records, $tool, $idEmployee, $revertsId, null, $note);

        return $id;
    }

    public function markReverted(int $idSet, int $byIdSet): void
    {
        $set = $this->sets[$idSet];
        $this->add($idSet, $set->records, $set->tool, $set->idEmployee, $set->revertsId, $byIdSet, $set->note, $set->objectCount);
    }

    public function claim(int $idSet): bool
    {
        $set = $this->sets[$idSet] ?? null;
        if (null === $set || null !== $set->revertedById) {
            return false;
        }
        $this->add($idSet, $set->records, $set->tool, $set->idEmployee, $set->revertsId, 0, $set->note, $set->objectCount);

        return true;
    }

    public function release(int $idSet): void
    {
        $set = $this->sets[$idSet] ?? null;
        if (null !== $set && 0 === $set->revertedById) {
            $this->add($idSet, $set->records, $set->tool, $set->idEmployee, $set->revertsId, null, $set->note, $set->objectCount);
        }
    }

    public function parentOf(int $idShop, int $idSet): ?array
    {
        $set = $this->sets[$idSet] ?? null;

        return null === $set ? null : ['tool' => $set->tool, 'reverts' => $set->revertsId];
    }

    public function find(int $idShop, int $idSet): ?ChangeSet
    {
        return $this->sets[$idSet] ?? null;
    }

    public int $outlineReads = 0;

    public function findOutline(int $idShop, int $idSet): ?ChangeSet
    {
        ++$this->outlineReads;

        return $this->find($idShop, $idSet);
    }

    public function laterChangesOf(int $idShop, array $objectRefs, int $afterIdSet, ?int $idEmployee = null): array
    {
        if ([] !== $this->later) {
            return $this->later;
        }
        // As the SQL: later sets still in place that touched one of these objects (or their links).
        $ids = [];
        foreach ($this->sets as $id => $set) {
            if ($id <= $afterIdSet || null !== $set->revertedById || (null !== $idEmployee && $set->idEmployee !== $idEmployee)) {
                continue;
            }
            foreach ($set->records as $record) {
                foreach ($objectRefs as $ref) {
                    if ($record->objectRef() === $ref || str_starts_with($record->objectRef(), $ref . ':')) {
                        $ids[$id] = $id;
                    }
                }
            }
        }
        krsort($ids);

        return array_values($ids);
    }

    /** @var list<int> */
    public array $forgottenCustomers = [];

    public function forgetCustomer(int $idCustomer): void
    {
        $this->forgottenCustomers[] = $idCustomer;
    }
}
