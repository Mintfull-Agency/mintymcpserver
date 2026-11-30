<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Security;

use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ExtensionRight;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use PHPUnit\Framework\TestCase;

final class RightCatalogTest extends TestCase
{
    protected function tearDown(): void
    {
        RightCatalog::useShared(null);
    }

    public function testAll_WithExtensions_ListsBuiltInRightsFirst(): void
    {
        $catalog = new RightCatalog();
        $catalog->register(self::right('mymodule.reports.read'), 'mymodule');

        $all = $catalog->all();

        self::assertSame(Capability::cases(), array_slice($all, 0, count(Capability::cases())));
        self::assertSame('mymodule.reports.read', end($all)->id());
        self::assertCount(1, $catalog->extensions());
    }

    public function testRegister_BuiltInIdentifier_IsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('built in');

        // A module named "products" trying to take over a built-in right.
        (new RightCatalog())->register(self::right('products.read'), 'products');
    }

    public function testRegister_RightOfAnotherModule_IsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must start with "intruder."');

        (new RightCatalog())->register(self::right('mymodule.reports.read'), 'intruder');
    }

    public function testRegister_SameRightTwice_IsRefused(): void
    {
        $catalog = new RightCatalog();
        $catalog->register(self::right('mymodule.reports.read'), 'mymodule');

        $this->expectException(\InvalidArgumentException::class);
        $catalog->register(self::right('mymodule.reports.read'), 'mymodule');
    }

    public function testRegister_ModuleNameInUpperCase_IsComparedInLowerCase(): void
    {
        $catalog = new RightCatalog();
        $catalog->register(self::right('mymodule.reports.read'), 'MyModule');

        self::assertNotNull($catalog->get('mymodule.reports.read'));
    }

    public function testRegister_AfterFreeze_IsRefused(): void
    {
        $catalog = new RightCatalog();
        $catalog->freeze();

        $this->expectException(\LogicException::class);
        $catalog->register(self::right('mymodule.reports.read'), 'mymodule');
    }

    public function testRegister_TooManyRightsForOneModule_IsRefused(): void
    {
        $catalog = new RightCatalog();
        for ($i = 0; $i < RightCatalog::MAX_RIGHTS_PER_MODULE; ++$i) {
            $catalog->register(self::right('mymodule.right' . $i), 'mymodule');
        }

        $this->expectException(\InvalidArgumentException::class);
        $catalog->register(self::right('mymodule.one_more'), 'mymodule');
    }

    public function testFromValues_UnknownAndDuplicateValues_KeepsKnownRightsOnce(): void
    {
        $catalog = new RightCatalog();
        $catalog->register(self::right('mymodule.reports.read'), 'mymodule');

        $rights = $catalog->fromValues(['products.read', 'uninstalled.module.right', 'mymodule.reports.read', 'products.read', 42, null]);

        self::assertSame(['products.read', 'mymodule.reports.read'], RightCatalog::ids($rights));
        self::assertSame(Capability::PRODUCTS_READ, $rights[0]);
    }

    public function testGet_BuiltInAndExtension_ReturnsTheRight(): void
    {
        $catalog = new RightCatalog();
        $right = self::right('mymodule.reports.read');
        $catalog->register($right, 'mymodule');

        self::assertSame(Capability::ORDERS_READ, $catalog->get('orders.read'));
        self::assertSame($right, $catalog->get('mymodule.reports.read'));
        self::assertNull($catalog->get('mymodule.unknown'));
        self::assertTrue($catalog->has(new ExtensionRight('mymodule.reports.read', 'AdminOrders', 'read', 'Another instance')));
    }

    public function testPresets_Full_HoldsEveryRightButReadStaysBuiltIn(): void
    {
        $catalog = new RightCatalog();
        $catalog->register(self::right('mymodule.reports.read'), 'mymodule');

        $presets = $catalog->presets();

        self::assertContains('mymodule.reports.read', RightCatalog::ids($presets['full']));
        self::assertSame(Capability::defaults(), $presets['read']);
        self::assertNotContains('mymodule.reports.read', RightCatalog::ids($presets['catalog']));
    }

    public function testGroupLabel_ExtensionGroup_ReturnsItsHeading(): void
    {
        $catalog = new RightCatalog();
        $catalog->register(new ExtensionRight('mymodule.a', 'AdminMyModule', 'read', 'A', 'My reports'), 'mymodule');

        self::assertSame('My reports', $catalog->groupLabel('module:mymodule'));
        self::assertNull($catalog->groupLabel('products'));
    }

    public function testIntersectAndContains_CompareByIdentifier(): void
    {
        $mine = self::right('mymodule.reports.read');
        $copy = self::right('mymodule.reports.read');

        self::assertSame([$mine], RightCatalog::intersect([$mine, Capability::STATS_READ], [$copy]));
        self::assertTrue(RightCatalog::contains([$copy, Capability::STATS_READ], $mine));
        self::assertSame([Capability::STATS_READ], RightCatalog::onlyBuiltIn([$mine, Capability::STATS_READ]));
        self::assertSame([$mine], RightCatalog::onlyExtensions([$mine, Capability::STATS_READ]));
    }

    public function testShared_OutsidePrestaShop_HoldsBuiltInRightsOnlyAndIsFrozen(): void
    {
        RightCatalog::useShared(null);
        $catalog = RightCatalog::shared();

        self::assertSame(Capability::cases(), $catalog->all());
        self::assertSame($catalog, RightCatalog::shared());

        $this->expectException(\LogicException::class);
        $catalog->register(self::right('late.right'), 'late');
    }

    public function testResolve_UsesTheSharedCatalog(): void
    {
        $catalog = new RightCatalog();
        $catalog->register(self::right('mymodule.reports.read'), 'mymodule');
        RightCatalog::useShared($catalog);

        self::assertSame(['mymodule.reports.read', 'stats.read'], RightCatalog::ids(RightCatalog::resolve(['mymodule.reports.read', 'stats.read', 'gone.right'])));
    }

    private static function right(string $id): ExtensionRight
    {
        return new ExtensionRight($id, 'AdminMyModuleReports', 'read', 'Read the reports');
    }
}
