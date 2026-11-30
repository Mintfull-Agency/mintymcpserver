<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ShopAdmin;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\ShopAdmin\MenuItems;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MenuItemsTest extends TestCase
{
    /**
     * @param array{type: string|null, id: int} $expected
     */
    #[DataProvider('codes')]
    public function testParse_StoredCode_GivesTypeAndId(string $code, array $expected): void
    {
        self::assertSame($expected, MenuItems::parse($code));
    }

    /**
     * @return array<string, array{string, array{type: string|null, id: int}}>
     */
    public static function codes(): array
    {
        return [
            'category' => ['CAT3', ['type' => 'category', 'id' => 3]],
            'cms category before cms page' => ['CMS_CAT12', ['type' => 'cms_category', 'id' => 12]],
            'cms page' => ['CMS4', ['type' => 'cms_page', 'id' => 4]],
            'all brands' => ['ALLMAN0', ['type' => 'all_brands', 'id' => 0]],
            'custom link' => ['LNK7', ['type' => 'link', 'id' => 7]],
            'unknown prefix' => ['FOO1', ['type' => null, 'id' => 1]],
            'garbage' => ['cat3', ['type' => null, 'id' => 0]],
        ];
    }

    public function testSplit_StoredList_DropsEmptyCodes(): void
    {
        self::assertSame(['CAT3', 'LNK1'], MenuItems::split('CAT3,, LNK1,'));
        self::assertSame([], MenuItems::split(''));
    }

    public function testCode_TypeWithoutObject_EndsWithZero(): void
    {
        self::assertSame('ALLSUP0', MenuItems::code('all_suppliers', 5));
        self::assertSame('SUP5', MenuItems::code('supplier', 5));
    }

    public function testInsert_Position_PutsTheCodeAtItsPlace(): void
    {
        self::assertSame(['CAT3', 'CMS4', 'CAT6'], MenuItems::insert(['CAT3', 'CAT6'], 'CMS4', 2));
        self::assertSame(['CAT3', 'CAT6', 'CMS4'], MenuItems::insert(['CAT3', 'CAT6'], 'CMS4', null));
        self::assertSame(['CMS4'], MenuItems::insert([], 'CMS4', 1));
    }

    public function testInsert_PositionBeyondTheEnd_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);

        MenuItems::insert(['CAT3'], 'CMS4', 3);
    }
}
