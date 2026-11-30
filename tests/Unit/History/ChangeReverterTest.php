<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\ChangeReverter;
use Mintfull\MintyMcpServer\History\ChangeSet;
use Mintfull\MintyMcpServer\History\ConfigurationValue;
use Mintfull\MintyMcpServer\History\ObjectDiff;
use Mintfull\MintyMcpServer\History\RevertFailed;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PHPUnit\Framework\TestCase;

final class ChangeReverterTest extends TestCase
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

    public function testRevert_PriceChanged_PutsTheOldPriceBackAndRecordsTheUndo(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '24.90'));
        $set = $this->store->add(1, [self::priceChange('19.90', '24.90')]);

        $result = $this->reverter->revert($set, 1, 5, 1);

        self::assertSame('19.90', $this->shop->objects['HistoryTestProduct'][7]->price);
        self::assertSame(100, $result['revert_change_id']);
        self::assertSame(1, $this->store->sets[100]->revertsId);
        self::assertSame(100, $this->store->sets[1]->revertedById);
        self::assertSame('change_revert', $this->store->sets[100]->tool);
    }

    public function testRevert_TheUndoItself_CanBeUndone(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '24.90'));
        $set = $this->store->add(1, [self::priceChange('19.90', '24.90')]);
        $this->reverter->revert($set, 1, 5, 1);

        $this->reverter->revert($this->store->sets[100], 1, 5, 1);

        self::assertSame('24.90', $this->shop->objects['HistoryTestProduct'][7]->price);
    }

    public function testPreview_PriceChangedAgainSince_RefusesAndNamesTheLaterChanges(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '29.90'));
        $this->store->later = [4, 3];
        $set = $this->store->add(1, [self::priceChange('19.90', '24.90')]);

        $preview = $this->reverter->preview($set);

        self::assertFalse($preview['can_revert']);
        self::assertSame('changed_since', $preview['blocker']);
        self::assertSame([4, 3], $preview['later_change_ids']);
        self::assertSame('field_changed_since', $preview['objects'][0]['conflicts'][0]['reason']);
    }

    public function testRevert_PriceChangedAgainSince_ChangesNothing(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '29.90'));
        $set = $this->store->add(1, [self::priceChange('19.90', '24.90')]);

        try {
            $this->reverter->revert($set, 1, 5, 1);
            self::fail('The revert should be refused.');
        } catch (RevertFailed $e) {
            self::assertNull($e->partialChangeId);
        }

        self::assertSame([], $this->shop->saved);
        self::assertSame('29.90', $this->shop->objects['HistoryTestProduct'][7]->price);
    }

    public function testPreview_ObjectDeletedSince_IsAConflict(): void
    {
        $set = $this->store->add(1, [self::priceChange('19.90', '24.90')]);

        self::assertSame('deleted_since', $this->reverter->preview($set)['objects'][0]['conflicts'][0]['reason']);
    }

    public function testRevert_CreatedObjectUntouched_IsDeleted(): void
    {
        $created = FakeShopObjects::product(12, 'Bonnet', '9.90');
        $this->shop->put($created);
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::CREATE, 'HistoryTestProduct', 12, 'Bonnet', [
            'fingerprint' => ObjectDiff::fingerprint(ObjectDiff::read($created, FakeShopObjects::FIELDS)),
        ])]);

        $this->reverter->revert($set, 1, 5, 1);

        self::assertSame(['HistoryTestProduct:12'], $this->shop->deleted);
    }

    public function testPreview_CreatedObjectEditedSince_IsAConflict(): void
    {
        $created = FakeShopObjects::product(12, 'Bonnet', '9.90');
        $fingerprint = ObjectDiff::fingerprint(ObjectDiff::read($created, FakeShopObjects::FIELDS));
        $this->shop->put(FakeShopObjects::product(12, 'Bonnet', '12.90'));
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::CREATE, 'HistoryTestProduct', 12, 'Bonnet', ['fingerprint' => $fingerprint])]);

        self::assertSame('edited_since_creation', $this->reverter->preview($set)['objects'][0]['conflicts'][0]['reason']);
    }

    public function testRevert_ConfigurationThatDidNotExist_IsRemoved(): void
    {
        $this->shop->configuration['PS_NEW:1:1'] = new ConfigurationValue(true, 'x');
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::CONFIGURATION, 'Configuration', 0, 'PS_NEW', [
            'id_shop_group' => 1,
            'id_shop' => 1,
            'multilingual' => false,
            'before' => ConfigurationValue::absent()->toArray(),
            'after' => ['exists' => true, 'value' => 'x'],
        ], 'PS_NEW')]);

        $this->reverter->revert($set, 1, 5, 1);

        self::assertArrayNotHasKey('PS_NEW:1:1', $this->shop->configuration);
        // The removal is recorded by hand (no hook runs): the undo can itself be undone.
        self::assertSame(ChangeOperation::CONFIGURATION, $this->store->sets[100]->records[0]->operation);
    }

    public function testRevert_MultilingualConfiguration_PutsEveryLanguageBack(): void
    {
        $this->shop->configuration['PS_MSG:1:1'] = new ConfigurationValue(true, [1 => 'Bonjour !', 2 => 'Hello!']);
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::CONFIGURATION, 'Configuration', 0, 'PS_MSG', [
            'id_shop_group' => 1,
            'id_shop' => 1,
            'multilingual' => true,
            'before' => ['exists' => true, 'value' => [1 => 'Bonjour', 2 => 'Hello']],
            'after' => ['exists' => true, 'value' => [1 => 'Bonjour !', 2 => 'Hello!']],
        ], 'PS_MSG')]);

        $this->reverter->revert($set, 1, 5, 1);

        self::assertSame([1 => 'Bonjour', 2 => 'Hello'], $this->shop->configuration['PS_MSG:1:1']->value);
    }

    public function testPreview_SetWithADeletion_CannotBeReverted(): void
    {
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::DELETE, 'HistoryTestProduct', 7, 'Pull', [])]);

        $preview = $this->reverter->preview($set);

        self::assertFalse($preview['can_revert']);
        self::assertSame(ChangeSet::NOTE_DELETION, $preview['blocker']);
    }

    public function testPreview_AlreadyReverted_CannotBeRevertedAgain(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '24.90'));
        $set = $this->store->add(1, [self::priceChange('19.90', '24.90')], revertedById: 9);

        self::assertSame(ChangeSet::NOTE_REVERTED, $this->reverter->preview($set)['blocker']);
    }

    public function testPreview_SomeObjectsDroppedByTheRetention_IsExpired(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '24.90'));
        $set = $this->store->add(1, [self::priceChange('19.90', '24.90')], objectCount: 2);

        self::assertSame(ChangeSet::NOTE_EXPIRED, $this->reverter->preview($set)['blocker']);
    }

    public function testRevert_SaveFails_ReportsTheStopAndKeepsTheSetUndoable(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '24.90'));
        $this->shop->failSaves = true;
        $set = $this->store->add(1, [self::priceChange('19.90', '24.90')]);

        try {
            $this->reverter->revert($set, 1, 5, 1);
            self::fail('The revert should stop.');
        } catch (RevertFailed $e) {
            self::assertStringContainsString('could not be saved', $e->getMessage());
        }

        self::assertNull($this->store->sets[1]->revertedById);
    }

    public function testRevert_Update_SavesOnlyTheChangedFields(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '24.90'));
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::UPDATE, 'HistoryTestProduct', 7, 'Pull', [
            'fields' => ['price' => ['before' => '19.90', 'after' => '24.90']],
            'lang' => ['name' => [2 => ['before' => 'Old EN', 'after' => 'Pull EN']]],
        ])]);

        $this->reverter->revert($set, 1, 5, 1);

        self::assertSame([['price' => true, 'name' => [2 => true]]], $this->shop->savedFields);
    }

    public function testRevert_CreatedInSeveralShops_IsRemovedFromAllOfThem(): void
    {
        $created = FakeShopObjects::product(12, 'Bonnet', '9.90');
        $this->shop->put($created);
        $this->shop->shops['HistoryTestProduct:12'] = [1, 2];
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::CREATE, 'HistoryTestProduct', 12, 'Bonnet', [
            'fingerprint' => ObjectDiff::fingerprint(ObjectDiff::read($created, FakeShopObjects::FIELDS)),
            'shops' => [1, 2],
        ])]);

        $this->reverter->revert($set, 1, 5, 1);

        self::assertSame([['HistoryTestProduct:12', [1, 2]]], $this->shop->deletedFromShops);
    }

    public function testRevert_NothingLeftToWrite_StillMarksTheChangeAsUndone(): void
    {
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::CREATE, 'HistoryTestProduct', 12, 'Bonnet', ['fingerprint' => 'x'])]);

        $result = $this->reverter->revert($set, 1, 5, 1);

        self::assertNotNull($result['revert_change_id']);
        self::assertSame($result['revert_change_id'], $this->store->sets[1]->revertedById);
    }

    public function testPreview_SetMarkedIncomplete_CannotBeReverted(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '24.90'));
        $set = $this->store->add(1, [self::priceChange('19.90', '24.90')], note: ChangeSet::NOTE_INCOMPLETE);

        self::assertSame(ChangeSet::NOTE_INCOMPLETE, $this->reverter->preview($set)['blocker']);
    }

    public function testPreview_ValueChangedSince_ShowsTheValueOfToday(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '29.90'));
        $set = $this->store->add(1, [self::priceChange('19.90', '24.90')]);

        $field = $this->reverter->preview($set)['objects'][0]['fields'][0];

        self::assertSame(['field' => 'price', 'id_lang' => null, 'now' => '29.90', 'restored' => '19.90'], $field);
    }

    private static function priceChange(string $before, string $after): ChangeRecord
    {
        return new ChangeRecord(ChangeOperation::UPDATE, 'HistoryTestProduct', 7, 'Pull', [
            'fields' => ['price' => ['before' => $before, 'after' => $after]],
            'lang' => [],
        ]);
    }
}
