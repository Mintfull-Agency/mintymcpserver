<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Cms;

use Mintfull\MintyMcpServer\Cms\CmsReader;
use Mintfull\MintyMcpServer\Cms\CmsWriter;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\CmsTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class CmsToolsTest extends TestCase
{
    private CmsReader&MockObject $reader;
    private CmsWriter&MockObject $writer;

    protected function setUp(): void
    {
        $this->reader = $this->createMock(CmsReader::class);
        $this->writer = $this->createMock(CmsWriter::class);
        $this->reader->method('shopNames')->willReturn([1 => 'Main', 2 => 'Outlet']);
    }

    protected function tearDown(): void
    {
        \Shop::$multistore = false;
    }

    /**
     * @param array{0: Capability, 1: bool, 2: bool, 3: bool} $expected capability, readOnly, destructive, idempotent
     */
    #[DataProvider('expectedTools')]
    public function testGetTools_EachTool_HasItsCapabilityAndAnnotations(string $name, array $expected): void
    {
        $tool = $this->tool($name);

        self::assertSame($expected, [$tool->capability, $tool->readOnly, $tool->destructive, $tool->idempotent]);
    }

    /**
     * @return array<string, array{string, array{Capability, bool, bool, bool}}>
     */
    public static function expectedTools(): array
    {
        return [
            'cms_list' => ['cms_list', [Capability::CMS_READ, true, false, true]],
            'cms_get_page' => ['cms_get_page', [Capability::CMS_READ, true, false, true]],
            'cms_create_page' => ['cms_create_page', [Capability::CMS_CREATE, false, false, false]],
            'cms_create_category' => ['cms_create_category', [Capability::CMS_CREATE, false, false, true]],
            'cms_update_page' => ['cms_update_page', [Capability::CMS_UPDATE, false, false, true]],
            'cms_update_category' => ['cms_update_category', [Capability::CMS_UPDATE, false, false, true]],
            'cms_move' => ['cms_move', [Capability::CMS_UPDATE, false, false, true]],
            'cms_delete' => ['cms_delete', [Capability::CMS_DELETE, false, true, false]],
        ];
    }

    public function testGetTools_Arguments_AreSnakeCase(): void
    {
        $tools = new CmsTools($this->reader, $this->writer, $this->createStub(LanguageResolver::class), $this->createStub(ModuleLogger::class));
        foreach ($tools->getTools() as $tool) {
            $schema = $tool->toMcpArray();
            foreach (array_keys($tool->properties) as $property) {
                self::assertMatchesRegularExpression('/^[a-z]+(_[a-z]+)*$/', $property, $tool->name);
            }
            self::assertStringNotContainsString('allShops', $schema['description']);
            self::assertStringNotContainsString('dryRun', $schema['description']);
            self::assertStringNotContainsString('parentId', $schema['description']);
        }
    }

    public function testNonEmpty_BlankOptionalTexts_AreDropped(): void
    {
        self::assertSame(
            ['title' => '', 'content' => '<p>x</p>'],
            CmsTools::nonEmpty(['title' => '', 'content' => '<p>x</p>', 'seo_title' => '  ', 'link_rewrite' => ''], 'title')
        );
    }

    public function testUpdatePage_NothingToChange_IsRefused(): void
    {
        $this->reader->method('item')->willReturn(['id' => 5, 'parent' => 1, 'active' => true, 'indexation' => true]);
        $this->writer->expects(self::never())->method('updatePage');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Nothing to change');

        $this->call('cms_update_page', ['page_id' => 5]);
    }

    public function testUpdatePage_FieldsAsList_IsRefused(): void
    {
        $this->reader->method('item')->willReturn(['id' => 5, 'parent' => 1, 'active' => true, 'indexation' => true]);
        $this->writer->expects(self::never())->method('updatePage');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('"fields" must be an object');

        $this->call('cms_update_page', ['page_id' => 5, 'fields' => ['Livraison']]);
    }

    public function testUpdatePage_OldCamelCaseField_IsRefused(): void
    {
        $this->reader->method('item')->willReturn(['id' => 5, 'parent' => 1, 'active' => true, 'indexation' => true]);
        $this->writer->expects(self::never())->method('updatePage');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Unknown field "seoTitle"');

        $this->call('cms_update_page', ['page_id' => 5, 'fields' => ['seoTitle' => 'Livraison']]);
    }

    public function testUpdatePage_StatusOfSharedPageWithoutAllShops_NamesTheShops(): void
    {
        $this->reader->method('item')->willReturn(['id' => 5, 'parent' => 1, 'active' => true, 'indexation' => true]);
        $this->reader->method('otherShops')->willReturn([2]);
        $this->writer->expects(self::never())->method('updatePage');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('The page 5 is also on Outlet (2): changing its status changes it there too.');

        $this->call('cms_update_page', ['page_id' => 5, 'active' => false]);
    }

    public function testUpdatePage_StatusOfPageOnAShopTheEmployeeCannotManage_IsForbiddenEvenWithAllShops(): void
    {
        \Shop::$multistore = true;
        $this->reader->method('item')->willReturn(['id' => 5, 'parent' => 1, 'active' => true, 'indexation' => true]);
        $this->reader->method('otherShops')->willReturn([2]);
        $this->writer->expects(self::never())->method('updatePage');

        $this->expectException(ForbiddenException::class);

        $this->call('cms_update_page', ['page_id' => 5, 'active' => false, 'all_shops' => true]);
    }

    public function testUpdateCategory_CmsHome_IsRefused(): void
    {
        $this->writer->expects(self::never())->method('updateCategory');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('The CMS home cannot be edited.');

        $this->call('cms_update_category', ['category_id' => 1, 'active' => false]);
    }

    public function testMove_CategoryIntoItsOwnSubCategory_IsRefused(): void
    {
        $this->reader->method('item')->willReturn(['id' => 3, 'parent' => 1, 'active' => true]);
        $this->reader->method('ancestors')->willReturn([7, 3]);
        $this->writer->expects(self::never())->method('moveCategory');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('cannot go inside itself');

        $this->call('cms_move', ['kind' => 'category', 'id' => 3, 'parent_id' => 7]);
    }

    public function testMove_TargetMissingFromAnotherShopOfThePage_IsRefused(): void
    {
        $this->reader->method('item')->willReturn(['id' => 5, 'parent' => 1, 'active' => true, 'indexation' => true]);
        $this->reader->method('otherShops')->willReturn([2]);
        $this->reader->method('categoryMissingFrom')->willReturn([2]);
        $this->writer->expects(self::never())->method('movePage');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('where category 4 does not exist');

        $this->call('cms_move', ['kind' => 'page', 'id' => 5, 'parent_id' => 4, 'all_shops' => true]);
    }

    public function testDelete_CategoryWithPages_IsRefused(): void
    {
        $this->reader->method('item')->willReturn(['id' => 3, 'parent' => 1, 'active' => true]);
        $this->reader->method('children')->willReturnMap([['page', 3, [10, 11]], ['category', 3, []]]);
        $this->writer->expects(self::never())->method('deleteCategory');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('Category 3 still holds 2 pages and 0 sub-categories');

        $this->call('cms_delete', ['kind' => 'category', 'id' => 3, 'dry_run' => false]);
    }

    public function testDelete_DefaultsToDryRun_AndKeepsTheTexts(): void
    {
        $this->reader->method('item')->willReturn(['id' => 5, 'parent' => 2, 'active' => true, 'indexation' => true]);
        $this->reader->method('otherShops')->willReturn([2]);
        $this->reader->method('texts')->willReturn(['meta_title' => 'Livraison', 'content' => '<p>48 h</p>']);
        $this->reader->method('linkBlocks')->willReturn([4]);
        $this->writer->expects(self::never())->method('deletePage');

        $result = $this->call('cms_delete', ['kind' => 'page', 'id' => 5]);

        self::assertTrue($result['dry_run']);
        self::assertSame('taken off this shop only; it stays on shops 2', $result['effect']);
        self::assertSame(['meta_title' => 'Livraison', 'content' => '<p>48 h</p>'], $result['texts']);
        self::assertSame([4], $result['link_blocks']);
        self::assertArrayNotHasKey('deleted', $result);
    }

    public function testDelete_TermsOfServicePage_IsRefused(): void
    {
        $this->reader->method('item')->willReturn(['id' => 3, 'parent' => 1, 'active' => true, 'indexation' => true]);
        $this->reader->method('otherShops')->willReturn([]);
        $this->reader->method('termsOfServiceShops')->with(3, [1, 2])->willReturn([1]);
        $this->writer->expects(self::never())->method('deletePage');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('terms of service page of Main (1) (Shop Parameters > Order settings > Terms of service)');

        $this->call('cms_delete', ['kind' => 'page', 'id' => 3]);
    }

    public function testDelete_SharedPage_ChecksTheTermsOfServiceOfThisShopOnly(): void
    {
        $this->reader->method('item')->willReturn(['id' => 3, 'parent' => 1, 'active' => true, 'indexation' => true]);
        $this->reader->method('otherShops')->willReturn([2]);
        $this->reader->expects(self::once())->method('termsOfServiceShops')->with(3, [1])->willReturn([]);

        $result = $this->call('cms_delete', ['kind' => 'page', 'id' => 3]);

        self::assertTrue($result['dry_run']);
    }

    public function testDelete_PageInLinkBlocks_CleansThoseOfShopsThatLoseItAndListsTheOthers(): void
    {
        $this->reader->method('item')->willReturn(['id' => 4, 'parent' => 1, 'active' => true, 'indexation' => true]);
        $this->reader->method('otherShops')->willReturn([2]);
        $this->reader->method('linkBlocksListing')->willReturn([
            ['id' => 7, 'shops' => [1], 'content' => '{"cms":["4","5"]}'],
            ['id' => 8, 'shops' => [1, 2], 'content' => '{"cms":["4"]}'],
            ['id' => 9, 'shops' => [2], 'content' => '{"cms":["4"]}'],
        ]);
        $this->writer->expects(self::once())->method('deletePage')->with(1, 4);
        $this->writer->expects(self::once())->method('rewriteLinkBlocks')->with([7 => '{"cms":["5"]}']);

        $result = $this->call('cms_delete', ['kind' => 'page', 'id' => 4, 'dry_run' => false]);

        self::assertTrue($result['deleted']);
        self::assertSame([7], $result['link_blocks_cleanup']['link_blocks_page_removed_from']);
        self::assertSame([8], $result['link_blocks_cleanup']['link_blocks_to_fix']);
        self::assertStringContainsString('Design > Link widget', $result['link_blocks_cleanup']['link_blocks_note']);
    }

    public function testDelete_DryRun_ShowsTheLinkBlockCleanupWithoutWriting(): void
    {
        $this->reader->method('item')->willReturn(['id' => 4, 'parent' => 1, 'active' => true, 'indexation' => true]);
        $this->reader->method('otherShops')->willReturn([]);
        $this->reader->method('linkBlocksListing')->willReturn([['id' => 7, 'shops' => [1], 'content' => '{"cms":["4"]}']]);
        $this->writer->expects(self::never())->method('rewriteLinkBlocks');

        $result = $this->call('cms_delete', ['kind' => 'page', 'id' => 4]);

        self::assertSame(['link_blocks_page_will_be_removed_from' => [7]], $result['link_blocks_cleanup']);
    }

    public function testDelete_LinkBlockCleanupFails_PageStaysDeletedAndBlocksAreLeftToTheUser(): void
    {
        $this->reader->method('item')->willReturn(['id' => 4, 'parent' => 1, 'active' => true, 'indexation' => true]);
        $this->reader->method('otherShops')->willReturn([]);
        $this->reader->method('linkBlocksListing')->willReturn([['id' => 7, 'shops' => [1], 'content' => '{"cms":["4"]}']]);
        $this->writer->method('rewriteLinkBlocks')->willThrowException(new \RuntimeException('db down'));

        $result = $this->call('cms_delete', ['kind' => 'page', 'id' => 4, 'dry_run' => false]);

        self::assertTrue($result['deleted']);
        self::assertSame([7], $result['link_blocks_cleanup']['link_blocks_to_fix']);
    }

    public function testCreateCategory_HookFailedAfterTheInsert_ReturnsTheWarning(): void
    {
        $this->reader->method('item')->willReturn(['id' => 1, 'parent' => 0, 'active' => true]);
        $this->reader->method('categories')->willReturn([]);
        $this->writer->expects(self::once())->method('createCategory')
            ->willReturn(['id' => 12, 'warning' => 'The category was created, but a module hooked on its creation failed']);

        $result = $this->call('cms_create_category', ['name' => 'Conseils']);

        self::assertSame(12, $result['category']['id']);
        self::assertSame(['The category was created, but a module hooked on its creation failed'], $result['warnings']);
    }

    public function testCreateCategory_HtmlDescription_IsRefusedBeforeAnyWrite(): void
    {
        $this->reader->method('item')->willReturn(['id' => 1, 'parent' => 0, 'active' => true]);
        $this->writer->expects(self::never())->method('createCategory');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('description is plain text');

        $this->call('cms_create_category', ['name' => 'Conseils', 'description' => '<b>Astuces</b>']);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function call(string $name, array $arguments): array
    {
        $result = ($this->tool($name)->handler)(new Args($arguments), $this->context());
        self::assertIsArray($result);

        return $result;
    }

    private function tool(string $name): ToolDefinition
    {
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('resolveIdLang')->willReturn(1);
        $languages->method('isoCode')->willReturn('fr');
        $tools = new CmsTools($this->reader, $this->writer, $languages, $this->createStub(ModuleLogger::class));
        foreach ($tools->getTools() as $tool) {
            if ($name === $tool->name) {
                return $tool;
            }
        }

        self::fail($name . ' not registered');
    }

    private function context(): AuthContext
    {
        $effective = [Capability::CMS_READ, Capability::CMS_CREATE, Capability::CMS_UPDATE, Capability::CMS_DELETE];

        return new AuthContext(
            new Token(1, 1, 1, 'test', 'mcp_test', $effective, [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(),
            1,
            1,
            new AccessReport($effective, []),
            '127.0.0.1'
        );
    }
}
