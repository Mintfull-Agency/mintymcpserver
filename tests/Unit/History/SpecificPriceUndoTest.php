<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\ChangeReverter;
use Mintfull\MintyMcpServer\History\DeletionPolicy;
use Mintfull\MintyMcpServer\History\PrestaShopObjects;
use Mintfull\MintyMcpServer\History\RevertFailed;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An undo never puts back a specific price that overlaps another one written since.
 */
final class SpecificPriceUndoTest extends TestCase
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

    /**
     * @return iterable<string, array{array<string, mixed>, list<int>}>
     */
    public static function provideRows(): iterable
    {
        yield 'identical price' => [[], [13]];
        yield 'period that meets it' => [['from' => '2027-01-15 00:00:00', 'to' => '2027-03-01 00:00:00'], [13]];
        yield 'open-ended price' => [['from' => '0000-00-00 00:00:00', 'to' => '0000-00-00 00:00:00'], [13]];
        yield 'period after it' => [['from' => '2027-02-01 00:00:00', 'to' => '2027-03-01 00:00:00'], []];
        yield 'other customer group' => [['id_group' => 3], []];
        yield 'other quantity' => [['from_quantity' => 5], []];
        yield 'other shop' => [['id_shop' => 2], []];
        yield 'price of a catalog price rule' => [['id_specific_price_rule' => 4], []];
        yield 'price of a cart' => [['id_cart' => 8], []];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<int> $expected
     */
    #[DataProvider('provideRows')]
    public function testClashingPrices_OtherRow_IsAClashOnlyWhenBuyersQuantityAndDatesMeet(array $row, array $expected): void
    {
        self::assertSame($expected, PrestaShopObjects::clashingPrices(self::price(), [self::price(['id_specific_price' => 13] + $row)]));
    }

    public function testClashingPrices_FieldsOfAnotherClass_AreNeverAClash(): void
    {
        self::assertSame([], PrestaShopObjects::clashingPrices(['price' => '3', 'active' => '1'], [self::price(['id_specific_price' => 13])]));
    }

    public function testRevert_DeletedPriceOverlappingOneWrittenSince_IsRefusedAndChangesNothing(): void
    {
        $this->shop->restorable[] = 'HistoryTestBrand';
        $this->shop->clashes['HistoryTestBrand:12'] = ['price=3' => [13]];
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::DELETE_UNDOABLE, 'HistoryTestBrand', 12, '-20 %', [
            'shops' => [],
            'states' => [0 => ['fields' => ['price' => '3'], 'lang' => []]],
        ])]);

        $preview = $this->reverter->preview($set);
        self::assertFalse($preview['can_revert']);
        self::assertSame('changed_since', $preview['blocker']);
        self::assertContains(['reason' => DeletionPolicy::CONFLICT_OVERLAPPING_PRICE, 'ids' => [13]], $preview['objects'][0]['conflicts']);

        try {
            $this->reverter->revert($set, 1, 5, 1);
            self::fail('The revert should be refused.');
        } catch (RevertFailed $e) {
            self::assertNull($e->partialChangeId);
        }
        self::assertSame([], $this->shop->recreated);
    }

    public function testPreview_UpdateUndoPuttingBackOverlappingValues_IsAConflict(): void
    {
        $this->shop->put(FakeShopObjects::product(12, 'Pull', '24.90'));
        // The old value meets price 13, the current one does not.
        $this->shop->clashes['HistoryTestProduct:12'] = ['price=19.90' => [13]];
        $set = $this->store->add(1, [self::update()]);

        $preview = $this->reverter->preview($set);

        self::assertFalse($preview['can_revert']);
        self::assertContains(['reason' => DeletionPolicy::CONFLICT_OVERLAPPING_PRICE, 'ids' => [13]], $preview['objects'][0]['conflicts']);
    }

    public function testPreview_UpdateUndoWithAnOverlapAlreadyThere_IsNotAConflict(): void
    {
        $this->shop->put(FakeShopObjects::product(12, 'Pull', '24.90'));
        // Price 13 meets it today already: the undo does not make it worse.
        $this->shop->clashes['HistoryTestProduct:12'] = ['price=19.90' => [13], 'price=24.90' => [13]];
        $set = $this->store->add(1, [self::update()]);

        $preview = $this->reverter->preview($set);

        self::assertTrue($preview['can_revert']);
        self::assertSame([], $preview['objects'][0]['conflicts']);
    }

    private static function update(): ChangeRecord
    {
        return new ChangeRecord(ChangeOperation::UPDATE, 'HistoryTestProduct', 12, 'Pull', [
            'fields' => ['price' => ['before' => '19.90', 'after' => '24.90']],
            'lang' => [],
        ]);
    }

    /**
     * A raw specific_price row: 20 % for everyone on shop 1 in January 2027.
     *
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private static function price(array $changes = []): array
    {
        return $changes + [
            'id_specific_price' => 12,
            'id_specific_price_rule' => 0,
            'id_cart' => 0,
            'id_product' => 7,
            'id_product_attribute' => 0,
            'id_shop' => 1,
            'id_shop_group' => 0,
            'id_currency' => 0,
            'id_country' => 0,
            'id_group' => 0,
            'id_customer' => 0,
            'from_quantity' => 1,
            'price' => '-1.000000',
            'reduction_type' => 'percentage',
            'reduction' => '0.200000',
            'reduction_tax' => 1,
            'from' => '2027-01-01 00:00:00',
            'to' => '2027-01-31 23:59:59',
        ];
    }
}
