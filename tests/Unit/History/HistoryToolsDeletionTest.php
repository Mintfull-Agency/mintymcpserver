<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\ChangeReverter;
use Mintfull\MintyMcpServer\History\DeletionPolicy;
use Mintfull\MintyMcpServer\History\HistoryAccess;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Tool\HistoryTools;
use PHPUnit\Framework\TestCase;

/**
 * change_revert names the deletion that blocks an undo, and why.
 */
final class HistoryToolsDeletionTest extends TestCase
{
    private InMemoryChangeStore $store;
    private FakeShopObjects $shop;
    private ToolDefinition $revert;

    protected function setUp(): void
    {
        $this->store = new InMemoryChangeStore();
        $this->shop = new FakeShopObjects();
        $registry = new ToolRegistry();
        $registry->add(new ToolDefinition('manufacturer_delete', 'T', 'D', [], [], Capability::PRODUCTS_UPDATE, static fn (): array => [], readOnly: false));
        $tools = new HistoryTools(
            $this->store,
            new ChangeReverter($this->store, $this->shop, $this->createStub(ModuleLogger::class)),
            new HistoryAccess($this->store, $registry)
        );
        foreach ($tools->getTools() as $tool) {
            if (HistoryTools::REVERT_TOOL === $tool->name) {
                $this->revert = $tool;
            }
        }
    }

    public function testRevert_SetWithAHeavyDeletion_NamesTheObjectAndTheReason(): void
    {
        $this->store->add(1, [
            new ChangeRecord(ChangeOperation::DELETE, 'Manufacturer', 5, 'Acme', ['reason' => DeletionPolicy::REASON_CART_RULE_CONDITIONS]),
        ], 'manufacturer_delete');

        try {
            ($this->revert->handler)(new Args(['change_id' => 1]), self::context());
            self::fail('The undo should be refused.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('Manufacturer 5 "Acme" (cart rule conditions on it were removed with it)', $e->getMessage());
        }
    }

    public function testRevert_IdTakenAgain_SaysWhichDeletedObjectCannotBeRecreated(): void
    {
        // A brand holding the id again (stored under the core class name the rights know).
        $this->shop->objects['Manufacturer'][5] = FakeShopObjects::brand(5, 'Other');
        $this->store->add(1, [
            new ChangeRecord(ChangeOperation::DELETE_UNDOABLE, 'Manufacturer', 5, 'Acme', [
                'shops' => [],
                'states' => [0 => ['fields' => ['price' => '1'], 'lang' => []]],
            ]),
        ], 'manufacturer_delete');

        try {
            ($this->revert->handler)(new Args(['change_id' => 1]), self::context());
            self::fail('The undo should be refused.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('Manufacturer 5 (an object with this id exists again)', $e->getMessage());
        }
    }

    public function testRevert_OverlappingPriceWrittenSince_NamesTheOtherPrice(): void
    {
        $this->shop->clashes['Manufacturer:5'] = ['price=1' => [13]];
        $this->store->add(1, [
            new ChangeRecord(ChangeOperation::DELETE_UNDOABLE, 'Manufacturer', 5, 'Acme', [
                'shops' => [],
                'states' => [0 => ['fields' => ['price' => '1'], 'lang' => []]],
            ]),
        ], 'manufacturer_delete');

        try {
            ($this->revert->handler)(new Args(['change_id' => 1]), self::context());
            self::fail('The undo should be refused.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('Manufacturer 5 (specific price #13 was written since for the same buyers, quantity and an overlapping period)', $e->getMessage());
            self::assertStringContainsString('change or delete the other one first', (string) $e->hint());
        }
    }

    private static function context(): AuthContext
    {
        // Recreating a brand needs the right to create brands, as manufacturer_create.
        $effective = [Capability::PRODUCTS_UPDATE, Capability::BRANDS_CREATE];
        $employee = new \Employee();
        $employee->id = 1;

        return new AuthContext(
            new Token(1, 1, 1, 'test', 'mcp_test', $effective, [], null, null, null, null, new \DateTimeImmutable()),
            $employee,
            1,
            1,
            new AccessReport($effective, []),
            '127.0.0.1'
        );
    }
}
