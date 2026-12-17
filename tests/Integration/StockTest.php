<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration;

final class StockTest extends IntegrationTestCase
{
    private const MOVEMENTS_OF_PRODUCT_8 = 'ps_stock_mvt WHERE id_stock IN (SELECT id_stock_available FROM ps_stock_available WHERE id_product = 8)';

    public function testStockSetQuantity_QuantityThenDelta_UpdatesTheStockAndRecordsTwoMovements(): void
    {
        $movements = self::countRows(self::MOVEMENTS_OF_PRODUCT_8);
        $before = self::stock(8);
        self::tool('stock_set_quantity', ['product_id' => 8, 'quantity' => $before + 40]); // dry_run by default
        self::assertSame($before, self::stock(8), 'stock after a dry run');

        // A new quantity always different from the current one, so that it makes a movement on a kept shop too.
        $target = $before + 7;
        self::tool('stock_set_quantity', ['product_id' => 8, 'quantity' => $target, 'dry_run' => false]);
        self::tool('stock_set_quantity', ['product_id' => 8, 'delta' => -3, 'dry_run' => false]);
        self::assertSame($target - 3, self::stock(8), 'available quantity');

        $got = self::tool('stock_get', ['product_id' => 8]);
        $row = self::one('SELECT physical_quantity, reserved_quantity FROM ps_stock_available WHERE id_product = 8 AND id_product_attribute = 0 AND id_shop = 1');
        self::assertSame(
            [$target - 3, (int) $row['physical_quantity'], (int) $row['reserved_quantity']],
            [$got['quantity'], $got['physical_quantity'], $got['reserved_quantity']],
            'stock_get against the database'
        );
        self::assertSame($target - 3 + $got['reserved_quantity'], $got['physical_quantity'], 'physical = available + reserved');

        self::assertSame($movements + 2, self::countRows(self::MOVEMENTS_OF_PRODUCT_8), 'two stock movements recorded');
        $rows = self::rows('SELECT physical_quantity, sign, id_employee FROM ' . self::MOVEMENTS_OF_PRODUCT_8 . ' ORDER BY id_stock_mvt DESC LIMIT 2');
        self::assertSame(['3', '-1', '1'], [$rows[0]['physical_quantity'], $rows[0]['sign'], $rows[0]['id_employee']], 'movement of the delta');
        self::assertSame(['7', '1'], [$rows[1]['physical_quantity'], $rows[1]['sign']], 'movement of the new quantity');
    }
}
