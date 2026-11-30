<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\History\ChangeSet;
use Mintfull\MintyMcpServer\History\ConfigurationValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChangeRecordingTest extends TestCase
{
    private FakeShopObjects $shop;
    private ChangeRecording $recording;

    protected function setUp(): void
    {
        $this->shop = new FakeShopObjects();
        $this->recording = new ChangeRecording('product_update', 1, 1, $this->shop);
    }

    public function testRecords_ObjectUpdatedTwice_KeepsTheStateBeforeTheFirstWrite(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '19.90'));

        $this->recording->objectWillChange(FakeShopObjects::product(7, 'Pull', '19.90'));
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '21.90'));
        $this->recording->objectWillChange(FakeShopObjects::product(7, 'Pull', '21.90'));
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '24.90'));

        $records = $this->recording->records();

        self::assertCount(1, $records);
        self::assertSame(ChangeOperation::UPDATE, $records[0]->operation);
        self::assertSame('HistoryTestProduct:7', $records[0]->objectRef());
        self::assertSame('Pull', $records[0]->label);
        self::assertSame(['price' => ['before' => '19.90', 'after' => '24.90']], $records[0]->payload['fields']);
    }

    public function testRecords_SaveThatChangedNothing_IsDropped(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '19.90'));
        $this->recording->objectWillChange(FakeShopObjects::product(7, 'Pull', '19.90'));

        self::assertSame([], $this->recording->records());
    }

    public function testRecords_OnlyTheModificationDateChanged_IsDropped(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '19.90'));
        $this->recording->objectWillChange(FakeShopObjects::product(7, 'Pull', '19.90'));
        $touched = FakeShopObjects::product(7, 'Pull', '19.90');
        $touched->date_upd = '2026-11-21 12:00:00';
        $this->shop->put($touched);

        self::assertSame([], $this->recording->records());
    }

    public function testRecords_CreatedObject_KeepsItsFingerprint(): void
    {
        $created = FakeShopObjects::product(12, 'Bonnet', '9.90');
        $this->shop->put($created);
        $this->recording->objectCreated($created);

        $records = $this->recording->records();

        self::assertCount(1, $records);
        self::assertSame(ChangeOperation::CREATE, $records[0]->operation);
        self::assertSame(64, strlen((string) $records[0]->payload['fingerprint']));
    }

    public function testRecords_CreatedThenDeletedByTheSameCall_LeavesNothing(): void
    {
        $created = FakeShopObjects::product(12, 'Bonnet', '9.90');
        $this->recording->objectCreated($created);
        $this->recording->objectWillBeDeleted($created);

        self::assertSame([], $this->recording->records());
    }

    public function testRecords_UpdatedThenDeleted_IsADeletion(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '19.90'));
        $this->recording->objectWillChange(FakeShopObjects::product(7, 'Pull', '19.90'));
        $this->recording->objectWillBeDeleted(FakeShopObjects::product(7, 'Pull', '19.90'));

        $records = $this->recording->records();

        self::assertCount(1, $records);
        self::assertSame(ChangeOperation::DELETE, $records[0]->operation);
        self::assertFalse($records[0]->operation->isUndoable());
    }

    /**
     * @return iterable<string, array{object}>
     */
    public static function provideIgnoredObjects(): iterable
    {
        $employee = new \Employee();
        $employee->id = 3;
        yield 'employee (password, sessions)' => [$employee];
        $unknown = new \stdClass();
        $unknown->id = 3;
        yield 'not an ObjectModel' => [$unknown];
        yield 'not saved yet' => [FakeShopObjects::product(0, 'New', '1')];
    }

    #[DataProvider('provideIgnoredObjects')]
    public function testObjectWillChange_IgnoredObject_IsNotRecorded(object $object): void
    {
        $this->recording->objectWillChange($object);
        $this->recording->objectCreated($object);

        self::assertSame([], $this->recording->records());
    }

    public function testRecords_ConfigurationChanged_KeepsBothValues(): void
    {
        $this->shop->configuration['PS_TEST:1:1'] = new ConfigurationValue(true, 'old');
        $this->recording->configurationWillChange('PS_TEST', false, null, null);
        $this->shop->configuration['PS_TEST:1:1'] = new ConfigurationValue(true, 'new');

        $records = $this->recording->records();

        self::assertCount(1, $records);
        self::assertSame(ChangeOperation::CONFIGURATION, $records[0]->operation);
        self::assertSame('PS_TEST', $records[0]->configurationKey);
        self::assertSame(['exists' => true, 'value' => 'old'], $records[0]->payload['before']);
        self::assertSame(['exists' => true, 'value' => 'new'], $records[0]->payload['after']);
        self::assertSame('Configuration:PS_TEST:1:1', $records[0]->objectRef());
    }

    public function testRecords_ConfigurationCreated_BeforeIsAbsent(): void
    {
        $this->recording->configurationWillChange('PS_NEW', false, 1, 1);
        $this->shop->configuration['PS_NEW:1:1'] = new ConfigurationValue(true, 'x');

        self::assertSame(['exists' => false, 'value' => null], $this->recording->records()[0]->payload['before']);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideConfigurationKeys(): iterable
    {
        yield 'shop setting' => ['PS_SHOP_NAME', 1];
        yield 'translation guidelines of the module' => ['MINTYMCPSERVER_TRANSLATION_STYLE', 1];
        yield 'internal setting of the module' => ['MINTYMCPSERVER_CAPABILITIES', 0];
    }

    #[DataProvider('provideConfigurationKeys')]
    public function testConfigurationWillChange_Key_IsRecordedUnlessInternal(string $key, int $expected): void
    {
        $this->recording->configurationWillChange($key, false, 1, 1);
        $this->shop->configuration[$key . ':1:1'] = new ConfigurationValue(true, 'changed');

        self::assertCount($expected, $this->recording->records());
    }

    public function testRecords_MoreObjectsThanTheLimit_IsTruncated(): void
    {
        for ($id = 1; $id <= ChangeRecording::MAX_OBJECTS + 2; ++$id) {
            $this->recording->objectCreated(FakeShopObjects::product($id, 'P' . $id, '1'));
        }

        self::assertTrue($this->recording->isTruncated());
    }

    public function testCapture_SecondRecording_DoesNotReplaceTheRunningOne(): void
    {
        $other = new ChangeRecording('other', 1, 1, $this->shop);

        self::assertTrue(ChangeCapture::begin($this->recording));
        self::assertFalse(ChangeCapture::begin($other));
        self::assertSame($this->recording, ChangeCapture::active());
        ChangeCapture::end($other);
        self::assertSame($this->recording, ChangeCapture::active());
        ChangeCapture::end($this->recording);
        self::assertNull(ChangeCapture::active());
    }
    public function testObjectWillChange_WrittenForSeveralShops_MarksTheSetNotUndoable(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '19.90'));
        $product = FakeShopObjects::product(7, 'Pull', '19.90');
        $product->id_shop_list = [1, 2];

        $this->recording->objectWillChange($product);

        self::assertSame(ChangeSet::NOTE_MULTISHOP, $this->recording->note());
    }

    public function testMarkIncomplete_ErrorInAHook_MarksTheSetNotUndoable(): void
    {
        self::assertNull($this->recording->note());

        $this->recording->markIncomplete();

        self::assertSame(ChangeSet::NOTE_INCOMPLETE, $this->recording->note());
    }

    public function testRecords_OnlyADerivedColumnChanged_IsDropped(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '19.90'));
        $this->recording->objectWillChange(FakeShopObjects::product(7, 'Pull', '19.90'));
        $renumbered = FakeShopObjects::product(7, 'Pull', '19.90');
        $renumbered->nleft = '42';
        $this->shop->put($renumbered);

        self::assertSame([], $this->recording->records());
    }

    public function testRecords_CreatedObject_KeepsTheShopsItBelongsTo(): void
    {
        $this->shop->shops['HistoryTestProduct:12'] = [1, 2];
        $created = FakeShopObjects::product(12, 'Bonnet', '9.90');
        $this->shop->put($created);
        $this->recording->objectCreated($created);

        self::assertSame([1, 2], $this->recording->records()[0]->payload['shops']);
    }

    public function testRecords_OverTheLimit_ListsWithoutReadingTheStatesBack(): void
    {
        for ($id = 1; $id <= ChangeRecording::MAX_OBJECTS + 1; ++$id) {
            $this->recording->objectCreated(FakeShopObjects::product($id, 'P' . $id, '1'));
        }

        $records = $this->recording->records();

        self::assertSame(ChangeSet::NOTE_TRUNCATED, $this->recording->note());
        self::assertCount(ChangeRecording::MAX_OBJECTS, $records);
        self::assertSame([], $records[0]->payload);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideSideEffectKeys(): iterable
    {
        yield 'specific prices switched on by a new price' => ['PS_SPECIFIC_PRICE_FEATURE_ACTIVE'];
        yield 'cart rules switched on by a new rule' => ['PS_CART_RULE_FEATURE_ACTIVE'];
        yield 'CCC version' => ['PS_CCCJS_VERSION'];
    }

    #[DataProvider('provideSideEffectKeys')]
    public function testConfigurationWillChange_SideEffectFlag_IsNotRecorded(string $key): void
    {
        $this->recording->configurationWillChange($key, false, 1, 1);
        $this->shop->configuration[$key . ':1:1'] = new ConfigurationValue(true, '1');

        self::assertSame([], $this->recording->records());
    }
}
