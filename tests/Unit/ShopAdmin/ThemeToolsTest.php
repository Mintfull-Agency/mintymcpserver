<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ShopAdmin;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\ShopAdmin\ThemeReader;
use Mintfull\MintyMcpServer\ShopAdmin\ThemeWriter;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\ThemeTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class ThemeToolsTest extends ShopAdminTestCase
{
    private ThemeReader&MockObject $reader;
    private ThemeWriter&MockObject $writer;

    protected function setUp(): void
    {
        $this->reader = $this->createMock(ThemeReader::class);
        $this->writer = $this->createMock(ThemeWriter::class);
        $this->reader->method('read')->willReturn([
            'name' => 'child_classic',
            'display_name' => 'Child of Classic',
            'version' => '1.0.0',
            'author' => 'Mintfull',
            'parent' => 'classic',
            'default_layout' => 'layout-full-width',
            'available_layouts' => [
                'layout-full-width' => ['name' => 'Full Width', 'description' => ''],
                'layout-left-column' => ['name' => 'Two Columns, small left column', 'description' => ''],
            ],
            'page_layouts' => ['category' => 'layout-left-column'],
        ]);
        $this->reader->method('pages')->willReturn([
            ['page' => 'category', 'title' => 'Category', 'description' => ''],
            ['page' => 'product', 'title' => '', 'description' => ''],
        ]);
        $this->reader->method('installedThemes')->willReturn(['classic', 'child_classic', 'hummingbird']);
    }

    protected function provider(): ToolProviderInterface
    {
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('resolveIdLang')->willReturn(1);
        $languages->method('isoCode')->willReturn('fr');

        return new ThemeTools($this->reader, $this->writer, $languages, $this->createStub(ModuleLogger::class));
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
            'theme_get' => ['theme_get', [Capability::THEME_READ, true, false, true]],
            'theme_set_page_layout' => ['theme_set_page_layout', [Capability::THEME_UPDATE, false, false, true]],
        ];
    }

    public function testGetTheme_Pages_ShowTheirLayoutOrTheDefault(): void
    {
        $result = $this->call('theme_get');

        self::assertSame('classic', $result['theme']['parent']);
        self::assertSame(['classic', 'hummingbird'], $result['other_themes']);
        self::assertSame(
            [['category', 'layout-left-column', false], ['product', 'layout-full-width', true]],
            array_map(static fn (array $page): array => [$page['page'], $page['layout'], $page['uses_default']], $result['pages'])
        );
        self::assertSame('product', $result['pages'][1]['title']);
    }

    /**
     * @param array<string, string> $arguments
     */
    #[DataProvider('invalidChanges')]
    public function testSetPageLayout_UnknownPageOrLayout_IsRefused(array $arguments, string $message): void
    {
        $this->writer->expects(self::never())->method('setPageLayout');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        $this->call('theme_set_page_layout', $arguments + ['dry_run' => false]);
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function invalidChanges(): array
    {
        return [
            'layout' => [['page' => 'product', 'layout' => 'layout-wide'], 'Offered: layout-full-width, layout-left-column'],
            'page' => [['page' => 'checkout-step', 'layout' => 'layout-full-width'], 'not a page of Choose layouts'],
        ];
    }

    public function testSetPageLayout_DefaultDryRun_WritesNothing(): void
    {
        $this->writer->expects(self::never())->method('setPageLayout');

        $result = $this->call('theme_set_page_layout', ['page' => 'category', 'layout' => 'layout-full-width']);

        self::assertTrue($result['dry_run']);
        self::assertSame('layout-left-column', $result['previous_layout']);
    }

    public function testSetPageLayout_Confirmed_WritesThisPageOnly(): void
    {
        $this->writer->expects(self::once())->method('setPageLayout')->with(1, 'product', 'layout-left-column');

        $result = $this->call('theme_set_page_layout', ['page' => 'product', 'layout' => 'layout-left-column', 'dry_run' => false]);

        self::assertTrue($result['changed']);
        self::assertSame('layout-full-width', $result['previous_layout']);
    }

    public function testSetPageLayout_SameLayout_ChangesNothing(): void
    {
        $this->writer->expects(self::never())->method('setPageLayout');

        $result = $this->call('theme_set_page_layout', ['page' => 'category', 'layout' => 'layout-left-column', 'dry_run' => false]);

        self::assertFalse($result['changed']);
    }
}
