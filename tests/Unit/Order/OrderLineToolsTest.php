<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Order\CoreOrderCommands;
use Mintfull\MintyMcpServer\Order\OrderEditor;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Tool\OrderLineTools;

final class OrderLineToolsTest extends OrderTestCase
{
    public function testGetTools_VersionWithShipments_ListsNothing(): void
    {
        $core = $this->createMock(CoreOrderCommands::class);
        $core->method('canEditLines')->willReturn(false);

        self::assertSame([], (new OrderLineTools($this->createMock(OrderEditor::class), $core))->getTools());
    }

    public function testGetTools_EditableLines_ListsTheThreeToolsUnderOrdersUpdate(): void
    {
        $core = $this->createMock(CoreOrderCommands::class);
        $core->method('canEditLines')->willReturn(true);
        $tools = (new OrderLineTools($this->createMock(OrderEditor::class), $core))->getTools();

        self::assertSame(['order_add_product', 'order_update_product', 'order_delete_product'], array_map(static fn ($tool): string => $tool->name, $tools));
        foreach ($tools as $tool) {
            self::assertSame(Capability::ORDERS_UPDATE, $tool->capability);
            self::assertFalse($tool->readOnly);
        }
        self::assertSnakeCaseArguments($tools);
    }

    public function testGetTools_DeleteProduct_AlsoNeedsTheOrdersDeleteRight(): void
    {
        $core = $this->createMock(CoreOrderCommands::class);
        $core->method('canEditLines')->willReturn(true);
        $tools = (new OrderLineTools($this->createMock(OrderEditor::class), $core))->getTools();
        $required = [];
        foreach ($tools as $tool) {
            $required[$tool->name] = $tool->requiredCapabilities();
        }

        // As deleteProductAction of the order page: "delete" on Orders.
        self::assertSame([Capability::ORDERS_UPDATE, Capability::ORDERS_DELETE], $required['order_delete_product']);
        self::assertSame([Capability::ORDERS_UPDATE], $required['order_add_product']);
        self::assertSame([Capability::ORDERS_UPDATE], $required['order_update_product']);
    }

    public function testDeleteProduct_WithoutDryRun_DefaultsToADryRun(): void
    {
        $core = $this->createMock(CoreOrderCommands::class);
        $core->method('canEditLines')->willReturn(true);
        $editor = $this->createMock(OrderEditor::class);
        $editor->expects(self::once())->method('deleteProduct')->with(7, 3, true)->willReturn(['dry_run' => true]);

        (self::tool(new OrderLineTools($editor, $core), 'order_delete_product')->handler)(new Args(['id_order' => 7, 'id_order_detail' => 3]), self::context());
    }
}
