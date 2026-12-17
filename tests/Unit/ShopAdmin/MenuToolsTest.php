<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ShopAdmin;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\ModuleGuard\GuardedToolProvider;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\ShopAdmin\MenuRepository;
use Mintfull\MintyMcpServer\ShopAdmin\MenuWriter;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\MenuTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class MenuToolsTest extends ShopAdminTestCase
{
    private MenuRepository&MockObject $menu;
    private MenuWriter&MockObject $writer;

    protected function setUp(): void
    {
        $this->menu = $this->createMock(MenuRepository::class);
        $this->writer = $this->createMock(MenuWriter::class);
    }

    protected function provider(): ToolProviderInterface
    {
        $languages = $this->createPartialMock(LanguageResolver::class, ['languages']);
        $languages->method('languages')->willReturn([
            ['id_lang' => 1, 'iso_code' => 'fr', 'name' => 'Français'],
            ['id_lang' => 2, 'iso_code' => 'en', 'name' => 'English'],
        ]);

        return new MenuTools($this->menu, $this->writer, $languages, $this->createStub(ModuleLogger::class));
    }

    /**
     * @param array{0: Capability, 1: bool, 2: bool, 3: bool} $expected
     */
    #[DataProvider('expectedTools')]
    public function testGetTools_EachTool_HasItsCapabilityAndAnnotations(string $name, array $expected): void
    {
        $this->assertAnnotations($name, $expected);
    }

    /**
     * @return array<string, array{string, array{Capability, bool, bool, bool}}>
     */
    public static function expectedTools(): array
    {
        return [
            'menu_list' => ['menu_list', [Capability::MENU_READ, true, false, true]],
            'menu_add_item' => ['menu_add_item', [Capability::MENU_UPDATE, false, false, false]],
            'menu_update_link' => ['menu_update_link', [Capability::MENU_UPDATE, false, false, true]],
        ];
    }

    public function testAddItem_Schema_DeclaresTheDryRunDefaultTheToolApplies(): void
    {
        // The module guard reads this default to treat an omitted dry_run as a preview.
        self::assertTrue($this->tool('menu_add_item')->properties['dry_run']['default']);
        self::assertFalse(GuardedToolProvider::writes($this->tool('menu_add_item'), new Args([])));
        self::assertTrue(GuardedToolProvider::writes($this->tool('menu_add_item'), new Args(['dry_run' => false])));
        self::assertTrue(GuardedToolProvider::writes($this->tool('menu_update_link'), new Args([])));
    }

    public function testListMenu_ModuleNotRunning_SaysSoWithoutError(): void
    {
        $this->menu->method('isAvailable')->willReturn(false);

        $result = $this->call('menu_list');

        self::assertFalse($result['available']);
        self::assertSame([], $result['entries']);
    }

    public function testListMenu_Items_AreLabelledInOrderAndGoneOnesSkipped(): void
    {
        $this->menu->method('isAvailable')->willReturn(true);
        $this->menu->method('itemCodes')->willReturn(['CAT3', 'LNK5', 'ALLMAN0', 'CMS9']);
        $this->menu->method('customLinks')->willReturn([5 => self::link(5, 1)]);
        $this->menu->method('names')->willReturnCallback(static fn (string $type): array => 'category' === $type ? [3 => 'Shoes'] : []);

        $result = $this->call('menu_list');

        self::assertSame(['Shoes', 'Blog', 'All brands'], array_column($result['entries'], 'label'));
        self::assertSame([1, 2, 3], array_column($result['entries'], 'position'));
        self::assertSame(['CMS9'], $result['skipped']);
        self::assertTrue($result['custom_links'][0]['in_menu']);
        self::assertSame('https://blog.example.com', $result['custom_links'][0]['url']);
    }

    public function testAddItem_ModuleNotRunning_IsRefused(): void
    {
        $this->menu->method('isAvailable')->willReturn(false);

        $this->expectException(ConflictException::class);

        $this->call('menu_add_item', ['type' => 'category', 'id' => 3]);
    }

    public function testAddItem_DefaultDryRun_WritesNothing(): void
    {
        $this->available(['CAT3']);
        $this->menu->method('exists')->willReturn(true);
        $this->writer->expects(self::never())->method('saveItems');

        $result = $this->call('menu_add_item', ['type' => 'cms_page', 'id' => 4, 'position' => 1]);

        self::assertTrue($result['dry_run']);
        self::assertSame(1, $result['position']);
    }

    public function testAddItem_AlreadyInMenu_IsAConflict(): void
    {
        $this->available(['CAT3']);
        $this->menu->method('exists')->willReturn(true);

        $this->expectException(ConflictException::class);

        $this->call('menu_add_item', ['type' => 'category', 'id' => 3, 'dry_run' => false]);
    }

    public function testAddItem_ObjectNotOnShop_IsNotFound(): void
    {
        $this->available([]);
        $this->menu->method('exists')->willReturn(false);

        $this->expectException(NotFoundException::class);

        $this->call('menu_add_item', ['type' => 'category', 'id' => 99]);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidAdditions')]
    public function testAddItem_InvalidArguments_AreRefusedBeforeAnyWrite(array $arguments): void
    {
        $this->available(['CAT3']);
        $this->menu->method('exists')->willReturn(true);
        $this->writer->expects(self::never())->method('addLink');
        $this->writer->expects(self::never())->method('saveItems');

        $this->expectException(InvalidArgumentsException::class);

        $this->call('menu_add_item', $arguments + ['dry_run' => false]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidAdditions(): array
    {
        return [
            'script url' => [['type' => 'link', 'label' => 'Promo', 'url' => 'javascript:alert(1)']],
            'encoded script url' => [['type' => 'link', 'label' => 'Promo', 'url' => 'java&#09;script:alert(1)']],
            'other scheme' => [['type' => 'link', 'label' => 'Promo', 'url' => 'ftp://files.example.com']],
            'label with tags' => [['type' => 'link', 'label' => '<b>Promo</b>', 'url' => '/promo']],
            'missing url' => [['type' => 'link', 'label' => 'Promo']],
            'no default language' => [['type' => 'link', 'label' => ['en' => 'Sale'], 'url' => ['en' => '/sale']]],
            'texts with an existing object' => [['type' => 'category', 'id' => 4, 'label' => 'Shoes']],
            'missing id' => [['type' => 'brand']],
            'position out of range' => [['type' => 'category', 'id' => 4, 'position' => 5]],
        ];
    }

    public function testAddItem_NewCustomLink_FillsEveryLanguageAndInsertsItAtItsPlace(): void
    {
        $this->available(['CAT3', 'CAT6']);
        $this->menu->method('names')->willReturn([3 => 'Shoes', 6 => 'Bags']);
        $this->writer->expects(self::once())->method('addLink')
            ->with(1, true, [1 => ['label' => 'Soldes', 'url' => '/promo'], 2 => ['label' => 'Sale', 'url' => '/promo']])
            ->willReturn(12);
        $this->writer->expects(self::once())->method('saveItems')->with(1, ['CAT3', 'LNK12', 'CAT6']);
        $this->writer->expects(self::once())->method('clearMenuCache');

        $result = $this->call('menu_add_item', [
            'type' => 'link',
            'label' => ['fr' => 'Soldes', 'en' => 'Sale'],
            'url' => '/promo',
            'new_window' => true,
            'position' => 2,
            'dry_run' => false,
        ]);

        self::assertTrue($result['added']);
        self::assertSame(12, $result['id']);
    }

    public function testAddItem_PositionWithSkippedItems_CountsOnlyTheItemsMenuListShows(): void
    {
        // CAT1 is gone from the shop: menu_list shows CAT3 at position 1 and CAT6 at position 2.
        $this->available(['CAT1', 'CAT3', 'CAT6']);
        $this->menu->method('names')->willReturn([3 => 'Shoes', 6 => 'Bags']);
        $this->menu->method('exists')->willReturn(true);
        $this->writer->expects(self::once())->method('saveItems')->with(1, ['CAT1', 'CAT3', 'CMS4', 'CAT6']);

        $result = $this->call('menu_add_item', ['type' => 'cms_page', 'id' => 4, 'position' => 2, 'dry_run' => false]);

        self::assertSame(2, $result['position']);
        self::assertSame(['Shoes', 'Bags'], array_column($result['entries'], 'label'));
    }

    public function testAddItem_PositionBeyondVisibleItems_IsRefused(): void
    {
        $this->available(['CAT1', 'CAT3']);
        $this->menu->method('names')->willReturn([3 => 'Shoes']);
        $this->menu->method('exists')->willReturn(true);
        $this->writer->expects(self::never())->method('saveItems');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('between 1 and 2');

        $this->call('menu_add_item', ['type' => 'cms_page', 'id' => 4, 'position' => 3, 'dry_run' => false]);
    }

    public function testAddItem_NewLinkButMenuNotSaved_SaysWhichLinkWasCreated(): void
    {
        $this->available([]);
        $this->writer->method('addLink')->willReturn(12);
        $this->writer->method('saveItems')->willThrowException(new \RuntimeException('The menu items could not be saved.'));

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('custom link 12 was created');

        $this->call('menu_add_item', ['type' => 'link', 'label' => 'Promo', 'url' => '/promo', 'dry_run' => false]);
    }

    public function testUpdateLink_SharedByAllShops_IsAConflict(): void
    {
        $this->available([]);
        $this->menu->method('customLinks')->willReturn([5 => self::link(5, 0)]);
        $this->writer->expects(self::never())->method('updateLink');

        $this->expectException(ConflictException::class);

        $this->call('menu_update_link', ['link_id' => 5, 'label' => 'News']);
    }

    public function testUpdateLink_UnknownLink_IsNotFound(): void
    {
        $this->available([]);
        $this->menu->method('customLinks')->willReturn([]);

        $this->expectException(NotFoundException::class);

        $this->call('menu_update_link', ['link_id' => 8, 'new_window' => true]);
    }

    public function testUpdateLink_NothingGiven_IsRefused(): void
    {
        $this->available([]);

        $this->expectException(InvalidArgumentsException::class);

        $this->call('menu_update_link', ['link_id' => 5]);
    }

    public function testUpdateLink_LabelInAnUntranslatedLanguage_AddsItWithTheDefaultUrl(): void
    {
        $this->available(['LNK5']);
        $this->menu->method('customLinks')->willReturn([5 => self::link(5, 1)]);
        $this->writer->expects(self::once())->method('updateLink')
            ->with(5, 1, null, [2 => ['label' => 'Blog EN', 'url' => 'https://blog.example.com']], [1]);

        $result = $this->call('menu_update_link', ['link_id' => 5, 'label' => 'Blog EN', 'language' => 'en']);

        self::assertTrue($result['changed']);
        self::assertSame(['label', 'url'], array_column($result['changes'], 'field'));
        self::assertSame('en', $result['changes'][0]['language']);
    }

    public function testUpdateLink_SameValues_ChangesNothing(): void
    {
        $this->available([]);
        $this->menu->method('customLinks')->willReturn([5 => self::link(5, 1)]);
        $this->writer->expects(self::never())->method('updateLink');

        $result = $this->call('menu_update_link', ['link_id' => 5, 'label' => 'Blog', 'new_window' => false]);

        self::assertFalse($result['changed']);
    }

    /**
     * @param list<string> $codes
     */
    private function available(array $codes): void
    {
        $this->menu->method('isAvailable')->willReturn(true);
        $this->menu->method('itemCodes')->willReturn($codes);
    }

    /**
     * @return array{id: int, id_shop: int, new_window: bool, texts: array<int, array{label: string, url: string}>}
     */
    private static function link(int $id, int $idShop): array
    {
        return ['id' => $id, 'id_shop' => $idShop, 'new_window' => false, 'texts' => [1 => ['label' => 'Blog', 'url' => 'https://blog.example.com']]];
    }
}
