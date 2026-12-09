<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\History\ChangeReverter;
use Mintfull\MintyMcpServer\History\ChangeStore;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Shipping\CarrierState;
use PHPUnit\Framework\TestCase;

/**
 * Carrier changes in the history: one record by id_reference, undone by applying the settings
 * before the change to the version in use (which may be a newer id_carrier).
 */
final class CarrierHistoryTest extends TestCase
{
    private FakeShopObjects $shop;
    private InMemoryChangeStore $store;
    private ChangeReverter $reverter;

    protected function setUp(): void
    {
        $this->shop = new FakeShopObjects();
        $this->shop->carriers[2] = self::state(['id_carrier' => 2, 'name' => 'My carrier']);
        $this->store = new InMemoryChangeStore();
        $this->reverter = new ChangeReverter($this->store, $this->shop, $this->createStub(ModuleLogger::class), new FakeStockLedger($this->shop), new FakeModuleStates());
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function state(array $overrides): array
    {
        return CarrierState::normalize($overrides + [
            'id_reference' => 2,
            'shops' => [1],
            'zones' => [1],
            'groups' => [1, 2, 3],
            'ranges' => [['from' => 0, 'to' => 2, 'prices' => [1 => 5]]],
        ]);
    }

    private function carrierRecord(array $before, array $after): ChangeRecord
    {
        return new ChangeRecord(ChangeOperation::CARRIER, 'Carrier', 2, (string) $after['name'], [
            'id_carrier_before' => $before['id_carrier'],
            'id_carrier_after' => $after['id_carrier'],
            'changed' => CarrierState::changedKeys($before, $after),
            'before' => $before,
            'after' => $after,
        ]);
    }

    public function testRecords_CarrierCopiedToANewVersion_OneRecordByReference(): void
    {
        $recording = new ChangeRecording('carrier_set_ranges', 1, 1, $this->shop);
        $recording->carrierWillChange(2);
        $recording->carrierWillChange(2);
        $this->shop->carriers[2] = self::state(['id_carrier' => 7, 'name' => 'My carrier', 'ranges' => [['from' => 0, 'to' => 2, 'prices' => [1 => 6.5]]]]);

        $records = $recording->records();

        self::assertCount(1, $records);
        self::assertSame(ChangeOperation::CARRIER, $records[0]->operation);
        self::assertSame('Carrier:2', $records[0]->objectRef());
        self::assertSame(['ranges'], $records[0]->changedFields());
        self::assertSame([2, 7], [$records[0]->payload['id_carrier_before'], $records[0]->payload['id_carrier_after']]);
    }

    public function testRecords_NothingChanged_IsDropped(): void
    {
        $recording = new ChangeRecording('carrier_update', 1, 1, $this->shop);
        $recording->carrierWillChange(2);

        self::assertSame([], $recording->records());
    }

    public function testRecords_SelfReportedClassesAndIgnoredKey_AreNotRecordedOneByOne(): void
    {
        $recording = new ChangeRecording('carrier_update', 1, 1, $this->shop);
        $recording->reportsItself(['HistoryTestProduct']);
        $recording->ignoresConfiguration('ps_carrier_default');

        $recording->objectWillChange(FakeShopObjects::product(7, 'Pull', '19.90'));
        $recording->configurationWillChange('PS_CARRIER_DEFAULT', false, 1, 1);

        self::assertSame([], $recording->records());
    }

    public function testStoreCodec_CarrierPayload_ComparesEqualAfterDecoding(): void
    {
        $state = self::state(['id_carrier' => 2, 'name' => 'My carrier', 'delay' => [1 => 'Demain']]);

        self::assertTrue(CarrierState::equals($state, ChangeStore::decode(ChangeStore::encode(['before' => $state]))['before']));
    }

    public function testRevert_CarrierEdited_PutsTheOldSettingsOnTheVersionInUseAndRecordsTheUndo(): void
    {
        $before = self::state(['id_carrier' => 2, 'name' => 'My carrier']);
        $after = self::state(['id_carrier' => 7, 'name' => 'Express', 'grade' => 5]);
        $this->shop->carriers[2] = $after;
        $this->shop->nextCarrierVersion = 8;
        $set = $this->store->add(1, [$this->carrierRecord($before, $after)], 'carrier_update');

        $preview = $this->reverter->preview($set, 9);
        $this->reverter->revert($set, 9, 5, 1);

        self::assertTrue($preview['can_revert']);
        self::assertSame('restore_carrier', $preview['objects'][0]['action']);
        self::assertSame(7, $preview['objects'][0]['carrier']['id_carrier_now']);
        self::assertFalse($preview['objects'][0]['carrier']['creates_new_version']);
        self::assertSame([
            ['field' => 'name', 'id_lang' => null, 'now' => 'Express', 'restored' => 'My carrier'],
            ['field' => 'grade', 'id_lang' => null, 'now' => '5', 'restored' => '0'],
        ], $preview['objects'][0]['fields']);
        self::assertSame(['My carrier', 0, 8], [$this->shop->carriers[2]['name'], $this->shop->carriers[2]['grade'], $this->shop->carriers[2]['id_carrier']]);
        $undo = $this->store->sets[100]->records[0];
        self::assertSame(ChangeOperation::CARRIER, $undo->operation);
        self::assertSame(['name', 'grade'], $undo->payload['changed']);
        self::assertSame([7, 8], [$undo->payload['id_carrier_before'], $undo->payload['id_carrier_after']]);
    }

    public function testRevert_SettingEditedByALaterChange_IsLeftAsItIs(): void
    {
        // The record of a rename holds the whole state before it: the grade changed since is not put back.
        $before = self::state(['id_carrier' => 2, 'name' => 'My carrier', 'grade' => 3]);
        $after = self::state(['id_carrier' => 2, 'name' => 'Express', 'grade' => 3]);
        $this->shop->carriers[2] = self::state(['id_carrier' => 2, 'name' => 'Express', 'grade' => 7]);
        $set = $this->store->add(1, [$this->carrierRecord($before, $after)], 'carrier_update');

        $fields = $this->reverter->preview($set, 9)['objects'][0]['fields'];
        $this->reverter->revert($set, 9, 5, 1);

        self::assertSame(['name'], array_column($fields, 'field'));
        self::assertSame(['name'], $this->shop->restoredCarriers[0]['keys']);
        self::assertSame(['My carrier', 7], [$this->shop->carriers[2]['name'], $this->shop->carriers[2]['grade']]);
    }

    public function testPreview_UndoThatCopiesTheCarrier_SaysSo(): void
    {
        $before = self::state(['id_carrier' => 2, 'name' => 'My carrier']);
        $after = self::state(['id_carrier' => 7, 'name' => 'Express']);
        $this->shop->carriers[2] = $after;
        $this->shop->carrierRestoreCopies = true;
        $set = $this->store->add(1, [$this->carrierRecord($before, $after)], 'carrier_update');

        $carrier = $this->reverter->preview($set, 9)['objects'][0]['carrier'];

        self::assertTrue($carrier['creates_new_version']);
        self::assertStringContainsString('new version of this carrier (a new id_carrier after 7', $carrier['note']);
    }

    public function testPreview_SettingChangedSince_IsAConflict(): void
    {
        $before = self::state(['id_carrier' => 2, 'name' => 'My carrier']);
        $after = self::state(['id_carrier' => 2, 'name' => 'Express']);
        $this->shop->carriers[2] = self::state(['id_carrier' => 2, 'name' => 'Express 24h', 'grade' => 3]);
        $set = $this->store->add(1, [$this->carrierRecord($before, $after)], 'carrier_update');

        $preview = $this->reverter->preview($set, 9);

        self::assertFalse($preview['can_revert']);
        self::assertSame('changed_since', $preview['blocker']);
        self::assertSame([['reason' => 'field_changed_since', 'field' => 'name']], $preview['objects'][0]['conflicts']);
    }

    public function testPreview_CarrierDeletedSince_IsAConflict(): void
    {
        $before = self::state(['id_carrier' => 2, 'name' => 'My carrier']);
        $after = self::state(['id_carrier' => 2, 'name' => 'Express']);
        unset($this->shop->carriers[2]);
        $set = $this->store->add(1, [$this->carrierRecord($before, $after)], 'carrier_update');

        $preview = $this->reverter->preview($set, 9);

        self::assertSame([['reason' => 'deleted_since']], $preview['objects'][0]['conflicts']);
    }

    public function testPreview_EmployeeWithoutEveryShopOfTheCarrier_IsBlocked(): void
    {
        $before = self::state(['id_carrier' => 2, 'name' => 'My carrier', 'shops' => [1, 2]]);
        $after = self::state(['id_carrier' => 2, 'name' => 'Express', 'shops' => [1, 2]]);
        $this->shop->carriers[2] = $after;
        $this->shop->managesShops = false;
        $set = $this->store->add(1, [$this->carrierRecord($before, $after)], 'carrier_update');

        $preview = $this->reverter->preview($set, 9);

        self::assertFalse($preview['can_revert']);
        self::assertSame(ChangeReverter::BLOCKER_SHOPS, $preview['blocker']);
    }
}
