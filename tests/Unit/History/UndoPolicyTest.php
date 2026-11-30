<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\UndoPolicy;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\RightInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UndoPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, RightInterface, bool, bool|null, bool}>
     */
    public static function provideTools(): iterable
    {
        yield 'product update' => ['product_update', Capability::PRODUCTS_UPDATE, false, null, true];
        yield 'read tool' => ['product_get', Capability::PRODUCTS_READ, true, null, false];
        yield 'order status' => ['order_update', Capability::ORDERS_UPDATE, false, null, false];
        yield 'refund' => ['order_refund_partial', Capability::ORDERS_REFUND, false, null, false];
        yield 'stock (undone by the opposite movement)' => ['stock_set_quantity', Capability::STOCK_UPDATE, false, null, true];
        yield 'module switch' => ['module_set_active', Capability::MODULES_UPDATE, false, null, true];
        yield 'cache clear' => ['cache_clear', Capability::CACHE_CLEAR, false, null, false];
        yield 'the undo itself' => ['change_revert', Capability::PRODUCTS_UPDATE, false, null, false];
        yield 'declared not undoable' => ['newsletter_send', Capability::CMS_UPDATE, false, false, false];
        yield 'declared undoable' => ['order_note', Capability::ORDERS_UPDATE, false, true, true];
    }

    #[DataProvider('provideTools')]
    public function testRecords_Tool_FollowsTheRule(string $name, RightInterface $right, bool $readOnly, ?bool $undoable, bool $expected): void
    {
        $tool = new ToolDefinition($name, $name, $name, [], [], $right, static fn (): array => [], readOnly: $readOnly, undoable: $undoable);

        self::assertSame($expected, UndoPolicy::records($tool));
    }
}
