<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Shipping;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Shipping\CarrierEditor;
use Mintfull\MintyMcpServer\Shipping\CarrierReader;
use Mintfull\MintyMcpServer\Shipping\CarrierState;
use Mintfull\MintyMcpServer\Shipping\CarrierWriter;
use Mintfull\MintyMcpServer\Tests\Unit\Order\OrderTestCase;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Carrier 2 (reference 2) of shop 1, billed by weight, served in zones 1 and 9.
 */
final class CarrierEditorTest extends OrderTestCase
{
    private CarrierReader&MockObject $reader;
    private CarrierWriter&MockObject $writer;

    /** Whether the writes run inside CarrierWriter::atomically(). */
    private bool $inTransaction = false;

    /** @var array<int, array<string, mixed>> carrier states by id_carrier */
    private array $states = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->reader = $this->createMock(CarrierReader::class);
        $this->writer = $this->createMock(CarrierWriter::class);
        $this->writer->method('atomically')->willReturnCallback(function (callable $call): mixed {
            $this->inTransaction = true;
            try {
                return $call();
            } finally {
                $this->inTransaction = false;
            }
        });
        $this->states = [2 => self::state()];
        $this->reader->method('row')->willReturnCallback(fn (int $id): ?array => isset($this->states[$id]) || 1 === $id ? [
            'id_carrier' => $id,
            'id_reference' => 2,
            'name' => 'My carrier',
            'deleted' => 1 === $id ? '1' : '0',
            'active' => '1',
            'is_module' => '0',
            'shipping_external' => '0',
            'need_range' => '0',
            'external_module_name' => '',
        ] : null);
        $this->reader->method('state')->willReturnCallback(fn (int $id): ?array => $this->states[$id] ?? null);
        $this->reader->method('shops')->willReturnCallback(fn (int $id): array => $this->states[$id]['shops'] ?? []);
        $this->reader->method('liveVersion')->willReturn(2);
        $this->reader->method('zones')->willReturn([1 => ['name' => 'Europe', 'active' => true], 9 => ['name' => 'France', 'active' => true], 4 => ['name' => 'Asia', 'active' => true]]);
        $this->reader->method('groups')->willReturn([1 => 'Visitor', 2 => 'Guest', 3 => 'Customer']);
        $this->reader->method('taxRulesGroups')->willReturn([1 => 'FR Standard Rate (20%)']);
        $this->reader->method('shopNames')->willReturn([1 => 'Shop one', 2 => 'Shop two']);
        $this->reader->method('otherActiveCarriers')->willReturn(1);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function state(array $overrides = []): array
    {
        return CarrierState::normalize($overrides + [
            'id_carrier' => 2,
            'id_reference' => 2,
            'shops' => [1],
            'name' => 'My carrier',
            'delay' => [1 => 'Livraison le lendemain'],
            'active' => true,
            'shipping_handling' => true,
            'id_tax_rules_group' => 1,
            'billing' => CarrierState::BILLING_WEIGHT,
            'zones' => [1, 9],
            'groups' => [1, 2, 3],
            'ranges' => [['from' => 0, 'to' => 1, 'prices' => [1 => 5, 9 => 3]], ['from' => 1, 'to' => 3, 'prices' => [1 => 6, 9 => 4]]],
        ]);
    }

    private function editor(string $version, bool $migrated, int $orders): CarrierEditor
    {
        $this->reader->method('psVersion')->willReturn($version);
        $this->reader->method('migratedCarrierPage')->willReturn($migrated);
        $this->reader->method('orderCount')->willReturn($orders);
        $this->reader->method('hasOrders')->willReturn($orders > 0);

        return new CarrierEditor($this->reader, $this->writer);
    }

    public function testUpdate_DryRun_WritesNothingAndSaysANewVersionWouldBeCreated(): void
    {
        $this->writer->expects(self::never())->method('write');
        $this->writer->expects(self::never())->method('copyVersion');

        $result = $this->editor('8.1.7', false, 0)->update(self::context(), 2, ['name' => 'Express'], false, true);

        self::assertTrue($result['dry_run']);
        self::assertSame(['name'], $result['changed']);
        self::assertSame(['name' => 'My carrier'], $result['before']);
        self::assertSame(['name' => 'Express'], $result['after']);
        self::assertTrue($result['new_version']);
        self::assertStringContainsString('new id_carrier', implode(' ', $result['notes']));
    }

    public function testUpdate_PrestaShop8_CopiesAtEveryEditAndReportsTheNewId(): void
    {
        $this->writer->expects(self::once())->method('copyVersion')->with(2, 1)->willReturnCallback(function (): int {
            $this->states[7] = self::state(['id_carrier' => 7]);

            return 7;
        });
        $this->writer->expects(self::once())->method('write')->with(7, 1)->willReturnCallback(function (int $id, int $shop, array $current, array $target): void {
            $this->states[7] = $target + ['id_carrier' => 7];
        });
        $this->writer->expects(self::once())->method('carrierUpdated')->with(2, 7);

        $result = $this->editor('8.1.7', false, 0)->update(self::context(), 2, ['name' => 'Express'], false, false);

        self::assertSame(7, $result['id_carrier']);
        self::assertSame(2, $result['previous_id_carrier']);
        self::assertSame(['name' => 'Express'], $result['after']);
        self::assertStringContainsString('use 7 from now on', implode(' ', $result['notes']));
    }

    public function testUpdate_PrestaShop9WithoutOrders_UpdatesInPlace(): void
    {
        $this->writer->expects(self::never())->method('copyVersion');
        $this->writer->expects(self::once())->method('write')->with(2, 1);

        $result = $this->editor('9.2.0', true, 0)->update(self::context(), 2, ['grade' => 5], false, false);

        self::assertFalse($result['new_version']);
        self::assertSame(2, $result['id_carrier']);
        self::assertArrayNotHasKey('previous_id_carrier', $result);
    }

    public function testUpdate_PrestaShop9WithOrders_Copies(): void
    {
        $this->writer->expects(self::once())->method('copyVersion')->willReturnCallback(function (): int {
            $this->states[8] = self::state(['id_carrier' => 8]);

            return 8;
        });

        $result = $this->editor('9.2.0', true, 5)->update(self::context(), 2, ['grade' => 5], false, false);

        self::assertTrue($result['new_version']);
        self::assertSame(8, $result['id_carrier']);
    }

    public function testUpdate_OldVersionGiven_FollowsTheVersionInUse(): void
    {
        $result = $this->editor('9.2.0', true, 0)->update(self::context(), 1, ['grade' => 5], false, true);

        self::assertSame(2, $result['id_carrier']);
        self::assertStringContainsString('old version', $result['notes'][0]);
    }

    public function testUpdate_UnknownCarrier_IsNotFound(): void
    {
        $this->expectException(NotFoundException::class);

        $this->editor('9.2.0', true, 0)->update(self::context(), 99, ['grade' => 5], false, true);
    }

    public function testUpdate_FreeWithHandlingFees_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('cannot add handling fees');

        $this->editor('9.2.0', true, 0)->update(self::context(), 2, ['is_free' => true, 'shipping_handling' => true], false, true);
    }

    public function testUpdate_Free_TurnsHandlingFeesOff(): void
    {
        $result = $this->editor('9.2.0', true, 0)->update(self::context(), 2, ['is_free' => true], false, true);

        self::assertSame(['is_free', 'shipping_handling'], $result['changed']);
    }

    public function testUpdate_NoGroup_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('at least one customer group');

        $this->editor('9.2.0', true, 0)->update(self::context(), 2, ['groups' => []], false, true);
    }

    public function testUpdate_UnknownZone_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Unknown zone(s): 77');

        $this->editor('9.2.0', true, 0)->update(self::context(), 2, ['zones' => [1, 77]], false, true);
    }

    public function testUpdate_AddedZone_NotesItsCostIsZero(): void
    {
        $result = $this->editor('9.2.0', true, 0)->update(self::context(), 2, ['zones' => [1, 4, 9]], false, true);

        self::assertStringContainsString('Zone(s) 4 get a cost of 0', implode(' ', $result['notes']));
    }

    public function testUpdate_CarrierOnOtherShops_NeedsAllShops(): void
    {
        $this->states[2] = self::state(['shops' => [1, 2]]);
        \Shop::$multistore = true;
        $ctx = self::context();
        $ctx->employee->superAdmin = true;

        try {
            $this->editor('9.2.0', true, 0)->update($ctx, 2, ['grade' => 5], false, true);
            self::fail('Expected a conflict.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('Shop two', $e->getMessage());
        }
    }

    public function testUpdate_CarrierOnShopsTheEmployeeCannotManage_IsForbidden(): void
    {
        $this->states[2] = self::state(['shops' => [1, 2]]);
        \Shop::$multistore = true;
        $this->expectException(ForbiddenException::class);

        $this->editor('9.2.0', true, 0)->update(self::context(), 2, ['grade' => 5], true, true);
    }

    public function testUpdate_SameSettings_WritesNothing(): void
    {
        $this->writer->expects(self::never())->method('write');

        $result = $this->editor('8.1.7', false, 0)->update(self::context(), 2, ['name' => 'My carrier'], false, false);

        self::assertSame([], $result['changed']);
        self::assertFalse($result['new_version']);
    }

    public function testSetActive_LastEnabledCarrierOfTheShop_IsRefused(): void
    {
        $reader = $this->createMock(CarrierReader::class);
        $reader->method('row')->willReturn(['id_reference' => 2, 'deleted' => '0']);
        $reader->method('state')->willReturn(self::state());
        $reader->method('shops')->willReturn([1]);
        $reader->method('psVersion')->willReturn('9.2.0');
        $reader->method('otherActiveCarriers')->willReturn(0);
        $reader->method('shopNames')->willReturn([1 => 'Shop one']);
        $this->writer->expects(self::never())->method('write');
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('last enabled carrier');

        (new CarrierEditor($reader, $this->writer))->setActive(self::context(), 2, false, false, false);
    }

    public function testSetActive_Disable_InPlaceWithoutHook(): void
    {
        $this->writer->expects(self::never())->method('copyVersion');
        $this->writer->expects(self::once())->method('write')->with(2, 1);
        $this->writer->expects(self::never())->method('carrierUpdated');

        $result = $this->editor('8.1.7', false, 4)->setActive(self::context(), 2, false, false, false);

        self::assertSame(['active'], $result['changed']);
        self::assertFalse($result['new_version']);
    }

    public function testSetRanges_DryRun_ShowsTheGridAndWritesNothing(): void
    {
        $this->writer->expects(self::never())->method('write');

        $result = $this->editor('9.2.0', true, 5)->setRanges(self::context(), 2, null, [
            ['from' => 0, 'to' => 1, 'price' => 5.5],
            ['from' => 1, 'to' => 5, 'prices' => [['id_zone' => 9, 'price' => 4]], 'price' => 6],
        ], null, false, true);

        self::assertSame(['ranges'], $result['changed']);
        self::assertSame('{}', json_encode($result['before']), 'An empty set of settings stays a JSON object.');
        self::assertSame('{}', json_encode($result['after']));
        self::assertTrue($result['new_version']);
        self::assertSame(4, $result['grid']['changed_costs']);
        self::assertSame([['from' => 1.0, 'to' => 3.0, 'prices' => [
            ['id_zone' => 1, 'zone' => 'Europe', 'price' => 6.0],
            ['id_zone' => 9, 'zone' => 'France', 'price' => 4.0],
        ]]], $result['grid']['removed_ranges']);
    }

    public function testSetRanges_FreeCarrier_IsRefused(): void
    {
        $this->states[2] = self::state(['is_free' => true, 'shipping_handling' => false]);
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('This carrier is free');

        $this->editor('9.2.0', true, 0)->setRanges(self::context(), 2, null, [['from' => 0, 'to' => 1, 'price' => 1]], null, false, true);
    }

    public function testSetRanges_CostsSetPerShop_IsRefused(): void
    {
        $this->reader->method('scopedCosts')->willReturn(3);
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('one shop or one shop group');

        $this->editor('9.2.0', true, 0)->setRanges(self::context(), 2, null, [['from' => 0, 'to' => 1, 'price' => 1]], null, false, true);
    }

    public function testUpdate_WriteFailsAfterTheCopy_CopyAndWriteShareOneTransaction(): void
    {
        $this->writer->expects(self::once())->method('copyVersion')->willReturnCallback(function (): int {
            self::assertTrue($this->inTransaction);
            $this->states[7] = self::state(['id_carrier' => 7]);

            return 7;
        });
        $this->writer->expects(self::once())->method('write')->willReturnCallback(function (): void {
            self::assertTrue($this->inTransaction);

            throw new \RuntimeException('Range 2 could not be saved.');
        });
        $this->writer->expects(self::never())->method('carrierUpdated');
        $this->expectExceptionMessage('Range 2 could not be saved.');

        $this->editor('8.1.7', false, 0)->update(self::context(), 2, ['name' => 'Express'], false, false);
    }

    public function testRestore_RecordedSettings_AreAppliedToTheVersionInUse(): void
    {
        $this->states[2] = self::state(['name' => 'Express', 'grade' => 5]);
        $this->writer->expects(self::once())->method('write')->with(2, 1)->willReturnCallback(function (int $id, int $shop, array $current, array $target, array $changed): void {
            self::assertSame(['name', 'grade'], $changed);
            $this->states[2] = $target;
        });

        $id = $this->editor('9.2.0', true, 0)->restore(2, self::state(), ['name', 'grade'], 1);

        self::assertSame(2, $id);
        self::assertSame('My carrier', $this->states[2]['name']);
    }

    public function testRestore_LaterEditOfAnotherSetting_KeepsIt(): void
    {
        // Renamed, then graded 3 -> 7 by a later edit: undoing the rename leaves the grade at 7.
        $this->states[2] = self::state(['name' => 'Express', 'grade' => 7]);
        $this->writer->expects(self::once())->method('write')->with(2, 1)->willReturnCallback(function (int $id, int $shop, array $current, array $target, array $changed): void {
            self::assertSame(['name'], $changed);
            $this->states[2] = $target;
        });

        $this->editor('9.2.0', true, 0)->restore(2, self::state(['grade' => 3]), ['name'], 1);

        self::assertSame(['My carrier', 7], [$this->states[2]['name'], $this->states[2]['grade']]);
    }
}
