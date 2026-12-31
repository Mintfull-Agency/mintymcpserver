<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\History\ChangeReverter;
use Mintfull\MintyMcpServer\History\ChangeSet;
use Mintfull\MintyMcpServer\History\ChangeSetPresenter;
use Mintfull\MintyMcpServer\History\DeletionPolicy;
use Mintfull\MintyMcpServer\History\RevertFailed;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PHPUnit\Framework\TestCase;

/**
 * Rows of module tables written by SQL (SqlWrites): recorded, then undone.
 */
final class RowHistoryTest extends TestCase
{
    private FakeShopObjects $shop;
    private FakeTableRows $rows;
    private InMemoryChangeStore $store;
    private ChangeRecording $recording;
    private ChangeReverter $reverter;

    protected function setUp(): void
    {
        $this->shop = new FakeShopObjects();
        $this->rows = new FakeTableRows();
        $this->store = new InMemoryChangeStore();
        $this->recording = new ChangeRecording('coolplay_video_update', 1, 1, $this->shop, ['cpl_video'], $this->rows);
        $this->reverter = new ChangeReverter($this->store, $this->shop, $this->createStub(ModuleLogger::class), tableRows: $this->rows);
    }

    public function testRecords_RowUpdated_KeepsOnlyTheColumnsThatChanged(): void
    {
        $this->rows->put('cpl_video', self::video(12, '1', 'Intro'));

        $this->recording->rowWillChange('cpl_video', ['id_video' => 12]);
        $this->rows->put('cpl_video', ['date_upd' => '2026-12-30 10:00:00'] + self::video(12, '3', 'Intro'));

        $records = $this->recording->records();

        self::assertCount(1, $records);
        self::assertSame(ChangeOperation::ROW_UPDATE, $records[0]->operation);
        self::assertSame('Table:cpl_video', $records[0]->objectType);
        self::assertSame(12, $records[0]->objectId);
        self::assertSame('id_video 12', $records[0]->label);
        self::assertSame('Table:cpl_video:12', $records[0]->objectRef());
        self::assertSame(['position' => ['before' => '1', 'after' => '3']], $records[0]->payload['columns']);
    }

    public function testRecords_RowWrittenTwice_KeepsTheStateBeforeTheFirstWrite(): void
    {
        $this->rows->put('cpl_video', self::video(12, '1', 'Intro'));
        $this->recording->rowWillChange('cpl_video', ['id_video' => 12]);
        $this->rows->put('cpl_video', self::video(12, '2', 'Intro'));
        $this->recording->rowWillChange('cpl_video', ['id_video' => '12']);
        $this->rows->put('cpl_video', self::video(12, '3', 'Intro'));

        self::assertSame(['position' => ['before' => '1', 'after' => '3']], $this->recording->records()[0]->payload['columns']);
    }

    public function testRecords_WriteThatChangedNothing_IsDropped(): void
    {
        $this->rows->put('cpl_video', self::video(12, '1', 'Intro'));
        $this->recording->rowWillChange('cpl_video', ['id_video' => 12]);

        self::assertSame([], $this->recording->records());
    }

    public function testRecords_RowInserted_KeepsItsFingerprintAndOwner(): void
    {
        $this->rows->put('cpl_video', ['id_customer' => '42'] + self::video(13, '1', 'Teaser'));
        $this->recording->rowInserted('cpl_video', ['id_video' => 13]);

        $records = $this->recording->records();

        self::assertSame(ChangeOperation::ROW_INSERT, $records[0]->operation);
        self::assertSame(64, strlen((string) $records[0]->payload['fingerprint']));
        self::assertSame('Customer:42', $records[0]->ownerRef);
    }

    public function testRecords_RowInsertedThenDeletedByTheSameCall_LeavesNothing(): void
    {
        $this->recording->rowInserted('cpl_video', ['id_video' => 13]);

        self::assertSame([], $this->recording->records());
    }

    public function testRecords_RowDeleted_KeepsTheWholeRow(): void
    {
        $this->rows->put('cpl_video', self::video(12, '1', 'Intro'));
        $this->recording->rowWillChange('cpl_video', ['id_video' => 12]);
        $this->rows->rows['cpl_video'] = [];

        $records = $this->recording->records();

        self::assertSame(ChangeOperation::ROW_DELETE, $records[0]->operation);
        self::assertSame(self::video(12, '1', 'Intro'), $records[0]->payload['row']);
    }

    public function testRecords_DeletedRowHoldingACredential_CannotBeUndone(): void
    {
        $this->rows->put('cpl_video', ['secure_key' => 'f00d'] + self::video(12, '1', 'Intro'));
        $this->recording->rowWillChange('cpl_video', ['id_video' => 12]);
        $this->rows->rows['cpl_video'] = [];

        $record = $this->recording->records()[0];

        self::assertSame(ChangeOperation::DELETE, $record->operation);
        self::assertSame(DeletionPolicy::REASON_CREDENTIALS, $record->payload['reason']);
        self::assertArrayNotHasKey('row', $record->payload);
    }

    public function testRowWillChange_KeyThatIsNotThePrimaryKey_IsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('id_video');

        $this->recording->rowWillChange('cpl_video', ['position' => 1]);
    }

    public function testRowWillChange_UnknownTable_IsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->recording->rowWillChange('cpl_missing', ['id' => 1]);
    }

    public function testRecords_ObjectsAndRows_KeepTheOrderOfTheirFirstWrite(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '19.90'));
        $this->rows->put('cpl_video', self::video(12, '1', 'Intro'));

        $this->recording->rowWillChange('cpl_video', ['id_video' => 12]);
        $this->rows->put('cpl_video', self::video(12, '2', 'Intro'));
        $this->recording->objectIdWillChange(\HistoryTestProduct::class, 7);
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '24.90'));

        $types = array_map(static fn (ChangeRecord $record): string => $record->objectRef(), $this->recording->records());

        self::assertSame(['Table:cpl_video:12', 'HistoryTestProduct:7'], $types);
    }

    public function testRevert_RowUpdated_PutsTheOldColumnsBackAndLeavesTheOthers(): void
    {
        $set = $this->store->add(1, [self::update(12, '1', '3')]);
        $this->rows->put('cpl_video', ['date_upd' => '2026-12-30 11:00:00'] + self::video(12, '3', 'Edited since'));

        $result = $this->reverter->revert($set, 1, 5, 1);

        self::assertSame(['date_upd' => '2026-12-30 11:00:00'] + self::video(12, '1', 'Edited since'), $this->rows->row('cpl_video', ['id_video' => 12]));
        self::assertSame(100, $result['revert_change_id']);
        // Recorded as a row change of its own: the undo can be undone.
        self::assertSame(ChangeOperation::ROW_UPDATE, $this->store->sets[100]->records[0]->operation);
    }

    public function testRevert_TheUndoOfARowUpdate_CanBeUndone(): void
    {
        $set = $this->store->add(1, [self::update(12, '1', '3')]);
        $this->rows->put('cpl_video', self::video(12, '3', 'Intro'));
        $this->reverter->revert($set, 1, 5, 1);

        $this->reverter->revert($this->store->sets[100], 1, 5, 1);

        self::assertSame('3', $this->rows->row('cpl_video', ['id_video' => 12])['position'] ?? null);
    }

    public function testPreview_ColumnChangedSince_IsAConflictNamingIt(): void
    {
        $set = $this->store->add(1, [self::update(12, '1', '3')]);
        $this->rows->put('cpl_video', self::video(12, '4', 'Intro'));

        $preview = $this->reverter->preview($set);

        self::assertFalse($preview['can_revert']);
        self::assertSame('changed_since', $preview['blocker']);
        self::assertSame(['reason' => 'field_changed_since', 'field' => 'position', 'id_lang' => null, 'expected' => '3', 'current' => '4'], $preview['objects'][0]['conflicts'][0]);
    }

    public function testPreview_RowDeletedSince_IsAConflict(): void
    {
        $set = $this->store->add(1, [self::update(12, '1', '3')]);

        self::assertSame('deleted_since', $this->reverter->preview($set)['objects'][0]['conflicts'][0]['reason']);
    }

    public function testRevert_RowInserted_DeletesIt(): void
    {
        $this->rows->put('cpl_video', self::video(13, '1', 'Teaser'));
        $set = $this->store->add(1, [self::insert(13, self::video(13, '1', 'Teaser'))]);

        $this->reverter->revert($set, 1, 5, 1);

        self::assertNull($this->rows->row('cpl_video', ['id_video' => 13]));
        // Its undo inserts it again.
        self::assertSame(ChangeOperation::ROW_DELETE, $this->store->sets[100]->records[0]->operation);
        $this->reverter->revert($this->store->sets[100], 1, 5, 1);
        self::assertSame(self::video(13, '1', 'Teaser'), $this->rows->row('cpl_video', ['id_video' => 13]));
    }

    public function testPreview_InsertedRowEditedSince_IsAConflict(): void
    {
        $this->rows->put('cpl_video', self::video(13, '2', 'Teaser'));
        $set = $this->store->add(1, [self::insert(13, self::video(13, '1', 'Teaser'))]);

        $preview = $this->reverter->preview($set);

        self::assertSame('delete', $preview['objects'][0]['action']);
        self::assertSame('edited_since_creation', $preview['objects'][0]['conflicts'][0]['reason']);
    }

    public function testPreview_InsertedRowAlreadyGone_HasNothingToDo(): void
    {
        $set = $this->store->add(1, [self::insert(13, self::video(13, '1', 'Teaser'))]);

        $preview = $this->reverter->preview($set);

        self::assertTrue($preview['can_revert']);
        self::assertSame('already_removed', $preview['objects'][0]['action']);
    }

    public function testRevert_RowDeleted_InsertsItAgainWithEveryColumn(): void
    {
        $row = ['title' => null] + self::video(12, '1', 'Intro');
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::ROW_DELETE, 'Table:cpl_video', 12, 'id_video 12', ['table' => 'cpl_video', 'key' => ['id_video' => '12'], 'row' => $row])]);

        $this->reverter->revert($set, 1, 5, 1);

        self::assertSame($row, $this->rows->row('cpl_video', ['id_video' => 12]));
    }

    public function testPreview_DeletedRowInsertedAgainSince_IsAConflict(): void
    {
        $this->rows->put('cpl_video', self::video(12, '5', 'New one'));
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::ROW_DELETE, 'Table:cpl_video', 12, 'id_video 12', ['table' => 'cpl_video', 'key' => ['id_video' => '12'], 'row' => self::video(12, '1', 'Intro')])]);

        self::assertSame(DeletionPolicy::CONFLICT_EXISTS_AGAIN, $this->reverter->preview($set)['objects'][0]['conflicts'][0]['reason']);
    }

    public function testRevert_RowAndObjectWrittenByTheSameCall_UndoneInReverseOrder(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '19.90'));
        $this->rows->put('cpl_video', self::video(12, '1', 'Intro'));
        $this->recording->objectIdWillChange(\HistoryTestProduct::class, 7);
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '24.90'));
        $this->recording->rowWillChange('cpl_video', ['id_video' => 12]);
        $this->rows->put('cpl_video', self::video(12, '2', 'Intro'));
        $set = $this->store->add(1, $this->recording->records());
        $this->rows->writes = [];

        $this->reverter->revert($set, 1, 5, 1);

        self::assertSame(['update cpl_video 12'], $this->rows->writes);
        self::assertSame('19.90', $this->shop->objects['HistoryTestProduct'][7]->price);
        self::assertSame('1', $this->rows->row('cpl_video', ['id_video' => 12])['position'] ?? null);
        $refs = array_map(static fn (ChangeRecord $record): string => $record->objectRef(), $this->store->sets[100]->records);
        self::assertSame(['Table:cpl_video:12', 'HistoryTestProduct:7'], $refs);
    }

    public function testRevert_WriteRefused_StopsWithTheRowNamed(): void
    {
        $set = $this->store->add(1, [self::update(12, '1', '3')]);
        $this->rows->put('cpl_video', self::video(12, '3', 'Intro'));
        $this->rows->failWrites = true;

        try {
            $this->reverter->revert($set, 1, 5, 1);
            self::fail('The revert should stop.');
        } catch (RevertFailed $e) {
            self::assertStringContainsString('id_video 12', $e->getMessage());
        }
    }

    public function testPreview_RowOfAShopTheEmployeeDoesNotManage_IsBlocked(): void
    {
        $this->shop->managedShopIds = [1];
        $this->rows->put('cpl_video', ['id_shop' => '2'] + self::video(12, '3', 'Intro'));
        $set = $this->store->add(1, [self::update(12, '1', '3')]);

        $preview = $this->reverter->preview($set, 1);

        self::assertSame(ChangeReverter::BLOCKER_SHOPS, $preview['blocker']);
    }

    public function testPreview_RowOfTheShopTheEmployeeManages_IsAllowed(): void
    {
        $this->shop->managedShopIds = [1];
        $this->rows->put('cpl_video', ['id_shop' => '1'] + self::video(12, '3', 'Intro'));
        $set = $this->store->add(1, [self::update(12, '1', '3')]);

        self::assertTrue($this->reverter->preview($set, 1)['can_revert']);
    }

    public function testPreview_RowWithoutAShop_NeedsEveryShop(): void
    {
        $this->shop->managedShopIds = [1];
        $this->rows->put('cpl_video', self::video(12, '3', 'Intro'));
        $set = $this->store->add(1, [self::update(12, '1', '3')]);

        self::assertSame(ChangeReverter::BLOCKER_SHOPS, $this->reverter->preview($set, 1)['blocker']);
    }

    public function testPresenter_RowValues_ShownOnlyWithPersonalData(): void
    {
        $this->rows->put('cpl_video', self::video(12, '3', 'Intro'));
        $preview = $this->reverter->preview($this->store->add(1, [self::update(12, '1', '3')]));

        $masked = ChangeSetPresenter::preview($preview, true);
        $shown = ChangeSetPresenter::preview($preview, true, true);

        self::assertSame(ChangeSetPresenter::HIDDEN, $masked['objects'][0]['fields'][0]['restored']);
        self::assertSame('id_video 12', $masked['objects'][0]['label']);
        self::assertSame('1', $shown['objects'][0]['fields'][0]['restored']);
    }

    public function testSummary_RowRecord_NamesItsTableAndKey(): void
    {
        $summary = ChangeSetPresenter::summary($this->store->add(1, [self::update(12, '1', '3')]));

        self::assertSame(['table' => 'cpl_video', 'key' => ['id_video' => '12']], $summary['objects'][0]['row']);
        self::assertSame(['position'], $summary['objects'][0]['fields']);
        self::assertSame('row_update', $summary['objects'][0]['operation']);
    }

    public function testBlocker_DeletionOfARowWithACredential_MakesTheSetNotUndoable(): void
    {
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::DELETE, 'Table:cpl_video', 12, 'id_video 12', ['table' => 'cpl_video', 'key' => ['id_video' => '12'], 'reason' => DeletionPolicy::REASON_CREDENTIALS])]);

        self::assertSame(ChangeSet::NOTE_DELETION, $set->blocker());
    }

    public function testRecords_BinaryValue_MakesTheCallNotUndoable(): void
    {
        $this->rows->put('cpl_video', ['uuid' => "\x9f\x00\xff"] + self::video(12, '1', 'Intro'));
        $this->recording->rowWillChange('cpl_video', ['id_video' => 12]);
        $this->rows->rows['cpl_video'] = [];

        $this->recording->records();

        self::assertSame(ChangeSet::NOTE_INCOMPLETE, $this->recording->note());
    }

    public function testRowWillChange_BinaryKey_IsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->recording->rowWillChange('cpl_video', ['id_video' => "\x9f\xff"]);
    }

    public function testRowWillChange_KeyColumnNamedLikeACredential_IsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('credential');

        $this->recording->rowWillChange('cpl_token', ['token' => 'f00d']);
    }

    public function testRecords_UpdatedAt_IsNeitherComparedNorKept(): void
    {
        $this->rows->put('cpl_video', ['updated_at' => '2026-12-30 10:00:00'] + self::video(12, '1', 'Intro'));
        $this->recording->rowWillChange('cpl_video', ['id_video' => 12]);
        $this->rows->put('cpl_video', ['updated_at' => '2026-12-31 10:00:00'] + self::video(12, '3', 'Intro'));

        self::assertSame(['position'], array_keys($this->recording->records()[0]->payload['columns']));
    }

    public function testRevert_PrimaryKeyChangedByTheCall_PutsTheRowBackUnderItsOldKey(): void
    {
        $this->recording = new ChangeRecording('coolplay_video_update', 1, 1, $this->shop, ['cpl_video_product'], $this->rows);
        $this->rows->put('cpl_video_product', ['id_video' => '3', 'id_product' => '12', 'position' => '1']);
        // Both keys reported before the UPDATE ... SET id_product = 15.
        $this->recording->rowWillChange('cpl_video_product', ['id_video' => 3, 'id_product' => 12]);
        $this->recording->rowWillChange('cpl_video_product', ['id_video' => 3, 'id_product' => 15]);
        $this->rows->rows['cpl_video_product'] = [];
        $this->rows->put('cpl_video_product', ['id_video' => '3', 'id_product' => '15', 'position' => '1']);
        $set = $this->store->add(1, $this->recording->records());

        $this->reverter->revert($set, 1, 5, 1);

        self::assertNull($this->rows->row('cpl_video_product', ['id_video' => 3, 'id_product' => 15]));
        self::assertSame(['id_video' => '3', 'id_product' => '12', 'position' => '1'], $this->rows->row('cpl_video_product', ['id_video' => 3, 'id_product' => 12]));
    }

    public function testPreview_RowMovedFromAShopTheEmployeeDoesNotManage_IsBlocked(): void
    {
        $this->shop->managedShopIds = [1];
        $this->rows->put('cpl_video', ['id_shop' => '1'] + self::video(12, '1', 'Intro'));
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::ROW_UPDATE, 'Table:cpl_video', 12, 'id_video 12', [
            'table' => 'cpl_video',
            'key' => ['id_video' => '12'],
            'columns' => ['id_shop' => ['before' => '2', 'after' => '1']],
        ])]);

        self::assertSame(ChangeReverter::BLOCKER_SHOPS, $this->reverter->preview($set, 1)['blocker']);
    }

    public function testPreview_InsertedRowAlreadyGone_NeedsNoShop(): void
    {
        $this->shop->managedShopIds = [1];
        $set = $this->store->add(1, [self::insert(13, self::video(13, '1', 'Teaser'))]);

        $preview = $this->reverter->preview($set, 1);

        self::assertTrue($preview['can_revert']);
        self::assertNull($preview['blocker']);
    }

    public function testPreview_RowDeletedSince_NamesTheReasonRatherThanTheShops(): void
    {
        $this->shop->managedShopIds = [1];
        $set = $this->store->add(1, [self::update(12, '1', '3')]);

        $preview = $this->reverter->preview($set, 1);

        self::assertSame('deleted_since', $preview['objects'][0]['conflicts'][0]['reason']);
        self::assertArrayNotHasKey('blocker', $preview['objects'][0]);
    }

    public function testPreview_UniqueValueTakenSinceByAnotherRow_IsAConflict(): void
    {
        $this->rows->put('cpl_video', ['code' => 'Y'] + self::video(12, '1', 'Intro'));
        $this->rows->put('cpl_video', ['code' => 'X'] + self::video(14, '1', 'Other'));
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::ROW_UPDATE, 'Table:cpl_video', 12, 'id_video 12', [
            'table' => 'cpl_video',
            'key' => ['id_video' => '12'],
            'columns' => ['code' => ['before' => 'X', 'after' => 'Y']],
        ])]);

        $preview = $this->reverter->preview($set);

        self::assertFalse($preview['can_revert']);
        self::assertSame(['reason' => 'value_taken_since', 'field' => 'code'], $preview['objects'][0]['conflicts'][0]);
    }

    public function testPreview_UniqueValueOfADeletedRowTakenSince_IsAConflict(): void
    {
        $this->rows->put('cpl_video', ['code' => 'X'] + self::video(14, '1', 'Other'));
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::ROW_DELETE, 'Table:cpl_video', 12, 'id_video 12', ['table' => 'cpl_video', 'key' => ['id_video' => '12'], 'row' => ['code' => 'X'] + self::video(12, '1', 'Intro')])]);

        self::assertSame('value_taken_since', $this->reverter->preview($set)['objects'][0]['conflicts'][0]['reason']);
    }

    public function testPreview_UniqueValueStillItsOwn_IsNoConflict(): void
    {
        $this->rows->put('cpl_video', ['code' => 'X'] + self::video(12, '3', 'Intro'));
        $set = $this->store->add(1, [self::update(12, '1', '3')]);

        self::assertTrue($this->reverter->preview($set)['can_revert']);
    }

    public function testPresenter_TextKey_ShownOnlyWithPersonalData(): void
    {
        $record = new ChangeRecord(ChangeOperation::ROW_UPDATE, 'Table:cpl_subscriber', 0, 'email jane@example.com', [
            'table' => 'cpl_subscriber',
            'key' => ['email' => 'jane@example.com'],
            'columns' => ['active' => ['before' => '1', 'after' => '0']],
        ]);
        $this->rows->put('cpl_subscriber', ['email' => 'jane@example.com', 'active' => '0']);
        $set = $this->store->add(1, [$record]);
        $preview = $this->reverter->preview($set);

        $masked = ChangeSetPresenter::summary($set);
        $maskedPreview = ChangeSetPresenter::preview($preview, true);
        $shown = ChangeSetPresenter::summary($set, true);

        self::assertSame(ChangeSetPresenter::HIDDEN, $masked['objects'][0]['label']);
        self::assertSame(ChangeSetPresenter::HIDDEN, $masked['objects'][0]['row']['key']);
        self::assertSame(ChangeSetPresenter::HIDDEN, $maskedPreview['objects'][0]['label']);
        self::assertSame(ChangeSetPresenter::HIDDEN, $maskedPreview['objects'][0]['row']['key']);
        self::assertSame(['email' => 'jane@example.com'], $shown['objects'][0]['row']['key']);
    }

    /**
     * @return array<string, string|null>
     */
    private static function video(int $id, string $position, string $title): array
    {
        return ['id_video' => (string) $id, 'position' => $position, 'title' => $title];
    }

    private static function update(int $id, string $before, string $after): ChangeRecord
    {
        return new ChangeRecord(ChangeOperation::ROW_UPDATE, 'Table:cpl_video', $id, 'id_video ' . $id, [
            'table' => 'cpl_video',
            'key' => ['id_video' => (string) $id],
            'columns' => ['position' => ['before' => $before, 'after' => $after]],
        ]);
    }

    /**
     * @param array<string, string|null> $row
     */
    private static function insert(int $id, array $row): ChangeRecord
    {
        return new ChangeRecord(ChangeOperation::ROW_INSERT, 'Table:cpl_video', $id, 'id_video ' . $id, [
            'table' => 'cpl_video',
            'key' => ['id_video' => (string) $id],
            'fingerprint' => \Mintfull\MintyMcpServer\History\TableRow::fingerprint($row),
        ]);
    }
}
