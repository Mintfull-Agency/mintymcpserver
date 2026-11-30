<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\HistoryAccess;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\RightInterface;
use PHPUnit\Framework\TestCase;

final class HistoryAccessTest extends TestCase
{
    private InMemoryChangeStore $store;
    private HistoryAccess $access;

    protected function setUp(): void
    {
        $this->store = new InMemoryChangeStore();
        $registry = new ToolRegistry();
        $registry->add(new ToolDefinition('product_update', 'T', 'D', [], [], Capability::PRODUCTS_UPDATE, static fn (): array => [], readOnly: false));
        $registry->add(new ToolDefinition('customer_update', 'T', 'D', [], [], Capability::CUSTOMERS_UPDATE, static fn (): array => [], readOnly: false, logArguments: false, alsoRequires: [Capability::PERSONAL_DATA_READ]));
        $this->access = new HistoryAccess($this->store, $registry);
    }

    public function testDenial_AuthorWithTheRightsOfTheTool_IsAllowed(): void
    {
        $set = $this->store->add(1, [self::record()], 'product_update', 1);

        self::assertNull($this->access->denial($set, self::employee(1), self::rights([Capability::PRODUCTS_UPDATE])));
    }

    public function testDenial_AnotherEmployee_IsRefused(): void
    {
        $set = $this->store->add(1, [self::record()], 'product_update', 1);

        self::assertSame(HistoryAccess::DENIED_NOT_YOURS, $this->access->denial($set, self::employee(2), self::rights([Capability::PRODUCTS_UPDATE]))['reason'] ?? null);
    }

    public function testDenial_SuperAdministratorOnAnotherEmployeesChange_IsAllowed(): void
    {
        $set = $this->store->add(1, [self::record()], 'product_update', 1);

        self::assertNull($this->access->denial($set, self::employee(2, true), self::rights([Capability::PRODUCTS_UPDATE])));
    }

    public function testDenial_WithoutTheRightOfTheTool_NamesTheRight(): void
    {
        $set = $this->store->add(1, [self::record()], 'customer_update', 1);

        self::assertSame(
            ['reason' => HistoryAccess::DENIED_MISSING_RIGHT, 'right' => 'personal_data.read'],
            $this->access->denial($set, self::employee(1), self::rights([Capability::CUSTOMERS_UPDATE]))
        );
    }

    public function testDenial_ToolNoLongerInstalled_IsRefusedThroughMcpEvenToASuperAdministrator(): void
    {
        $set = $this->store->add(1, [self::record()], 'removed_module_tool', 1);

        // Their connection may hold fewer rights than their account: nothing to check them against.
        self::assertSame(HistoryAccess::DENIED_UNKNOWN_TOOL, $this->access->denial($set, self::employee(1, true), self::rights([]))['reason'] ?? null);
    }

    public function testDenial_ToolNoLongerInstalled_SuperAdministratorDecidesInTheBackOffice(): void
    {
        $set = $this->store->add(1, [self::record()], 'removed_module_tool', 1);

        self::assertNull($this->access->denial($set, self::employee(2, true), self::rights([]), true));
        self::assertSame(HistoryAccess::DENIED_UNKNOWN_TOOL, $this->access->denial($set, self::employee(1), self::rights([]), true)['reason'] ?? null);
    }

    public function testRootTool_UndoOfAnUndo_IsTheToolOfTheOriginalChange(): void
    {
        $this->store->add(1, [self::record()], 'customer_update', 1);
        $this->store->add(2, [self::record()], 'change_revert', 1, 1);
        $redo = $this->store->add(3, [self::record()], 'change_revert', 1, 2);

        self::assertSame('customer_update', $this->access->rootTool($redo)?->name);
        self::assertFalse($this->access->showsValues($redo), 'Values of personal data tools stay hidden.');
        self::assertNotNull($this->access->denial($redo, self::employee(1), self::rights([Capability::PRODUCTS_UPDATE])));
    }

    public function testShowsValues_ToolThatLogsItsArguments_IsTrue(): void
    {
        self::assertTrue($this->access->showsValues($this->store->add(1, [self::record()], 'product_update', 1)));
    }

    private static function record(): ChangeRecord
    {
        return new ChangeRecord(ChangeOperation::UPDATE, 'Product', 7, 'Pull', ['fields' => ['price' => ['before' => '1', 'after' => '2']], 'lang' => []]);
    }

    private static function employee(int $id, bool $superAdmin = false): \Employee
    {
        $employee = new \Employee();
        $employee->id = $id;
        $employee->superAdmin = $superAdmin;

        return $employee;
    }

    /**
     * @param list<RightInterface> $granted
     *
     * @return \Closure(RightInterface): bool
     */
    private static function rights(array $granted): \Closure
    {
        $ids = array_map(static fn (RightInterface $right): string => $right->id(), $granted);

        return static fn (RightInterface $right): bool => in_array($right->id(), $ids, true);
    }
}
