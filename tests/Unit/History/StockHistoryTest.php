<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\History\ChangeReverter;
use Mintfull\MintyMcpServer\History\RevertFailed;
use Mintfull\MintyMcpServer\History\StockLedger;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Stock\StockGateway;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Stock changes in the history: recorded as the quantity each line moved by, undone by the
 * opposite stock movement.
 */
final class StockHistoryTest extends TestCase
{
    private FakeShopObjects $shop;
    private FakeStockLedger $ledger;
    private InMemoryChangeStore $store;
    private ChangeReverter $reverter;

    protected function setUp(): void
    {
        $this->shop = new FakeShopObjects();
        $this->ledger = new FakeStockLedger($this->shop);
        $this->store = new InMemoryChangeStore();
        $this->reverter = new ChangeReverter($this->store, $this->shop, $this->createStub(ModuleLogger::class), $this->ledger, new FakeModuleStates());
    }

    protected function tearDown(): void
    {
        $active = ChangeCapture::active();
        if (null !== $active) {
            ChangeCapture::end($active);
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideDeltas(): iterable
    {
        yield 'added' => [5];
        yield 'removed' => [-3];
    }

    #[DataProvider('provideDeltas')]
    public function testRecords_StockMovedThroughTheGateway_KeepsTheDelta(int $delta): void
    {
        $this->shop->put(FakeShopObjects::stockLine(40, 7, 0, 10));
        $this->shop->objects['Product'][7] = FakeShopObjects::product(7, 'Pull', '19.90');

        $records = $this->recordCall(fn () => $this->ledger->move(7, 0, $delta, 1, 9));

        self::assertCount(1, $records);
        self::assertSame(ChangeOperation::STOCK, $records[0]->operation);
        self::assertSame('StockAvailable:40', $records[0]->objectRef());
        self::assertSame('Pull', $records[0]->label);
        self::assertSame(
            ['id_product' => 7, 'id_product_attribute' => 0, 'id_shop' => 1, 'delta' => $delta, 'quantity_before' => 10, 'quantity_after' => 10 + $delta],
            $records[0]->payload
        );
        self::assertSame(['quantity'], $records[0]->changedFields());
    }

    public function testRecords_QuantityWrittenWithoutTheGateway_IsAStockChangeNotAnUpdate(): void
    {
        // product_update with quantity: StockAvailable::setQuantity(), no line named by the gateway.
        $line = FakeShopObjects::stockLine(40, 7, 0, 10);
        $this->shop->put($line);

        $records = $this->recordCall(function () use ($line): void {
            ChangeCapture::active()?->objectWillChange($line);
            $line->quantity = 25;
            $this->shop->put($line);
        });

        self::assertCount(1, $records);
        self::assertSame(ChangeOperation::STOCK, $records[0]->operation);
        self::assertSame(15, $records[0]->payload['delta']);
    }

    public function testRecords_LineSavedWithTheSameQuantity_IsDropped(): void
    {
        $line = FakeShopObjects::stockLine(40, 7, 0, 10);
        $this->shop->put($line);

        $records = $this->recordCall(function () use ($line): void {
            ChangeCapture::active()?->objectWillChange($line);
            $this->shop->put($line);
        });

        self::assertSame([], $records);
    }

    public function testRecords_CombinationMoved_KeepsOnlyTheCombinationLine(): void
    {
        $this->shop->put(FakeShopObjects::stockLine(41, 7, 3, 4));
        $this->shop->put(FakeShopObjects::stockLine(42, 7, 4, 6));
        $this->shop->put(FakeShopObjects::stockLine(40, 7, 0, 10));

        $records = $this->recordCall(fn () => $this->ledger->move(7, 3, 2, 1, 9));

        // The product total moved too (12), but follows the combination: it is not a version of its own.
        self::assertSame(12, $this->ledger->quantity(7, 0, 1));
        self::assertCount(1, $records);
        self::assertSame([41, 3, 2], [$records[0]->objectId, $records[0]->payload['id_product_attribute'], $records[0]->payload['delta']]);
    }

    public function testRecords_StockGatewayMove_NamesTheLineToTheRecording(): void
    {
        $this->shop->put(FakeShopObjects::stockLine(41, 7, 3, 4));
        $this->shop->put(FakeShopObjects::stockLine(40, 7, 0, 4));
        $gateway = $this->getMockBuilder(StockGateway::class)
            ->onlyMethods(['coreSavesMovements', 'updateQuantity', 'syncPhysicalQuantity'])
            ->getMock();
        $gateway->method('coreSavesMovements')->willReturn(true);
        // What the core does: the combination line, then its product total (StockAvailable::postSave()).
        $gateway->method('updateQuantity')->willReturnCallback(function (int $idProduct, int $idCombination, int $delta): bool {
            foreach ([41 => 3, 40 => 0] as $id => $combination) {
                $line = FakeShopObjects::stockLine($id, $idProduct, $combination, 4);
                ChangeCapture::active()?->objectWillChange($line);
                $line->quantity = 4 + $delta;
                $this->shop->put($line);
            }

            return true;
        });

        $records = $this->recordCall(static fn () => $gateway->applyDelta(7, 3, -1, 1, new \Employee()));

        self::assertCount(1, $records);
        self::assertSame([41, -1], [$records[0]->objectId, $records[0]->payload['delta']]);
    }

    public function testRevert_StockChange_AppliesTheOppositeMovementWhateverWasSoldSince(): void
    {
        // +5 by the change, then 3 sold: 12 now.
        $this->shop->put(FakeShopObjects::stockLine(40, 7, 0, 12));
        $set = $this->store->add(1, [self::stockChange(7, 0, 5)], 'stock_set_quantity');

        $preview = $this->reverter->preview($set, 9);
        $this->reverter->revert($set, 9, 5, 1);

        self::assertTrue($preview['can_revert']);
        self::assertSame('stock_movement', $preview['objects'][0]['action']);
        self::assertSame([['field' => 'quantity', 'id_lang' => null, 'now' => 12, 'restored' => 7]], $preview['objects'][0]['fields']);
        self::assertSame([[7, 0, -5, 1, 9]], $this->ledger->moves);
        self::assertSame(7, $this->ledger->quantity(7, 0, 1));
        // The undo is recorded as its own stock movement.
        self::assertSame(ChangeOperation::STOCK, $this->store->sets[100]->records[0]->operation);
        self::assertSame(-5, $this->store->sets[100]->records[0]->payload['delta']);
    }

    public function testRevert_TheStockUndo_CanBeRedone(): void
    {
        $this->shop->put(FakeShopObjects::stockLine(40, 7, 0, 12));
        $set = $this->store->add(1, [self::stockChange(7, 0, 5)], 'stock_set_quantity');
        $this->reverter->revert($set, 9, 5, 1);

        $this->reverter->revert($this->store->sets[100], 9, 5, 1);

        self::assertSame([[7, 0, -5, 1, 9], [7, 0, 5, 1, 9]], $this->ledger->moves);
        self::assertSame(12, $this->ledger->quantity(7, 0, 1));
    }

    public function testRevert_CombinationMove_MovesTheCombinationAndItsTotalFollows(): void
    {
        $this->shop->put(FakeShopObjects::stockLine(41, 7, 3, 6));
        $this->shop->put(FakeShopObjects::stockLine(40, 7, 0, 6));
        $set = $this->store->add(1, [self::stockChange(7, 3, 2)], 'stock_set_quantity');

        $this->reverter->revert($set, 9, 5, 1);

        self::assertSame([[7, 3, -2, 1, 9]], $this->ledger->moves);
        self::assertSame(4, $this->ledger->quantity(7, 0, 1));
        self::assertCount(1, $this->store->sets[100]->records, 'The undo keeps the combination line only, as the change did.');
    }

    public function testRevert_StopsAfterTheStockMove_IsNeverUndoneASecondTime(): void
    {
        // product_update: the price and the quantity. The stock is put back first, then the price
        // save fails: a retry would move the stock again.
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '24.90'));
        $this->shop->put(FakeShopObjects::stockLine(40, 7, 0, 12));
        $set = $this->store->add(1, [
            new ChangeRecord(ChangeOperation::UPDATE, 'HistoryTestProduct', 7, 'Pull', [
                'fields' => ['price' => ['before' => '19.90', 'after' => '24.90']],
                'lang' => [],
            ]),
            self::stockChange(7, 0, 5),
        ], 'product_update');
        $this->shop->failSaves = true;

        try {
            $this->reverter->revert($set, 9, 5, 1);
            self::fail('The revert should stop.');
        } catch (RevertFailed $e) {
            self::assertSame(100, $e->partialChangeId);
        }
        $this->shop->failSaves = false;
        try {
            $this->reverter->revert($this->store->sets[1], 9, 5, 1);
            self::fail('The retry should be refused.');
        } catch (RevertFailed $e) {
            self::assertNull($e->partialChangeId);
        }

        self::assertSame(100, $this->store->sets[1]->revertedById);
        self::assertSame([[7, 0, -5, 1, 9]], $this->ledger->moves);
    }

    public function testRevert_ProductDeletedSince_IsRefusedAndMovesNothing(): void
    {
        $set = $this->store->add(1, [self::stockChange(7, 0, 5)], 'stock_set_quantity');

        $preview = $this->reverter->preview($set);
        try {
            $this->reverter->revert($set, 9, 5, 1);
            self::fail('The revert should be refused.');
        } catch (RevertFailed $e) {
            self::assertNull($e->partialChangeId);
        }

        self::assertFalse($preview['can_revert']);
        self::assertSame('deleted_since', $preview['objects'][0]['conflicts'][0]['reason']);
        self::assertSame([], $this->ledger->moves);
    }

    /**
     * @return iterable<string, array{\Closure(FakeStockLedger): void, string}>
     */
    public static function provideStockRules(): iterable
    {
        yield 'pack whose stock is that of its products' => [
            static function (FakeStockLedger $ledger): void {
                $ledger->refusals['7:0'] = StockLedger::PACK_WITHOUT_OWN_STOCK;
            },
            ChangeReverter::BLOCKER_STOCK_PACK,
        ];
        yield 'stock shared with shops the employee cannot manage' => [
            static function (FakeStockLedger $ledger): void {
                $ledger->employeeManagesTheShops = false;
            },
            ChangeReverter::BLOCKER_STOCK_SHOPS,
        ];
    }

    /**
     * @param \Closure(FakeStockLedger): void $rule
     */
    #[DataProvider('provideStockRules')]
    public function testPreview_StockRule_RefusesTheUndo(\Closure $rule, string $blocker): void
    {
        $this->shop->put(FakeShopObjects::stockLine(40, 7, 0, 12));
        $rule($this->ledger);
        $set = $this->store->add(1, [self::stockChange(7, 0, 5)], 'stock_set_quantity');

        $preview = $this->reverter->preview($set, 9);

        self::assertFalse($preview['can_revert']);
        self::assertSame($blocker, $preview['blocker']);
        self::assertSame($blocker, $preview['objects'][0]['conflicts'][0]['reason']);
    }

    public function testPreview_SharedStock_NamesTheOtherShops(): void
    {
        $this->shop->put(FakeShopObjects::stockLine(40, 7, 0, 12));
        $this->ledger->shared = [2, 3];
        $set = $this->store->add(1, [self::stockChange(7, 0, 5)], 'stock_set_quantity');

        $preview = $this->reverter->preview($set, 9);

        self::assertTrue($preview['can_revert']);
        self::assertSame([2, 3], $preview['objects'][0]['stock']['shared_with_shops']);
    }

    /**
     * @return list<ChangeRecord>
     */
    private function recordCall(\Closure $call): array
    {
        $recording = new ChangeRecording('stock_set_quantity', 1, 1, $this->shop);
        ChangeCapture::begin($recording);
        try {
            $call();
        } finally {
            ChangeCapture::end($recording);
        }

        return $recording->records();
    }

    private static function stockChange(int $idProduct, int $idProductAttribute, int $delta): ChangeRecord
    {
        return new ChangeRecord(ChangeOperation::STOCK, 'StockAvailable', 40 + $idProductAttribute, 'Pull', [
            'id_product' => $idProduct,
            'id_product_attribute' => $idProductAttribute,
            'id_shop' => 1,
            'delta' => $delta,
            'quantity_before' => 7,
            'quantity_after' => 7 + $delta,
        ]);
    }
}
