<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Order\CoreOrderCommands;
use Mintfull\MintyMcpServer\Order\OrderEditor;
use Mintfull\MintyMcpServer\Tool\OrderLineTools;
use PHPUnit\Framework\TestCase;

final class CoreOrderCommandsTest extends TestCase
{
    public function testCanEditLines_CoreHandlersMissing_AnswersNoInsteadOfThrowing(): void
    {
        // The test autoloader has no PrestaShop core: the line handler classes do not exist,
        // as on a core that renamed or removed them. Listing the tools must not fail.
        $core = new CoreOrderCommands($this->createMock(ModuleLogger::class));

        self::assertFalse($core->canEditLines());
    }

    public function testGetTools_CoreHandlersMissing_ListsNothingInsteadOfBreakingToolsList(): void
    {
        $tools = new OrderLineTools($this->createMock(OrderEditor::class), new CoreOrderCommands($this->createMock(ModuleLogger::class)));

        self::assertSame([], $tools->getTools());
    }

    public function testForNameReservation_CoreHandlersMissing_KeepsTheLineToolNamesBuiltIn(): void
    {
        $tools = new OrderLineTools($this->createMock(OrderEditor::class), new CoreOrderCommands($this->createMock(ModuleLogger::class)));
        $registry = new ToolRegistry();
        $registry->addProvider($tools);
        $registry->reserveNamesOf($tools->forNameReservation());

        $names = array_map(static fn (ToolDefinition $tool): string => $tool->name, $tools->forNameReservation()->getTools());
        self::assertSame(['order_add_product', 'order_update_product', 'order_delete_product'], $names);
        self::assertNull($registry->get('order_add_product'));

        // A module may not take one of these names where the core cannot run the tool.
        $this->expectException(\InvalidArgumentException::class);
        $registry->add($tools->forNameReservation()->getTools()[0]);
    }
}
