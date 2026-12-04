<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Dto\ProductChanges;
use Mintfull\MintyMcpServer\Service\ProductService;
use PHPUnit\Framework\TestCase;

final class ProductFieldsToUpdateTest extends TestCase
{
    public function testFieldsToUpdate_PriceOnly_WritesThePriceAndNothingElse(): void
    {
        $changes = new ProductChanges(['price' => 99.0], [], null, null, null, null, null);

        self::assertSame(['price' => true], ProductService::fieldsToUpdate($changes, false));
    }

    public function testFieldsToUpdate_TextsInOneLanguage_WriteOnlyThatLanguage(): void
    {
        $changes = new ProductChanges(['reference' => 'REF-1'], ['name' => [2 => 'Chaise'], 'description' => [2 => '<p>Bois</p>']], [4, 5], 4, null, null, 10);

        self::assertSame(
            ['reference' => true, 'id_category_default' => true, 'name' => [2 => true], 'description' => [2 => true]],
            ProductService::fieldsToUpdate($changes, false)
        );
    }

    public function testFieldsToUpdate_SwitchToVirtual_WritesTheTypeAndTheFoldedEcotax(): void
    {
        $changes = new ProductChanges([], [], null, null, null, null, null, 'virtual');

        self::assertSame(['product_type' => true, 'is_virtual' => true, 'cache_is_pack' => true], ProductService::fieldsToUpdate($changes, false));
        self::assertSame(
            ['product_type' => true, 'is_virtual' => true, 'cache_is_pack' => true, 'price' => true, 'ecotax' => true],
            ProductService::fieldsToUpdate($changes, true)
        );
    }

    public function testFieldsToUpdate_QuantityOrCategoriesOnly_WriteNoProductColumn(): void
    {
        $changes = new ProductChanges([], [], [3], null, null, null, 5);

        self::assertSame([], ProductService::fieldsToUpdate($changes, false));
    }
}
