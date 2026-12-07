<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\SupplierReferences;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SupplierReferencesTest extends TestCase
{
    public function testGroup_ProductAndCombinationRows_GroupsBySupplierWithDefaultFirst(): void
    {
        $result = SupplierReferences::group([
            ['id_supplier' => 3, 'name' => 'Other', 'id_product_attribute' => 0, 'product_supplier_reference' => 'OT-1'],
            ['id_supplier' => 7, 'name' => 'Main', 'id_product_attribute' => 0, 'product_supplier_reference' => ' MA-1 '],
            ['id_supplier' => 7, 'name' => 'Main', 'id_product_attribute' => 12, 'product_supplier_reference' => 'MA-1-RED'],
            ['id_supplier' => 7, 'name' => 'Main', 'id_product_attribute' => 13, 'product_supplier_reference' => ''],
        ], 7);

        self::assertSame([
            [
                'id_supplier' => 7,
                'name' => 'Main',
                'default' => true,
                'reference' => 'MA-1',
                'combinations' => [['id_product_attribute' => 12, 'reference' => 'MA-1-RED']],
            ],
            ['id_supplier' => 3, 'name' => 'Other', 'default' => false, 'reference' => 'OT-1', 'combinations' => []],
        ], $result);
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    #[DataProvider('noSupplierProvider')]
    public function testGroup_NoUsableRow_ReturnsEmptyList(array $rows): void
    {
        self::assertSame([], SupplierReferences::group($rows, 0));
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>}>
     */
    public static function noSupplierProvider(): iterable
    {
        yield 'no row' => [[]];
        yield 'supplier id 0' => [[['id_supplier' => 0, 'name' => '', 'id_product_attribute' => 0, 'product_supplier_reference' => 'X']]];
    }

    public function testGroup_OnlyCombinationRows_KeepsProductReferenceEmpty(): void
    {
        $result = SupplierReferences::group([
            ['id_supplier' => 4, 'name' => 'Combo', 'id_product_attribute' => 9, 'product_supplier_reference' => 'C-9'],
        ], 0);

        self::assertSame('', $result[0]['reference']);
        self::assertFalse($result[0]['default']);
        self::assertSame([['id_product_attribute' => 9, 'reference' => 'C-9']], $result[0]['combinations']);
    }

    public function testLimited_MoreRowsThanTheLimit_KeepsTheFirstRowsAndFlagsTruncation(): void
    {
        $rows = [
            ['id_supplier' => 7, 'name' => 'Main', 'id_product_attribute' => 0, 'product_supplier_reference' => 'MA-1'],
            ['id_supplier' => 7, 'name' => 'Main', 'id_product_attribute' => 12, 'product_supplier_reference' => 'MA-1-RED'],
            ['id_supplier' => 3, 'name' => 'Other', 'id_product_attribute' => 0, 'product_supplier_reference' => 'OT-1'],
        ];

        $result = SupplierReferences::limited($rows, 7, 2);

        self::assertTrue($result['truncated']);
        self::assertCount(1, $result['suppliers']);
        self::assertSame(7, $result['suppliers'][0]['id_supplier']);
        self::assertSame([['id_product_attribute' => 12, 'reference' => 'MA-1-RED']], $result['suppliers'][0]['combinations']);
    }

    public function testLimited_RowsWithinTheLimit_IsNotTruncated(): void
    {
        $rows = [
            ['id_supplier' => 7, 'name' => 'Main', 'id_product_attribute' => 0, 'product_supplier_reference' => 'MA-1'],
            ['id_supplier' => 3, 'name' => 'Other', 'id_product_attribute' => 0, 'product_supplier_reference' => 'OT-1'],
        ];

        $result = SupplierReferences::limited($rows, 7, 2);

        self::assertFalse($result['truncated']);
        self::assertCount(2, $result['suppliers']);
    }
}
