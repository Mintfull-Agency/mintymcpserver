<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\History\ChangeJournal;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\History\ChangeSet;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use PHPUnit\Framework\TestCase;

final class ChangeJournalTest extends TestCase
{
    public function testFinish_CallWhoseWritesCouldNotBeRecorded_IsListedEvenEmpty(): void
    {
        $store = new InMemoryChangeStore();
        $journal = new ChangeJournal($store, new FakeShopObjects(), $this->createStub(ModuleLogger::class));
        $recording = new ChangeRecording('coolplay_video_update', 1, 1, new FakeShopObjects(), ['cpl_video'], new FakeTableRows());
        $recording->markIncomplete();

        $id = $journal->finish($recording, self::context(), true);

        self::assertNotNull($id);
        self::assertSame(ChangeSet::NOTE_INCOMPLETE, $store->sets[$id]->note);
        self::assertFalse($store->sets[$id]->isUndoable());
    }

    public function testFinish_CallThatChangedNothing_IsNotListed(): void
    {
        $journal = new ChangeJournal(new InMemoryChangeStore(), new FakeShopObjects(), $this->createStub(ModuleLogger::class));
        $recording = new ChangeRecording('coolplay_video_update', 1, 1, new FakeShopObjects());

        self::assertNull($journal->finish($recording, self::context(), true));
    }

    private static function context(): AuthContext
    {
        $effective = [Capability::PRODUCTS_UPDATE];
        $employee = new \Employee();
        $employee->id = 1;

        return new AuthContext(
            new Token(1, 1, 1, 'test', 'mcp_test', $effective, [], null, null, null, null, new \DateTimeImmutable()),
            $employee,
            1,
            1,
            new AccessReport($effective, []),
            '127.0.0.1'
        );
    }
}
