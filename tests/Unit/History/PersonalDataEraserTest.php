<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\History\ChangeSet;
use Mintfull\MintyMcpServer\History\ChangeStore;
use Mintfull\MintyMcpServer\History\DeletionPolicy;
use Mintfull\MintyMcpServer\History\PersonalDataEraser;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PersonalDataEraserTest extends TestCase
{
    public function testForgetCustomer_KeptVersions_DeletesWhatTheCustomerOwnsAndMarksTheirSets(): void
    {
        $db = new \Db();
        $db->rows = [['id_change_set' => '3'], ['id_change_set' => '8']];

        (new ChangeStore($db))->forgetCustomer(9);

        $queries = implode("\n", $db->queries);
        self::assertStringContainsString("DELETE mintymcpserver_change WHERE `owner_ref` = 'Customer:9' OR `former_owner_ref` = 'Customer:9'", $queries);
        self::assertStringContainsString('UPDATE mintymcpserver_change_set {"note":"' . ChangeSet::NOTE_ERASED . '"} WHERE `note` IS NULL AND `id_change_set` IN (3, 8)', $queries);
    }

    public function testForgetCustomer_NothingKept_WritesNothing(): void
    {
        $db = new \Db();

        (new ChangeStore($db))->forgetCustomer(9);

        self::assertCount(1, $db->queries);
    }

    public function testCustomerDeleted_AnywhereInTheShop_ForgetsTheCustomer(): void
    {
        $store = new InMemoryChangeStore();

        (new PersonalDataEraser($store, $this->createStub(ModuleLogger::class)))->customerDeleted(9);

        self::assertSame([9], $store->forgottenCustomers);
    }

    public function testRecords_AddressOfAnErasedCustomer_IsListedWithoutNameNorValues(): void
    {
        $shop = new FakeShopObjects();
        $address = new \Address();
        $address->id = 41;
        $address->id_customer = 9;
        $shop->put($address);
        $recording = new ChangeRecording('customer_delete', 1, 1, $shop);
        ChangeCapture::begin($recording);
        try {
            $recording->objectWillBeDeleted($address);
            (new PersonalDataEraser(new InMemoryChangeStore(), $this->createStub(ModuleLogger::class)))->customerDeleted(9);
        } finally {
            ChangeCapture::end($recording);
        }

        $records = $recording->records();

        self::assertCount(1, $records);
        self::assertSame(ChangeOperation::DELETE, $records[0]->operation);
        self::assertSame('', $records[0]->label);
        self::assertSame(['reason' => DeletionPolicy::REASON_ERASED], $records[0]->payload);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function formerOwnerProvider(): iterable
    {
        yield 'given to the customer' => [0];
        yield 'taken from another customer' => [7];
    }

    #[DataProvider('formerOwnerProvider')]
    public function testRecords_ObjectGivenToTheErasedCustomerByTheCall_IsErasedToo(int $before): void
    {
        $shop = new FakeShopObjects();
        $address = new \Address();
        $address->id = 41;
        $address->id_customer = $before;
        $address->price = '10';
        $shop->put($address);
        $recording = new ChangeRecording('cart_rule_update', 1, 1, $shop);
        $recording->objectWillChange($address);
        $address->id_customer = 9;
        $address->price = '12';
        $shop->put($address);
        $kept = $recording->records();
        $recording->personalDataErased(9);

        $records = $recording->records();

        self::assertSame(['Customer:9', 0 === $before ? '' : 'Customer:7'], [$kept[0]->ownerRef, $kept[0]->formerOwnerRef]);
        self::assertSame(['reason' => DeletionPolicy::REASON_ERASED], $records[0]->payload);
    }

    public function testRecords_ObjectTakenFromTheErasedCustomerByTheCall_IsErasedToo(): void
    {
        $shop = new FakeShopObjects();
        $address = new \Address();
        $address->id = 41;
        $address->id_customer = 9;
        $address->price = '10';
        $shop->put($address);
        $recording = new ChangeRecording('cart_rule_update', 1, 1, $shop);
        $recording->objectWillChange($address);
        $address->id_customer = 7;
        $address->price = '12';
        $shop->put($address);
        $recording->personalDataErased(9);

        self::assertSame(['reason' => DeletionPolicy::REASON_ERASED], $recording->records()[0]->payload);
    }

    public function testRecords_AddressOfAnotherCustomer_IsKeptWithItsOwner(): void
    {
        $shop = new FakeShopObjects();
        $address = new \Address();
        $address->id = 41;
        $address->id_customer = 7;
        $address->price = '10';
        $shop->put($address);
        $recording = new ChangeRecording('address_update', 1, 1, $shop);
        $recording->objectWillChange($address);
        $address->price = '12';
        $shop->put($address);
        $recording->personalDataErased(9);

        $records = $recording->records();

        self::assertCount(1, $records);
        self::assertSame(ChangeOperation::UPDATE, $records[0]->operation);
        self::assertSame('Customer:7', $records[0]->ownerRef);
    }
}
