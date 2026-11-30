<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\History\ChangeReverter;
use Mintfull\MintyMcpServer\History\ChangeStore;
use Mintfull\MintyMcpServer\History\RevertFailed;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Module switches in the history: reported by ModuleSwitcher, switched back on the same shops,
 * never past a rule of module_set_active that needs a confirmation.
 */
final class ModuleHistoryTest extends TestCase
{
    private FakeModuleStates $modules;
    private InMemoryChangeStore $store;
    private ChangeReverter $reverter;

    protected function setUp(): void
    {
        $shop = new FakeShopObjects();
        $this->modules = new FakeModuleStates();
        $this->modules->ids = ['ps_wirepayment' => 12, 'ps_mainmenu' => 13, 'mintymcpserver' => 14];
        $this->store = new InMemoryChangeStore();
        $this->reverter = new ChangeReverter($this->store, $shop, $this->createStub(ModuleLogger::class), new FakeStockLedger($shop), $this->modules);
    }

    public function testRecords_ModuleDisabledOnOneShop_KeepsTheStateOfThatShop(): void
    {
        $recording = new ChangeRecording('module_set_active', 1, 1, new FakeShopObjects());
        $recording->moduleWillSwitch('ps_mainmenu', 13, [1, 2]);
        $recording->moduleSwitched('ps_mainmenu', [2]);

        $records = $recording->records();

        self::assertCount(1, $records);
        self::assertSame(ChangeOperation::MODULE, $records[0]->operation);
        self::assertSame('Module:13', $records[0]->objectRef());
        self::assertSame(['name' => 'ps_mainmenu', 'active_before' => [1 => true], 'active_after' => [1 => false]], $records[0]->payload);
        self::assertSame(['active'], $records[0]->changedFields());
    }

    /**
     * @return iterable<string, array{list<int>|null}>
     */
    public static function provideSwitchesThatChangedNothing(): iterable
    {
        yield 'already in that state' => [[1, 2]];
        yield 'stopped before the end was reported' => [null];
    }

    /**
     * @param list<int>|null $after
     */
    #[DataProvider('provideSwitchesThatChangedNothing')]
    public function testRecords_SwitchThatChangedNothing_IsDropped(?array $after): void
    {
        $recording = new ChangeRecording('module_set_active', 1, 1, new FakeShopObjects());
        $recording->moduleWillSwitch('ps_mainmenu', 13, [1, 2]);
        if (null !== $after) {
            $recording->moduleSwitched('ps_mainmenu', $after);
        }

        self::assertSame([], $recording->records());
    }

    public function testStoreCodec_ModulePayload_KeepsTheShopIds(): void
    {
        $payload = ['name' => 'ps_mainmenu', 'active_before' => [1 => true, 3 => true], 'active_after' => [1 => false, 3 => false]];

        self::assertSame($payload, ChangeStore::decode(ChangeStore::encode($payload)));
    }

    public function testRevert_ModuleDisabled_EnablesItAgainOnThoseShopsAndRecordsTheUndo(): void
    {
        $this->modules->enabled['ps_mainmenu'] = [2];
        $set = $this->store->add(1, [self::switchOf('ps_mainmenu', [1 => true], [1 => false])], 'module_set_active');

        $preview = $this->reverter->preview($set, 9);
        $this->reverter->revert($set, 9, 5, 1);

        self::assertTrue($preview['can_revert']);
        self::assertSame('switch_module', $preview['objects'][0]['action']);
        self::assertSame([['field' => 'active', 'id_shop' => 1, 'id_lang' => null, 'now' => '0', 'restored' => '1']], $preview['objects'][0]['fields']);
        self::assertSame([['ps_mainmenu', true, [1]]], $this->modules->switches);
        self::assertSame([1, 2], $this->modules->enabled['ps_mainmenu']);
        self::assertSame(ChangeOperation::MODULE, $this->store->sets[100]->records[0]->operation);
        self::assertSame([1 => true], $this->store->sets[100]->records[0]->payload['active_after']);
    }

    public function testRevert_TheModuleUndo_CanBeRedone(): void
    {
        $this->modules->enabled['ps_mainmenu'] = [2];
        $set = $this->store->add(1, [self::switchOf('ps_mainmenu', [1 => true], [1 => false])], 'module_set_active');
        $this->reverter->revert($set, 9, 5, 1);

        $this->reverter->revert($this->store->sets[100], 9, 5, 1);

        self::assertSame([['ps_mainmenu', true, [1]], ['ps_mainmenu', false, [1]]], $this->modules->switches);
        self::assertSame([2], $this->modules->enabled['ps_mainmenu']);
    }

    public function testPreview_ModuleSwitchedAgainSince_IsAConflict(): void
    {
        $this->modules->enabled['ps_mainmenu'] = [1, 2];
        $set = $this->store->add(1, [self::switchOf('ps_mainmenu', [1 => true], [1 => false])], 'module_set_active');

        $preview = $this->reverter->preview($set, 9);

        self::assertFalse($preview['can_revert']);
        self::assertSame('changed_since', $preview['blocker']);
        self::assertSame(['reason' => 'field_changed_since', 'field' => 'active', 'id_shop' => 1, 'id_lang' => null, 'expected' => '0', 'current' => '1'], $preview['objects'][0]['conflicts'][0]);
    }

    public function testPreview_ModuleUninstalledSince_IsAConflict(): void
    {
        $set = $this->store->add(1, [self::switchOf('ps_mainmenu', [1 => true], [1 => false])], 'module_set_active');

        $preview = $this->reverter->preview($set, 9);

        self::assertFalse($preview['can_revert']);
        self::assertSame('deleted_since', $preview['objects'][0]['conflicts'][0]['reason']);
    }

    /**
     * @return iterable<string, array{string, array<int, bool>, array<int, bool>, list<int>, \Closure(FakeModuleStates): void, string}>
     */
    public static function provideUndosNeedingAConfirmation(): iterable
    {
        $none = static function (FakeModuleStates $modules): void {
        };
        yield 'would disable this MCP module itself' => ['mintymcpserver', [1 => false], [1 => true], [1], $none, ChangeReverter::MODULE_SELF];
        yield 'would disable a payment module' => ['ps_wirepayment', [1 => false], [1 => true], [1], static function (FakeModuleStates $modules): void {
            $modules->impact['ps_wirepayment'] = ['It is a payment module.'];
        }, ChangeReverter::MODULE_IMPACT];
        yield 'would enable a module with overrides' => ['ps_mainmenu', [1 => true], [1 => false], [], static function (FakeModuleStates $modules): void {
            $modules->overrides['ps_mainmenu'] = ['Product'];
        }, ChangeReverter::MODULE_OVERRIDES];
        yield 'would remove overrides other shops still use' => ['ps_mainmenu', [1 => false], [1 => true], [1, 2], static function (FakeModuleStates $modules): void {
            $modules->overrides['ps_mainmenu'] = ['Product'];
        }, ChangeReverter::MODULE_OVERRIDES];
    }

    /**
     * @param array<int, bool> $before
     * @param array<int, bool> $after
     * @param list<int> $enabled
     * @param \Closure(FakeModuleStates): void $rule
     */
    #[DataProvider('provideUndosNeedingAConfirmation')]
    public function testRevert_UndoNeedingAConfirmation_IsRefusedAndSwitchesNothing(string $name, array $before, array $after, array $enabled, \Closure $rule, string $reason): void
    {
        $this->modules->enabled[$name] = $enabled;
        $rule($this->modules);
        $set = $this->store->add(1, [self::switchOf($name, $before, $after)], 'module_set_active');

        try {
            $this->reverter->revert($set, 9, 5, 1);
            self::fail('The revert should be refused.');
        } catch (RevertFailed $e) {
            self::assertNull($e->partialChangeId);
            self::assertSame(ChangeReverter::BLOCKER_USE_MODULE_TOOL, $e->preview['blocker']);
            self::assertSame($reason, $e->preview['objects'][0]['conflicts'][0]['reason']);
        }

        self::assertSame([], $this->modules->switches);
    }

    public function testPreview_EmployeeMayNotConfigureTheModule_IsRefused(): void
    {
        $this->modules->enabled['ps_mainmenu'] = [2];
        $this->modules->employeeMayManage = false;
        $set = $this->store->add(1, [self::switchOf('ps_mainmenu', [1 => true], [1 => false])], 'module_set_active');

        self::assertTrue($this->reverter->preview($set)['can_revert'], 'Without an employee, only the rules of the module are checked.');
        self::assertSame(ChangeReverter::BLOCKER_MODULE_NOT_ALLOWED, $this->reverter->preview($set, 9)['blocker']);
    }

    public function testRecords_ModuleDisabledOnSeveralShops_KeepsEachShop(): void
    {
        $this->modules->enabled['ps_mainmenu'] = [1, 2];
        $recording = new ChangeRecording('module_set_active', 1, 1, new FakeShopObjects());
        ChangeCapture::begin($recording);
        try {
            $this->modules->switch('ps_mainmenu', false, [1, 2]);
        } finally {
            ChangeCapture::end($recording);
        }

        $records = $recording->records();

        self::assertCount(1, $records);
        self::assertSame([1 => false, 2 => false], $records[0]->payload['active_after']);
    }

    /**
     * @param array<int, bool> $before
     * @param array<int, bool> $after
     */
    private static function switchOf(string $name, array $before, array $after): ChangeRecord
    {
        return new ChangeRecord(ChangeOperation::MODULE, 'Module', 13, $name, ['name' => $name, 'active_before' => $before, 'active_after' => $after]);
    }
}
