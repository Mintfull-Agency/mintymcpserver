<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeJournal;
use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\ChangeSet;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PHPUnit\Framework\TestCase;

/**
 * What a write batch tells about each item: can its change set be undone, and if not, why.
 */
final class ChangeJournalUndoBlockerTest extends TestCase
{
    public function testUndoBlocker_ReadsTheSavedSet(): void
    {
        $store = new InMemoryChangeStore();
        $update = new ChangeRecord(ChangeOperation::UPDATE, 'Product', 4, 'Mug', ['fields' => ['price' => ['before' => '10', 'after' => '12']]]);
        $store->add(1, [$update]);
        $store->add(2, [$update], note: ChangeSet::NOTE_TRUNCATED);
        $store->add(3, [new ChangeRecord(ChangeOperation::DELETE, 'Product', 5, 'Cup', ['fields' => ['name' => 'Cup']])]);
        $journal = new ChangeJournal($store, new FakeShopObjects(), $this->createStub(ModuleLogger::class));

        self::assertNull($journal->undoBlocker(1, 1));
        self::assertSame(ChangeSet::NOTE_TRUNCATED, $journal->undoBlocker(1, 2));
        self::assertSame(ChangeSet::NOTE_DELETION, $journal->undoBlocker(1, 3));
        self::assertSame(ChangeJournal::BLOCKER_UNKNOWN, $journal->undoBlocker(1, 99));
    }
}
