<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\History\ChangeSet;
use Mintfull\MintyMcpServer\History\DeclaredTables;
use Mintfull\MintyMcpServer\History\SqlWrites;
use PHPUnit\Framework\TestCase;

final class SqlWritesTest extends TestCase
{
    private FakeShopObjects $shop;
    private FakeTableRows $rows;
    private ChangeRecording $recording;

    protected function setUp(): void
    {
        $this->shop = new FakeShopObjects();
        $this->rows = new FakeTableRows();
        $this->recording = new ChangeRecording('coolplay_video_update', 1, 1, $this->shop, ['cpl_video'], $this->rows);
        ChangeCapture::begin($this->recording);
    }

    protected function tearDown(): void
    {
        ChangeCapture::end($this->recording);
        DeclaredTables::set([]);
    }

    public function testRowWillChange_TableOfAnotherToolFromAHook_IsIgnored(): void
    {
        DeclaredTables::set(['cpl_video' => 'coolplay', 'retractation_request' => 'retractationcommande']);
        $this->rows->put('retractation_request', ['id_request' => '4', 'status' => 'new']);

        SqlWrites::rowWillChange('retractation_request', ['id_request' => 4]);
        $this->rows->put('retractation_request', ['id_request' => '4', 'status' => 'done']);

        self::assertNull($this->recording->note());
        self::assertSame([], $this->recording->records());
    }

    public function testObjectWillChange_ObjectThatDoesNotExist_MakesTheCallNotUndoable(): void
    {
        SqlWrites::objectWillChange(\Product::class, 404);

        self::assertSame(ChangeSet::NOTE_INCOMPLETE, $this->recording->note());
    }

    public function testObjectIdWillChange_StockLine_IsRecordedAsAStockChange(): void
    {
        $this->shop->put(FakeShopObjects::stockLine(40, 7, 0, 10));
        $this->shop->objects['Product'][7] = FakeShopObjects::product(7, 'Pull', '19.90');

        // What SqlWrites::objectWillChange() calls (the test StockAvailable is no ObjectModel).
        self::assertTrue($this->recording->objectIdWillChange('StockAvailable', 40));
        $this->shop->put(FakeShopObjects::stockLine(40, 7, 0, 7));

        $records = $this->recording->records();
        self::assertNull($this->recording->note());
        self::assertSame(ChangeOperation::STOCK, $records[0]->operation);
        self::assertSame(-3, $records[0]->payload['delta']);
    }

    public function testRowWillChange_DeclaredTable_IsRecorded(): void
    {
        $this->rows->put('cpl_video', ['id_video' => '12', 'position' => '1']);

        SqlWrites::rowWillChange('cpl_video', ['id_video' => 12]);
        $this->rows->put('cpl_video', ['id_video' => '12', 'position' => '2']);

        $records = $this->recording->records();
        self::assertSame(ChangeOperation::ROW_UPDATE, $records[0]->operation);
        self::assertNull($this->recording->note());
    }

    public function testRowInserted_DeclaredTable_IsRecordedAsAnInsertion(): void
    {
        $this->rows->put('cpl_video', ['id_video' => '13', 'position' => '1']);

        SqlWrites::rowInserted('cpl_video', ['id_video' => 13]);

        self::assertSame(ChangeOperation::ROW_INSERT, $this->recording->records()[0]->operation);
    }

    public function testRowWillChange_TableTheToolDidNotDeclare_MakesTheCallNotUndoable(): void
    {
        $this->rows->put('retractation_request', ['id_request' => '4', 'status' => 'new']);

        SqlWrites::rowWillChange('retractation_request', ['id_request' => 4]);

        self::assertSame(ChangeSet::NOTE_INCOMPLETE, $this->recording->note());
        self::assertSame([], $this->recording->records());
    }

    public function testRowWillChange_KeyThatIsNotThePrimaryKey_MakesTheCallNotUndoable(): void
    {
        SqlWrites::rowWillChange('cpl_video', ['position' => 1]);

        self::assertSame(ChangeSet::NOTE_INCOMPLETE, $this->recording->note());
    }

    public function testObjectWillChange_ObjectModel_IsRecordedAsAnUpdate(): void
    {
        $product = new \Product();
        $product->id = 7;
        $product->price = 19.9;
        $this->shop->put($product);

        SqlWrites::objectWillChange(\Product::class, 7);
        $edited = clone $product;
        $edited->price = 24.9;
        $this->shop->put($edited);

        self::assertSame(ChangeOperation::UPDATE, $this->recording->records()[0]->operation);
        self::assertNull($this->recording->note());
    }

    public function testObjectWillChange_NotAnObjectModel_MakesTheCallNotUndoable(): void
    {
        SqlWrites::objectWillChange(\stdClass::class, 7);

        self::assertSame(ChangeSet::NOTE_INCOMPLETE, $this->recording->note());
    }

    public function testEveryMethod_OutsideARecordedCall_DoesNothing(): void
    {
        ChangeCapture::end($this->recording);

        SqlWrites::rowWillChange('cpl_unknown', ['id' => 1]);
        SqlWrites::rowInserted('cpl_unknown', ['id' => 1]);
        SqlWrites::objectWillChange(\stdClass::class, 0);

        self::assertNull($this->recording->note());
        self::assertSame([], $this->rows->writes);
    }
}
