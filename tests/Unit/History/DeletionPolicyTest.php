<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\DeletionPolicy;
use Mintfull\MintyMcpServer\History\DeletionSnapshot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeletionPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideClasses(): iterable
    {
        foreach (['Manufacturer', 'Supplier', 'Address', 'CartRule', 'CMS', 'CMSCategory', 'Meta'] as $class) {
            yield $class . ' (light)' => [$class, true];
        }
        // Their core delete() removes data by SQL before the hook, or takes other data with it.
        foreach (['Product', 'Combination', 'Category', 'Customer', 'FeatureValue', 'Feature', 'ProductAttribute', 'AttributeGroup', 'SpecificPriceRule', 'SpecificPrice', 'Image'] as $class) {
            yield $class . ' (heavy)' => [$class, false];
        }
        yield 'a module subclass is not checked' => ['MyModuleManufacturer', false];
    }

    #[DataProvider('provideClasses')]
    public function testIsRestorable_Class_FollowsTheAllowList(string $class, bool $expected): void
    {
        self::assertSame($expected, DeletionPolicy::isRestorable($class));
    }

    public function testParentsLosingChildren_CategoryDeletedWithItsPage_IsNamed(): void
    {
        $parents = DeletionPolicy::parentsLosingChildren([
            ['class' => 'CMS', 'id' => 4, 'state' => ['fields' => ['id_cms_category' => '9'], 'lang' => []]],
            ['class' => 'CMSCategory', 'id' => 9, 'state' => ['fields' => ['id_parent' => '1'], 'lang' => []]],
        ]);

        self::assertSame(['CMSCategory:9'], $parents);
    }

    public function testParentsLosingChildren_EmptyCategoryAndUnrelatedPage_IsNone(): void
    {
        self::assertSame([], DeletionPolicy::parentsLosingChildren([
            ['class' => 'CMS', 'id' => 4, 'state' => ['fields' => ['id_cms_category' => '2'], 'lang' => []]],
            ['class' => 'CMSCategory', 'id' => 9, 'state' => ['fields' => ['id_parent' => '1'], 'lang' => []]],
        ]));
    }

    public function testWithStateBefore_OtherShops_KeepTheirOwnShopValuesAndTexts(): void
    {
        $snapshot = [
            'shops' => [1, 2],
            'lang_per_shop' => true,
            'states' => [
                1 => ['fields' => ['position' => '3', 'active' => '0'], 'lang' => ['name' => [1 => 'Renamed']]],
                2 => ['fields' => ['position' => '3', 'active' => '0'], 'lang' => ['name' => [1 => 'Shop 2 name']]],
            ],
        ];
        $before = ['fields' => ['position' => '1', 'active' => '1'], 'lang' => ['name' => [1 => 'Original']]];

        $states = DeletionSnapshot::states(DeletionSnapshot::withStateBefore($snapshot, 1, $before, ['position' => [], 'active' => ['shop' => true]]));

        self::assertSame($before, $states[1]);
        // Shared column: back to its value before the call; shop column and texts per shop: untouched.
        self::assertSame(['position' => '1', 'active' => '0'], $states[2]['fields']);
        self::assertSame('Shop 2 name', $states[2]['lang']['name'][1]);
    }

    public function testBaseShop_ChangeOnAShopTheObjectWasNotOn_TakesTheFirstOne(): void
    {
        $snapshot = ['states' => [2 => ['fields' => [], 'lang' => []], 3 => ['fields' => [], 'lang' => []]]];

        self::assertSame(2, DeletionSnapshot::baseShop($snapshot, 1));
        self::assertSame(3, DeletionSnapshot::baseShop($snapshot, 3));
    }
}
