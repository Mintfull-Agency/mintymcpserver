<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\ProductFieldsToUpdate;
use Mintfull\MintyMcpServer\Dto\ProductChanges;
use PHPUnit\Framework\TestCase;

final class ProductFieldsToUpdateTest extends TestCase
{
    public function testOf_PriceOnly_WritesThePriceAndTheUpdateDate(): void
    {
        $changes = new ProductChanges(['price' => 99.0], [], null, null, null, null, null);

        self::assertSame(['price' => true, 'date_upd' => true], ProductFieldsToUpdate::of($changes, false));
    }

    public function testOf_TextsInOneLanguage_WriteOnlyThatLanguage(): void
    {
        $changes = new ProductChanges(['reference' => 'REF-1'], ['name' => [2 => 'Chaise'], 'description' => [2 => '<p>Bois</p>']], [4, 5], 4, null, null, 10);

        self::assertSame(
            ['reference' => true, 'id_category_default' => true, 'name' => [2 => true], 'description' => [2 => true], 'date_upd' => true],
            ProductFieldsToUpdate::of($changes, false)
        );
    }

    public function testOf_SwitchToVirtual_WritesTheTypeAndTheFoldedEcotax(): void
    {
        $changes = new ProductChanges([], [], null, null, null, null, null, 'virtual');

        self::assertSame(
            ['product_type' => true, 'is_virtual' => true, 'cache_is_pack' => true, 'date_upd' => true],
            ProductFieldsToUpdate::of($changes, false)
        );
        self::assertSame(
            ['product_type' => true, 'is_virtual' => true, 'cache_is_pack' => true, 'price' => true, 'ecotax' => true, 'date_upd' => true],
            ProductFieldsToUpdate::of($changes, true)
        );
    }

    public function testOf_QuantityOrCategoriesOnly_StillBumpsTheUpdateDate(): void
    {
        // ObjectModel::update() skips date_upd when no field is written: feeds and ERP syncs
        // would miss a change of categories, tags, accessories or quantity.
        $changes = new ProductChanges([], [], [3], null, null, null, 5);

        self::assertSame(['date_upd' => true], ProductFieldsToUpdate::of($changes, false));
    }
}
