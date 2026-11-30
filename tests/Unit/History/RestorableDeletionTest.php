<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\History\ChangeReverter;
use Mintfull\MintyMcpServer\History\ChangeSet;
use Mintfull\MintyMcpServer\History\ChangeSetPresenter;
use Mintfull\MintyMcpServer\History\ChangeStore;
use Mintfull\MintyMcpServer\History\DeletionPolicy;
use Mintfull\MintyMcpServer\History\ObjectDiff;
use Mintfull\MintyMcpServer\History\RevertFailed;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PHPUnit\Framework\TestCase;

/**
 * Deleting a light object keeps its full state; the undo recreates it with the same id.
 */
final class RestorableDeletionTest extends TestCase
{
    private FakeShopObjects $shop;
    private InMemoryChangeStore $store;
    private ChangeReverter $reverter;

    protected function setUp(): void
    {
        $this->shop = new FakeShopObjects();
        $this->store = new InMemoryChangeStore();
        $this->reverter = new ChangeReverter($this->store, $this->shop, $this->createStub(ModuleLogger::class));
    }

    public function testRecords_LightObjectDeleted_KeepsItsStateOnEveryShop(): void
    {
        $this->shop->put(FakeShopObjects::brand(5, 'Acme', '3'));
        $this->shop->shops['HistoryTestBrand:5'] = [1, 2];

        $records = $this->deleteDuringACall(FakeShopObjects::brand(5, 'Acme', '3'));

        self::assertCount(1, $records);
        self::assertSame(ChangeOperation::DELETE_UNDOABLE, $records[0]->operation);
        self::assertTrue($records[0]->operation->isUndoable());
        self::assertSame([1, 2], $records[0]->payload['shops']);
        self::assertSame([1 => 'Acme', 2 => 'Acme EN'], $records[0]->payload['states'][1]['lang']['name']);
        self::assertSame('3', $records[0]->payload['states'][2]['fields']['price']);
    }

    public function testRecords_HeavyObjectDeleted_IsNotUndoableAndSaysWhy(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '19.90'));

        $records = $this->deleteDuringACall(FakeShopObjects::product(7, 'Pull', '19.90'));
        $set = $this->store->add(1, $records);

        self::assertSame(ChangeOperation::DELETE, $records[0]->operation);
        self::assertSame(['reason' => DeletionPolicy::REASON_NOT_LIGHT], $records[0]->payload);
        self::assertSame(ChangeSet::NOTE_DELETION, $set->blocker());
        self::assertSame(['HistoryTestProduct:7'], array_map(static fn (ChangeRecord $record): string => $record->objectRef(), $set->unrestorableDeletions()));
        self::assertSame(DeletionPolicy::REASON_NOT_LIGHT, ChangeSetPresenter::summary($set)['objects'][0]['cannot_be_recreated_because']);
    }

    public function testPreview_HeavyDeletionNextToALightOne_KeepsTheWholeSetNotUndoable(): void
    {
        $set = $this->store->add(1, [
            new ChangeRecord(ChangeOperation::DELETE_UNDOABLE, 'HistoryTestBrand', 5, 'Acme', self::snapshot('Acme')),
            new ChangeRecord(ChangeOperation::DELETE, 'HistoryTestProduct', 7, 'Pull', ['reason' => DeletionPolicy::REASON_NOT_LIGHT]),
        ]);

        $preview = $this->reverter->preview($set);

        self::assertFalse($preview['can_revert']);
        self::assertSame(ChangeSet::NOTE_DELETION, $preview['blocker']);
        self::assertSame('recreate', $preview['objects'][0]['action']);
        self::assertSame('cannot_restore_deletion', $preview['objects'][1]['action']);
        self::assertSame(DeletionPolicy::REASON_NOT_LIGHT, $preview['objects'][1]['deletion_reason']);
    }

    public function testPreview_OlderDeletionWithoutReason_IsNotLight(): void
    {
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::DELETE, 'HistoryTestProduct', 7, 'Pull', [])]);

        self::assertSame(DeletionPolicy::REASON_NOT_LIGHT, $this->reverter->preview($set)['objects'][0]['deletion_reason']);
    }

    public function testRecords_LightObjectLeftOnOtherShops_IsAPartialDeletion(): void
    {
        $this->shop->put(FakeShopObjects::brand(5, 'Acme'));
        $this->shop->shops['HistoryTestBrand:5'] = [1, 2];
        $recording = new ChangeRecording('cms_delete', 1, 1, $this->shop);

        $recording->objectWillBeDeleted(FakeShopObjects::brand(5, 'Acme'));
        $this->shop->shops['HistoryTestBrand:5'] = [2];
        $records = $recording->records();

        self::assertSame(ChangeOperation::DELETE, $records[0]->operation);
        self::assertSame(DeletionPolicy::REASON_PARTIAL, $records[0]->payload['reason']);
    }

    public function testRecords_DeleteThatDidNotHappen_IsDropped(): void
    {
        $this->shop->put(FakeShopObjects::brand(5, 'Acme'));
        $recording = new ChangeRecording('manufacturer_delete', 1, 1, $this->shop);

        $recording->objectWillBeDeleted(FakeShopObjects::brand(5, 'Acme'));

        self::assertSame([], $recording->records());
    }

    public function testRecords_UpdatedThenDeleted_KeepsTheStateBeforeTheCall(): void
    {
        $this->shop->put(FakeShopObjects::brand(5, 'Acme', '1'));
        $recording = new ChangeRecording('manufacturer_update', 1, 1, $this->shop);

        $recording->objectWillChange(FakeShopObjects::brand(5, 'Acme', '1'));
        $this->shop->put(FakeShopObjects::brand(5, 'Acme renamed', '2'));
        $recording->objectWillBeDeleted(FakeShopObjects::brand(5, 'Acme renamed', '2'));
        unset($this->shop->objects['HistoryTestBrand'][5]);
        $records = $recording->records();

        self::assertSame(ChangeOperation::DELETE_UNDOABLE, $records[0]->operation);
        self::assertSame('1', $records[0]->payload['states'][0]['fields']['price']);
        self::assertSame('Acme', $records[0]->payload['states'][0]['lang']['name'][1]);
    }

    public function testRevert_LightObjectDeleted_RecreatesItWithTheSameIdAndShops(): void
    {
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::DELETE_UNDOABLE, 'HistoryTestBrand', 5, 'Acme', self::snapshot('Acme', [1, 2]))]);

        $result = $this->reverter->revert($set, 1, 5, 1);

        self::assertSame(['HistoryTestBrand:5'], $this->shop->recreated);
        self::assertSame('Acme', $this->shop->objects['HistoryTestBrand'][5]->name[1]);
        self::assertSame('3', $this->shop->objects['HistoryTestBrand'][5]->price);
        self::assertSame([1, 2], $this->shop->shopsOf('HistoryTestBrand', 5));
        // The recreation is recorded as a creation, on both shops.
        $undo = $this->store->sets[(int) $result['revert_change_id']];
        self::assertSame(ChangeOperation::CREATE, $undo->records[0]->operation);
        self::assertSame([1, 2], $undo->records[0]->payload['shops']);
        self::assertSame(100, $this->store->sets[1]->revertedById);
    }

    public function testPreview_Recreate_ShowsTheValuesAndWhatIsNotRestored(): void
    {
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::DELETE_UNDOABLE, 'HistoryTestBrand', 5, 'Acme', self::snapshot('Acme', [], [DeletionPolicy::NOT_RESTORED_LOGO]))]);

        $preview = $this->reverter->preview($set);

        self::assertTrue($preview['can_revert']);
        self::assertSame('recreate', $preview['objects'][0]['action']);
        self::assertSame([DeletionPolicy::NOT_RESTORED_LOGO], $preview['objects'][0]['not_restored']);
        self::assertContains(['field' => 'price', 'id_lang' => null, 'now' => null, 'restored' => '3'], $preview['objects'][0]['fields']);
        self::assertContains(['field' => 'name', 'id_lang' => 2, 'now' => null, 'restored' => 'Acme EN'], $preview['objects'][0]['fields']);
        self::assertSame([DeletionPolicy::NOT_RESTORED_LOGO], ChangeSetPresenter::summary($set)['objects'][0]['not_restored_by_undo']);
    }

    public function testRevert_IdTakenAgain_IsRefusedAndChangesNothing(): void
    {
        $this->shop->put(FakeShopObjects::brand(5, 'Someone else'));
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::DELETE_UNDOABLE, 'HistoryTestBrand', 5, 'Acme', self::snapshot('Acme'))]);

        $preview = $this->reverter->preview($set);
        self::assertFalse($preview['can_revert']);
        self::assertSame('changed_since', $preview['blocker']);
        self::assertSame(DeletionPolicy::CONFLICT_EXISTS_AGAIN, $preview['objects'][0]['conflicts'][0]['reason']);

        try {
            $this->reverter->revert($set, 1, 5, 1);
            self::fail('The revert should be refused.');
        } catch (RevertFailed $e) {
            self::assertNull($e->partialChangeId);
        }
        self::assertSame([], $this->shop->recreated);
        self::assertSame('Someone else', $this->shop->objects['HistoryTestBrand'][5]->name[1]);
    }

    public function testRevert_UndoOfTheUndo_DeletesItAgainAndCanRecreateItOnceMore(): void
    {
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::DELETE_UNDOABLE, 'HistoryTestBrand', 5, 'Acme', self::snapshot('Acme', [1, 2]))]);
        $this->reverter->revert($set, 1, 5, 1);

        // Undo of the undo: the recreated brand goes again, from both shops.
        $this->reverter->revert($this->store->sets[100], 1, 5, 1);

        self::assertArrayNotHasKey(5, $this->shop->objects['HistoryTestBrand']);
        self::assertSame([['HistoryTestBrand:5', [1, 2]]], $this->shop->deletedFromShops);
        $again = $this->store->sets[101];
        self::assertSame(ChangeOperation::DELETE_UNDOABLE, $again->records[0]->operation);
        self::assertTrue($again->isUndoable());

        $this->reverter->revert($again, 1, 5, 1);

        self::assertSame('Acme', $this->shop->objects['HistoryTestBrand'][5]->name[1]);
        self::assertSame(['HistoryTestBrand:5', 'HistoryTestBrand:5'], $this->shop->recreated);
    }

    public function testPreview_CreationAddedToAnotherShopSince_IsAConflict(): void
    {
        $brand = FakeShopObjects::brand(5, 'Acme');
        $this->shop->put($brand);
        $this->shop->shops['HistoryTestBrand:5'] = [1, 3];
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::CREATE, 'HistoryTestBrand', 5, 'Acme', [
            'fingerprint' => ObjectDiff::fingerprint(ObjectDiff::read($brand, FakeShopObjects::FIELDS)),
            'shops' => [1],
        ])]);

        self::assertSame('added_to_other_shops_since', $this->reverter->preview($set)['objects'][0]['conflicts'][0]['reason']);
    }

    public function testBlocker_RestorableDeletionTooLargeToBeKept_IsTooLarge(): void
    {
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::DELETE_UNDOABLE, 'HistoryTestBrand', 5, 'Acme', [])]);

        self::assertSame(ChangeSet::NOTE_TOO_LARGE, $set->blocker());
    }

    public function testEncode_Snapshot_ComesBackWithItsShopAndLanguageIds(): void
    {
        $snapshot = self::snapshot('Acme', [1, 2]);

        self::assertSame($snapshot, ChangeStore::decode(ChangeStore::encode($snapshot)));
    }

    /**
     * @return list<ChangeRecord>
     */
    private function deleteDuringACall(object $object): array
    {
        $recording = new ChangeRecording('manufacturer_delete', 1, 1, $this->shop);
        ChangeCapture::begin($recording);
        try {
            $this->shop->delete($object);
        } finally {
            ChangeCapture::end($recording);
        }

        return $recording->records();
    }

    /**
     * @param list<int> $shops
     * @param list<string> $notRestored
     *
     * @return array<string, mixed>
     */
    private static function snapshot(string $name, array $shops = [], array $notRestored = []): array
    {
        $state = ['fields' => ['price' => '3', 'active' => '1'], 'lang' => ['name' => [1 => $name, 2 => $name . ' EN']]];
        $states = [];
        foreach ([] === $shops ? [0] : $shops as $shop) {
            $states[$shop] = $state;
        }

        return [
            'shops' => $shops,
            'lang_per_shop' => false,
            'states' => $states,
            'date_add' => '2026-01-02 03:04:05',
            'rows' => [],
            'link_blocks' => [],
            'not_restored' => $notRestored,
        ];
    }
}
