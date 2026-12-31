<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\BatchRevert;
use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\ChangeReverter;
use Mintfull\MintyMcpServer\History\HistoryAccess;
use Mintfull\MintyMcpServer\History\ObjectDiff;
use Mintfull\MintyMcpServer\History\TableRow;
use Mintfull\MintyMcpServer\History\UndoPolicy;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\RightInterface;
use PHPUnit\Framework\TestCase;

final class BatchRevertTest extends TestCase
{
    private FakeShopObjects $shop;
    private InMemoryChangeStore $store;
    private BatchRevert $batch;
    private \Employee $employee;

    protected function setUp(): void
    {
        $this->shop = new FakeShopObjects();
        $this->store = new InMemoryChangeStore();
        $registry = new ToolRegistry();
        $registry->add(new ToolDefinition('product_update', 'T', 'D', [], [], Capability::PRODUCTS_UPDATE, static fn (): array => [], readOnly: false));
        $access = new HistoryAccess($this->store, $registry);
        $this->batch = new BatchRevert($this->store, new ChangeReverter($this->store, $this->shop, $this->createStub(ModuleLogger::class)), $access);
        $this->employee = new \Employee();
        $this->employee->id = 1;
    }

    public function testPlan_TwoChangesOfTheSameProduct_OlderOneIsNotBlockedByTheNewerOneOfTheBatch(): void
    {
        $this->twoPriceChanges('17');

        $plan = $this->batch->plan(1, [1, 2], $this->employee, self::rights());

        self::assertTrue($plan['can_revert']);
        self::assertSame([2, 1], array_column($plan['changes'], 'change_id'), 'Newest first.');
        self::assertGreaterThan(0, $this->store->outlineReads, 'The checks read outlines, each undo the full set.');
    }

    public function testApply_TwoChangesOfTheSameProduct_PutsTheFirstValueBack(): void
    {
        $this->twoPriceChanges('17');

        $result = $this->batch->apply(1, [1, 2], $this->employee, self::rights(), 5, 1);

        self::assertNull($result['stopped_at']);
        self::assertSame([2, 1], array_column($result['reverted'], 'change_id'));
        self::assertSame('15', $this->shop->objects['HistoryTestProduct'][7]->price);
    }

    public function testPlan_RowDeletedThenInsertedAgainInTheBatch_CanBeUndone(): void
    {
        $rows = new FakeTableRows();
        $registry = new ToolRegistry();
        $registry->add(new ToolDefinition('product_update', 'T', 'D', [], [], Capability::PRODUCTS_UPDATE, static fn (): array => [], readOnly: false));
        $batch = new BatchRevert($this->store, new ChangeReverter($this->store, $this->shop, $this->createStub(ModuleLogger::class), tableRows: $rows), new HistoryAccess($this->store, $registry));
        $row = ['id_video' => '3', 'id_product' => '12', 'position' => '1'];
        $rows->put('cpl_video_product', $row);
        $payload = ['table' => 'cpl_video_product', 'key' => ['id_video' => '3', 'id_product' => '12']];
        $this->store->add(1, [new ChangeRecord(ChangeOperation::ROW_DELETE, 'Table:cpl_video_product', 0, 'id_video 3, id_product 12', $payload + ['row' => $row])]);
        $this->store->add(2, [new ChangeRecord(ChangeOperation::ROW_INSERT, 'Table:cpl_video_product', 0, 'id_video 3, id_product 12', $payload + ['fingerprint' => TableRow::fingerprint($row)])]);

        self::assertTrue($batch->plan(1, [1, 2], $this->employee, self::rights())['can_revert']);
    }

    public function testPlan_ProductChangedOutsideMcpSince_IsBlocked(): void
    {
        $this->twoPriceChanges('18');

        $plan = $this->batch->plan(1, [1, 2], $this->employee, self::rights());

        self::assertFalse($plan['can_revert']);
        self::assertSame('changed_since', $plan['changes'][0]['blocker']);
    }

    public function testApply_SecondChangeBlocked_StopsThereAndListsWhatIsLeft(): void
    {
        // Change 1 on product 8, edited outside MCP since; change 2 on product 7, fine.
        $this->shop->put(FakeShopObjects::product(8, 'Sac', '30'));
        $this->store->add(1, [self::price(8, '25', '29')]);
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '20'));
        $this->store->add(2, [self::price(7, '15', '20')]);

        $result = $this->batch->apply(1, [1, 2], $this->employee, self::rights(), 5, 1);

        self::assertSame([2], array_column($result['reverted'], 'change_id'));
        self::assertSame(1, $result['stopped_at']['change_id']);
        self::assertSame([1], $result['not_reverted']);
        self::assertSame('15', $this->shop->objects['HistoryTestProduct'][7]->price);
        self::assertSame('30', $this->shop->objects['HistoryTestProduct'][8]->price);
    }

    public function testPlan_ChangeOfAnotherEmployee_IsDenied(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '20'));
        $this->store->add(1, [self::price(7, '15', '20')], 'product_update', 2);

        $plan = $this->batch->plan(1, [1], $this->employee, self::rights());

        self::assertFalse($plan['can_revert']);
        self::assertSame('denied', $plan['changes'][0]['blocker']);
    }

    public function testPlan_UnknownAndDuplicateIds_AreHandled(): void
    {
        $plan = $this->batch->plan(1, [99, 99, 0, -3], $this->employee, self::rights());

        self::assertFalse($plan['can_revert']);
        self::assertSame([['change_id' => 99, 'can_revert' => false, 'blocker' => 'not_found']], $plan['changes']);
    }

    public function testApply_CreatedThenEditedInTheBatch_UndoesBothToTheEnd(): void
    {
        // An address: a class whose creation an undo may remove (ObjectRights).
        $address = new \Address();
        $address->id = 7;
        $address->price = '15';
        $fingerprint = ObjectDiff::fingerprint(ObjectDiff::read($address, FakeShopObjects::FIELDS));
        $address->price = '17';
        $this->shop->put($address);
        $this->store->add(1, [new ChangeRecord(ChangeOperation::CREATE, 'Address', 7, 'Home', ['fingerprint' => $fingerprint])]);
        $this->store->add(2, [new ChangeRecord(ChangeOperation::UPDATE, 'Address', 7, 'Home', [
            'fields' => ['price' => ['before' => '15', 'after' => '17']],
            'lang' => [],
        ])]);

        $plan = $this->batch->plan(1, [1, 2], $this->employee, self::rights());
        $result = $this->batch->apply(1, [1, 2], $this->employee, self::rights(), 5, 1);

        self::assertTrue($plan['can_revert']);
        self::assertNull($result['stopped_at'], 'The undo of change 2 is part of the batch, not later work.');
        self::assertSame([2, 1], array_column($result['reverted'], 'change_id'));
        self::assertArrayNotHasKey(7, $this->shop->objects['Address'] ?? []);
    }

    public function testApply_CreationWhoseEditAndItsUndoCancelOut_IsRemoved(): void
    {
        $address = new \Address();
        $address->id = 7;
        $address->price = '15';
        $fingerprint = ObjectDiff::fingerprint(ObjectDiff::read($address, FakeShopObjects::FIELDS));
        $this->shop->put($address);
        $this->store->add(1, [new ChangeRecord(ChangeOperation::CREATE, 'Address', 7, 'Home', ['fingerprint' => $fingerprint])]);
        $edit = ['fields' => ['price' => ['before' => '15', 'after' => '17']], 'lang' => []];
        $this->store->add(2, [new ChangeRecord(ChangeOperation::UPDATE, 'Address', 7, 'Home', $edit)], 'product_update', 1, null, 3);
        $undo = ['fields' => ['price' => ['before' => '17', 'after' => '15']], 'lang' => []];
        $this->store->add(3, [new ChangeRecord(ChangeOperation::UPDATE, 'Address', 7, 'Home', $undo)], UndoPolicy::REVERT_TOOL, 1, 2);

        $result = $this->batch->apply(1, [1, 2, 3], $this->employee, self::rights(), 5, 1);

        self::assertNull($result['stopped_at'], 'The undo of the cancelled edit is not later work.');
        self::assertSame([1], array_column($result['reverted'], 'change_id'));
        self::assertArrayNotHasKey(7, $this->shop->objects['Address'] ?? []);
    }

    public function testPlan_OtherFieldChangedOutsideMcp_IsNotLiftedByANewerChangeOfAnotherField(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '18', '0'));
        $this->store->add(1, [self::price(7, '15', '16')]);
        $this->store->add(2, [new ChangeRecord(ChangeOperation::UPDATE, 'HistoryTestProduct', 7, 'P', [
            'fields' => ['active' => ['before' => '1', 'after' => '0']],
            'lang' => [],
        ])]);

        $plan = $this->batch->plan(1, [1, 2], $this->employee, self::rights());

        self::assertFalse($plan['can_revert']);
        self::assertSame(1, $plan['changes'][1]['change_id']);
        self::assertSame('changed_since', $plan['changes'][1]['blocker']);
    }

    public function testPlan_ChangeAndItsOwnUndo_CancelOut(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '15'));
        $this->store->add(1, [self::price(7, '15', '16')], 'product_update', 1, null, 2);
        $this->store->add(2, [self::price(7, '16', '15')], UndoPolicy::REVERT_TOOL, 1, 1);

        $plan = $this->batch->plan(1, [1, 2], $this->employee, self::rights());
        $result = $this->batch->apply(1, [1, 2], $this->employee, self::rights(), 5, 1);

        self::assertTrue($plan['can_revert']);
        self::assertSame([], $plan['changes']);
        self::assertSame([['change_id' => 1, 'undone_by' => 2]], $plan['cancelled_out']);
        self::assertSame([], $result['reverted']);
        self::assertSame('15', $this->shop->objects['HistoryTestProduct'][7]->price);
    }

    public function testPlan_LaterChangeOfAnotherEmployeeListedInTheBatch_NeitherLiftsNorNamesIt(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '17'));
        $this->store->add(1, [self::price(7, '15', '16')]);
        $this->store->add(2, [self::price(7, '16', '17')], 'product_update', 2);

        $alone = $this->batch->plan(1, [1], $this->employee, self::rights());
        $probed = $this->batch->plan(1, [1, 2], $this->employee, self::rights());

        self::assertSame('changed_since', $alone['changes'][0]['blocker']);
        self::assertArrayNotHasKey('later_changes_outside_batch', $alone['changes'][0]);
        self::assertSame('denied', $probed['changes'][0]['blocker']);
        self::assertSame('changed_since', $probed['changes'][1]['blocker'], 'A set the employee may not undo does not count as part of the batch.');
        self::assertArrayNotHasKey('later_changes_outside_batch', $probed['changes'][1]);
    }

    public function testPlan_LaterChangeOfAnotherEmployeeNotListed_AnswersAsWithoutIt(): void
    {
        // Sets 1 and 3 of the caller on the price; set 2 of another employee on another field.
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '17', '0'));
        $this->store->add(1, [self::price(7, '15', '16')]);
        $this->store->add(3, [self::price(7, '16', '17')]);
        $without = $this->batch->plan(1, [1, 3], $this->employee, self::rights());
        $this->store->add(2, [new ChangeRecord(ChangeOperation::UPDATE, 'HistoryTestProduct', 7, 'P', [
            'fields' => ['active' => ['before' => '1', 'after' => '0']],
            'lang' => [],
        ])], 'product_update', 2);

        $with = $this->batch->plan(1, [1, 3], $this->employee, self::rights());

        self::assertTrue($without['can_revert']);
        self::assertSame($without['can_revert'], $with['can_revert'], 'The plan does not tell whether someone else changed the product.');
    }

    public function testPlan_StoppedUndoGivenWithItsChange_DoesNotCancelOut(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '15'));
        $this->store->add(1, [self::price(7, '15', '16')], 'product_update', 1, null, 2);
        $this->store->sets[2] = new \Mintfull\MintyMcpServer\History\ChangeSet(2, 1, 1, 'Jane Doe', 5, 'Claude', UndoPolicy::REVERT_TOOL, \Mintfull\MintyMcpServer\History\ChangeSet::STATUS_FAILED, null, 1, 1, null, '2026-11-21 10:00:00', [self::price(7, '16', '15')]);

        $plan = $this->batch->plan(1, [1, 2], $this->employee, self::rights());

        self::assertSame([], $plan['cancelled_out']);
    }

    private function twoPriceChanges(string $now): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', $now));
        $this->store->add(1, [self::price(7, '15', '16')]);
        $this->store->add(2, [self::price(7, '16', '17')]);
    }

    private static function price(int $id, string $before, string $after): ChangeRecord
    {
        return new ChangeRecord(ChangeOperation::UPDATE, 'HistoryTestProduct', $id, 'P', [
            'fields' => ['price' => ['before' => $before, 'after' => $after]],
            'lang' => [],
        ]);
    }

    /**
     * @return \Closure(RightInterface): bool
     */
    private static function rights(): \Closure
    {
        return static fn (RightInterface $right): bool => true;
    }
}
