<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure;

use Mintfull\MintyMcpServer\CatalogStructure\ShopScope;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;

final class ShopScopeTest extends CatalogStructureTestCase
{
    public function testGuardShared_ObjectOfThisShopOnly_HasNoOtherShop(): void
    {
        self::assertSame([], $this->scope()->guardShared('supplier', 3, $this->context(), false, 'supplier', 'changing it'));
    }

    public function testGuardShared_SharedObjectWithAllShops_ReturnsTheOtherShops(): void
    {
        $this->shops['supplier:3'] = [1, 2];

        self::assertSame([2], $this->scope()->guardShared('supplier', 3, $this->context(), true, 'supplier', 'changing it'));
    }

    public function testGuardShared_SharedObjectWithoutAllShops_IsAConflict(): void
    {
        $this->shops['supplier:3'] = [1, 2];

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('The supplier #3 is also on Outlet (2): deleting it changes it there too.');

        $this->scope()->guardShared('supplier', 3, $this->context(), false, 'supplier', 'deleting it');
    }

    public function testGuardShared_ShopTheEmployeeCannotManage_IsForbiddenEvenWithAllShops(): void
    {
        \Shop::$multistore = true;
        $this->shops['supplier:3'] = [1, 2];

        $this->expectException(ForbiddenException::class);

        $this->scope()->guardShared('supplier', 3, $this->context(), true, 'supplier', 'changing it');
    }

    public function testGuardShared_SuperAdmin_ManagesEveryShop(): void
    {
        \Shop::$multistore = true;
        $this->shops['supplier:3'] = [1, 2];

        self::assertSame([2], $this->scope()->guardShared('supplier', 3, $this->context(true), true, 'supplier', 'changing it'));
    }

    public function testCreationShops_ThisShopOrEveryShop(): void
    {
        self::assertSame([1], $this->scope()->creationShops($this->context(), false, 'brand'));
        self::assertSame([1, 2], $this->scope()->creationShops($this->context(), true, 'brand'));
    }

    public function testAssertOnShop_ObjectOfAnotherShop_IsNotFoundWithTheHint(): void
    {
        $this->shops['manufacturer:4'] = [2];

        try {
            $this->scope()->assertOnShop('manufacturer', 4, $this->context(), 'brand', 'Find the brand with manufacturers_list.');
            self::fail('Expected a refusal');
        } catch (NotFoundException $e) {
            self::assertSame('No brand #4 on this shop.', $e->getMessage());
            self::assertSame('Find the brand with manufacturers_list.', $e->hint());
        }
    }

    public function testGuardShared_ProductsOfAnotherShopUseIt_IsAConflictNamingThem(): void
    {
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('The attribute value #25 is used by products of Outlet (2): deleting it changes it there too.');

        $this->scope()->guardShared('attribute', 25, $this->context(), false, 'attribute value', 'deleting it', [1, 2]);
    }

    public function testGuardShared_VouchersOfAnotherShop_AreNamedAsVouchers(): void
    {
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('The brand #4 is used by vouchers of Outlet (2): deleting it changes it there too.');

        $this->scope()->guardShared('manufacturer', 4, $this->context(), false, 'brand', 'deleting it', [1, 2], 'vouchers');
    }

    public function testCartRuleShops_SeveralVouchers_AreMergedOnce(): void
    {
        self::assertSame([2, 1, 3], ShopScope::cartRuleShops([
            ['id_cart_rule' => 1, 'name' => 'A', 'shops' => [2]],
            ['id_cart_rule' => 2, 'name' => 'B', 'shops' => [1, 2, 3]],
        ]));
        self::assertSame([], ShopScope::cartRuleShops([]));
    }

    public function testGuardShared_ProductsOfAShopTheEmployeeCannotManage_IsForbiddenEvenWithAllShops(): void
    {
        \Shop::$multistore = true;

        $this->expectException(ForbiddenException::class);

        $this->scope()->guardShared('attribute', 25, $this->context(), true, 'attribute value', 'deleting it', [2]);
    }

    public function testGuardShared_ProductShopsWithAllShops_AreReturnedOnceAfterTheObjectShops(): void
    {
        $this->shops['feature:6'] = [1, 2];

        self::assertSame([2], $this->scope()->guardShared('feature', 6, $this->context(), true, 'feature', 'deleting it', [2, 1, 2]));
    }
}
