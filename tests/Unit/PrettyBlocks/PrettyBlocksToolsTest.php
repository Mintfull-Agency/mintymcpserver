<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\PrettyBlocks;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\ModuleGuard\GuardedToolProvider;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockCatalog;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockReader;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockRepository;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockTypePresenter;
use Mintfull\MintyMcpServer\PrettyBlocks\EntityLookup;
use Mintfull\MintyMcpServer\PrettyBlocks\MediaImporter;
use Mintfull\MintyMcpServer\PrettyBlocks\RevisionStore;
use Mintfull\MintyMcpServer\PrettyBlocks\ShopDescriber;
use Mintfull\MintyMcpServer\PrettyBlocks\TextSanitizer;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\PrettyBlocksComposeTools;
use Mintfull\MintyMcpServer\Tool\PrettyBlocksReadTools;
use Mintfull\MintyMcpServer\Tool\PrettyBlocksTranslationTools;
use Mintfull\MintyMcpServer\Tool\PrettyBlocksWriteTools;
use Mintfull\MintyMcpServer\Translation\TranslationGuidelines;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PrettyBlocksToolsTest extends TestCase
{
    private const READ_TOOLS = ['pb_list_block_types', 'pb_list_zones', 'pb_get_zone', 'pb_get_block', 'pb_export_texts', 'pb_list_revisions', 'pb_search_link_target'];

    public function testTools_ReadsNeedContentReadAndWritesContentUpdate(): void
    {
        $names = [];
        foreach ($this->allTools() as $tool) {
            $names[] = $tool->name;
            self::assertStringStartsWith('pb_', $tool->name);
            if (in_array($tool->name, self::READ_TOOLS, true)) {
                self::assertTrue($tool->readOnly, $tool->name);
                self::assertSame(Capability::CONTENT_READ, $tool->capability, $tool->name);
            } else {
                self::assertFalse($tool->readOnly, $tool->name);
                self::assertSame(Capability::CONTENT_UPDATE, $tool->capability, $tool->name);
            }
            self::assertStringNotContainsString('pb_get_translation_context', $tool->description);
            foreach (array_keys($tool->properties) as $property) {
                self::assertMatchesRegularExpression('/^[a-z][a-z_]*$/', $property, $tool->name . ' arguments are snake_case');
            }
        }

        self::assertCount(18, $names);
        self::assertCount(18, array_unique($names));
        self::assertNotContains('pb_get_translation_context', $names);
        self::assertNotContains('pb_set_translation_guidelines', $names);
    }

    public function testTextsByBlock_ValidTexts_GroupsByBlockAndLastPathWins(): void
    {
        $grouped = PrettyBlocksWriteTools::textsByBlock([
            ['block_id' => 4, 'path' => 'fields.title', 'text' => 'One'],
            ['block_id' => '7', 'path' => 'items.2.text', 'text' => 'Two'],
            ['block_id' => 4, 'path' => 'fields.title', 'text' => 'Three'],
        ]);

        self::assertSame([4 => ['fields.title' => 'Three'], 7 => ['items.2.text' => 'Two']], $grouped);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideInvalidTexts(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [[]];
        yield 'object instead of list' => [['block_id' => 1, 'path' => 'fields.title', 'text' => 'x']];
        yield 'block id zero' => [[['block_id' => 0, 'path' => 'fields.title', 'text' => 'x']]];
        yield 'missing path' => [[['block_id' => 1, 'text' => 'x']]];
        yield 'text not a string' => [[['block_id' => 1, 'path' => 'fields.title', 'text' => ['x']]]];
        yield 'too many' => [array_fill(0, PrettyBlocksWriteTools::MAX_TEXTS + 1, ['block_id' => 1, 'path' => 'fields.title', 'text' => 'x'])];
    }

    #[DataProvider('provideInvalidTexts')]
    public function testTextsByBlock_InvalidTexts_Throws(mixed $texts): void
    {
        $this->expectException(InvalidArgumentsException::class);

        PrettyBlocksWriteTools::textsByBlock($texts);
    }

    public function testCopyToLanguage_Schema_DeclaresTheDryRunDefaultTheToolApplies(): void
    {
        $tool = $this->tool($this->allTools(), 'pb_copy_to_language');

        // The module guard reads this default: an omitted dry_run writes, so the write rule applies.
        self::assertFalse($tool->properties['dry_run']['default']);
        self::assertTrue(GuardedToolProvider::writes($tool, new Args([])));
        self::assertFalse(GuardedToolProvider::writes($tool, new Args(['dry_run' => true])));
    }

    public function testCopyToLanguage_SameLanguage_ThrowsBeforeReading(): void
    {
        $repository = $this->createMock(BlockRepository::class);
        $repository->expects(self::never())->method('zoneCodes');
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('resolveIdLang')->willReturn(1);

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Source and target languages are the same.');

        ($this->tool($this->writeTools($repository, $languages)->getTools(), 'pb_copy_to_language')->handler)(
            new Args(['source_language' => 'fr', 'target_language' => 'FR']),
            $this->context()
        );
    }

    public function testCopyToLanguage_DryRun_WritesNothing(): void
    {
        $repository = $this->createMock(BlockRepository::class);
        $repository->method('zoneCodes')->willReturnOnConsecutiveCalls(
            // Source language, then target language.
            ['displayHome' => ['a', 'b', 'c'], 'displayFooter' => ['x'], 'product-description-5' => ['prettyblocks_product_description', 'minty_text']],
            ['displayHome' => ['a', 'b'], 'product-description-5' => ['prettyblocks_product_description']]
        );
        $repository->expects(self::never())->method('copyZone');
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('resolveIdLang')->willReturnOnConsecutiveCalls(1, 2);
        $languages->method('isoCode')->willReturnOnConsecutiveCalls('fr', 'en');

        $result = ($this->tool($this->writeTools($repository, $languages)->getTools(), 'pb_copy_to_language')->handler)(
            new Args(['source_language' => 'fr', 'target_language' => 'en', 'dry_run' => true]),
            $this->context()
        );

        self::assertSame(true, $result['dry_run']);
        self::assertSame(2, $result['copied_zones']);
        self::assertSame(2, $result['copied_blocks']);
        self::assertSame(['displayHome'], $result['skipped_zones']);
    }

    public function testCopyPlan_ZoneHoldingOnlyItsNativeBlock_IsCopiedWithoutTheSourceNativeBlock(): void
    {
        $plan = PrettyBlocksWriteTools::copyPlan(
            [
                'product-description-5' => ['minty_text', 'prettyblocks_product_description'],
                'category-description-3' => ['prettyblocks_category_description', 'minty_text'],
                'cms-description-4' => ['prettyblocks_cms_content'],
                'displayHome' => ['minty_hero'],
            ],
            [
                'product-description-5' => ['prettyblocks_product_description'],
                'category-description-3' => ['prettyblocks_category_description', 'minty_faq'],
                'cms-description-4' => ['prettyblocks_cms_content'],
                'displayHome' => ['prettyblocks_product_description'],
            ]
        );

        self::assertSame(['product-description-5' => ['blocks' => 1, 'skip' => 'prettyblocks_product_description']], $plan['copy']);
        self::assertSame(['category-description-3', 'displayHome'], $plan['skipped']);
    }

    public function testCopyPlan_EmptyTargetZone_CopiesEverything(): void
    {
        $plan = PrettyBlocksWriteTools::copyPlan(['product-description-5' => ['prettyblocks_product_description', 'minty_text']], []);

        self::assertSame(['product-description-5' => ['blocks' => 2, 'skip' => null]], $plan['copy']);
        self::assertSame([], $plan['skipped']);
    }

    public function testImportTexts_UnexpectedError_HidesTheMessageAndReportsTheBlock(): void
    {
        $repository = $this->createStub(BlockRepository::class);
        $repository->method('find')->willThrowException(new \RuntimeException('Cannot open /var/www/html/secret.php'));
        $logger = $this->createMock(ModuleLogger::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('/var/www/html/secret.php'));

        $result = ($this->tool($this->writeTools($repository, $this->createStub(LanguageResolver::class), null, $logger)->getTools(), 'pb_import_texts')->handler)(
            new Args(['texts' => [['block_id' => 4, 'path' => 'fields.title', 'text' => 'x']]]),
            $this->context()
        );

        self::assertSame([], $result['written_blocks']);
        self::assertSame(4, $result['failed_blocks'][0]['block_id']);
        self::assertStringNotContainsString('/var/www', $result['failed_blocks'][0]['error']);
        self::assertStringContainsString('reference', $result['failed_blocks'][0]['error']);
    }

    public function testImportTexts_ToolException_IsReportedAsIs(): void
    {
        $repository = $this->createStub(BlockRepository::class);
        $repository->method('find')->willReturn(null);

        $result = ($this->tool($this->writeTools($repository, $this->createStub(LanguageResolver::class))->getTools(), 'pb_import_texts')->handler)(
            new Args(['texts' => [['block_id' => 4, 'path' => 'fields.title', 'text' => 'x']]]),
            $this->context()
        );

        self::assertSame([['block_id' => 4, 'error' => 'No such block on this shop.']], $result['failed_blocks']);
    }

    public function testRestoreBlock_RevisionOfAnotherBlockType_IsRefused(): void
    {
        $revisions = $this->createMock(RevisionStore::class);
        $revisions->method('find')->willReturn([
            'id_prettyblocks' => 8, 'config' => '{}', 'state' => '[]', 'code' => 'minty_hero', 'name' => '',
            'zone_name' => 'displayHome', 'id_lang' => 1, 'template' => '', 'default_params' => '',
        ]);
        $revisions->expects(self::never())->method('snapshot');
        $repository = $this->createMock(BlockRepository::class);
        $repository->method('find')->willReturn(self::row(8, 'minty_faq', 'displayHome'));
        $repository->expects(self::never())->method('updateContent');

        $this->expectException(ConflictException::class);

        ($this->tool($this->writeTools($repository, $this->createStub(LanguageResolver::class), $revisions)->getTools(), 'pb_restore_block')->handler)(
            new Args(['revision_id' => 3]),
            $this->context()
        );
    }

    public function testListRevisions_ExistingBlock_FiltersOnItsType(): void
    {
        $repository = $this->createStub(BlockRepository::class);
        $repository->method('find')->willReturn(self::row(8, 'minty_faq', 'displayHome'));
        $revisions = $this->createMock(RevisionStore::class);
        $revisions->expects(self::once())->method('forBlock')->with(1, 8, 'minty_faq')->willReturn([]);

        ($this->tool($this->writeTools($repository, $this->createStub(LanguageResolver::class), $revisions)->getTools(), 'pb_list_revisions')->handler)(
            new Args(['block_id' => 8]),
            $this->context()
        );
    }

    public function testDeleteBlock_SnapshotFails_DeletesNothing(): void
    {
        $repository = $this->createMock(BlockRepository::class);
        $repository->method('find')->willReturn(self::row(8, 'minty_faq', 'displayHome'));
        $repository->expects(self::never())->method('delete');
        $revisions = $this->createStub(RevisionStore::class);
        $revisions->method('snapshot')->willThrowException(new ToolException('Block 8: the previous version could not be saved, nothing was changed.'));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('nothing was changed');

        ($this->tool($this->composeTools($repository, $revisions)->getTools(), 'pb_delete_block')->handler)(new Args(['block_id' => 8]), $this->context());
    }

    public function testMoveBlock_IntoEmptyDescriptionZone_AddsTheNativeBlockFirst(): void
    {
        $repository = $this->createMock(BlockRepository::class);
        $repository->method('find')->willReturn(self::row(8, 'minty_text', 'displayHome'));
        $repository->method('idsInZone')->willReturn([]);
        $repository->expects(self::once())
            ->method('insert')
            ->with(1, 1, 'product-description-5', 'prettyblocks_product_description')
            ->willReturn(20);
        $repository->expects(self::once())->method('arrange')->with(1, 'product-description-5', [20, 8]);

        $result = ($this->tool($this->composeTools($repository)->getTools(), 'pb_move_block')->handler)(
            new Args(['block_id' => 8, 'position' => 5, 'zone' => 'product-description-5']),
            $this->context()
        );

        self::assertCount(1, $result['notes']);
    }

    public function testAddBlock_WriteFails_DeletesTheImportedMedia(): void
    {
        $media = $this->createMock(MediaImporter::class);
        $media->expects(self::once())->method('startBatch');
        $media->expects(self::once())->method('discardBatch')->willReturn(0);
        $media->expects(self::never())->method('endBatch');

        $this->expectException(ToolException::class);

        // The block type is unknown (stubbed catalog): nothing is written.
        ($this->tool($this->composeTools($this->createStub(BlockRepository::class), null, $media)->getTools(), 'pb_add_block')->handler)(
            new Args(['zone' => 'displayHome', 'type' => 'minty_hero', 'fields' => ['title' => 'x']]),
            $this->context()
        );
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function provideOversizedArguments(): iterable
    {
        $values = [];
        for ($i = 0; $i <= PrettyBlocksComposeTools::MAX_VALUES; ++$i) {
            $values['fields.f' . $i] = 'x';
        }
        yield 'too many items' => ['pb_add_block', ['zone' => 'displayHome', 'type' => 'minty_hero', 'items' => array_fill(0, PrettyBlocksComposeTools::MAX_ITEMS + 1, ['title' => 'x'])]];
        yield 'too many values' => ['pb_update_block', ['block_id' => 3, 'values' => $values]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('provideOversizedArguments')]
    public function testCompose_OversizedArguments_Throws(string $tool, array $arguments): void
    {
        $repository = $this->createMock(BlockRepository::class);
        $repository->expects(self::never())->method('insert');
        $repository->expects(self::never())->method('updateContent');

        $this->expectException(InvalidArgumentsException::class);

        ($this->tool($this->composeTools($repository)->getTools(), $tool)->handler)(new Args($arguments), $this->context());
    }

    /**
     * @return iterable<string, array{string, list<Capability>, bool}>
     */
    public static function provideLinkTargetRights(): iterable
    {
        yield 'cms without cms.read' => ['cms', [Capability::PRODUCTS_READ], false];
        yield 'cms with cms.read' => ['cms', [Capability::CMS_READ], true];
        yield 'product without products.read' => ['product', [Capability::CMS_READ], false];
        yield 'brand with products.read' => ['manufacturer', [Capability::PRODUCTS_READ], true];
        yield 'category without products.read' => ['category', [], false];
    }

    /**
     * @param list<Capability> $extra
     */
    #[DataProvider('provideLinkTargetRights')]
    public function testSearchLinkTarget_NeedsTheRightOfTheKind(string $kind, array $extra, bool $allowed): void
    {
        if (!$allowed) {
            $this->expectException(ForbiddenException::class);
        }

        $result = ($this->tool($this->composeTools($this->createStub(BlockRepository::class))->getTools(), 'pb_search_link_target')->handler)(
            new Args(['kind' => $kind, 'query' => 'x']),
            $this->context($extra)
        );

        self::assertSame(['results' => []], $result);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInvalidZones(): iterable
    {
        yield 'space' => ['display Home'];
        yield 'quote' => ['displayHome"'];
        yield 'empty' => ['  '];
        yield 'too long' => [str_repeat('a', 256)];
    }

    #[DataProvider('provideInvalidZones')]
    public function testZoneName_InvalidZone_Throws(string $zone): void
    {
        $this->expectException(InvalidArgumentsException::class);

        PrettyBlocksComposeTools::zoneName($zone);
    }

    public function testZoneName_ValidZone_IsTrimmed(): void
    {
        self::assertSame('product-header-42', PrettyBlocksComposeTools::zoneName(' product-header-42 '));
    }

    public function testPlaced_PositionBeyondTheEnd_PutsTheBlockLast(): void
    {
        self::assertSame([3, 5, 9], PrettyBlocksComposeTools::placed([3, 9, 5], 9, 99));
        self::assertSame([9, 3, 5], PrettyBlocksComposeTools::placed([3, 5], 9, 1));
    }

    public function testAddBlock_InvalidZone_InsertsNothing(): void
    {
        $repository = $this->createMock(BlockRepository::class);
        $repository->expects(self::never())->method('insert');

        $this->expectException(InvalidArgumentsException::class);

        ($this->tool($this->composeTools($repository)->getTools(), 'pb_add_block')->handler)(
            new Args(['zone' => 'bad zone', 'type' => 'minty_hero']),
            $this->context()
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideInvalidValues(): iterable
    {
        yield 'empty object' => [['block_id' => 3, 'values' => []]];
        yield 'list' => [['block_id' => 3, 'values' => ['x']]];
        yield 'missing' => [['block_id' => 3]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('provideInvalidValues')]
    public function testUpdateBlock_InvalidValues_ThrowsBeforeReading(array $arguments): void
    {
        $repository = $this->createMock(BlockRepository::class);
        $repository->expects(self::never())->method('find');

        $this->expectException(InvalidArgumentsException::class);

        ($this->tool($this->composeTools($repository)->getTools(), 'pb_update_block')->handler)(new Args($arguments), $this->context());
    }

    public function testSearchLinkTarget_UnknownKind_Throws(): void
    {
        $this->expectException(InvalidArgumentsException::class);

        ($this->tool($this->composeTools($this->createStub(BlockRepository::class))->getTools(), 'pb_search_link_target')->handler)(
            new Args(['kind' => 'supplier', 'query' => 'x']),
            $this->context()
        );
    }

    public function testTranslatePrompt_NeedsReadAndUpdateAndPointsToShopContext(): void
    {
        $describer = $this->createStub(ShopDescriber::class);
        $describer->method('describe')->willReturn([
            'shop' => ['id' => 1, 'name' => 'Acme', 'url' => 'https://acme.test/'],
            'languages' => [['id' => 1, 'iso_code' => 'fr', 'name' => 'Français'], ['id' => 2, 'iso_code' => 'en', 'name' => 'English']],
        ]);
        $guidelines = $this->createStub(TranslationGuidelines::class);
        $guidelines->method('get')->willReturn(['style' => 'Warm.', 'glossary' => '', 'do_not_translate' => '']);

        $prompts = (new PrettyBlocksTranslationTools($guidelines, $describer))->getPrompts();
        self::assertCount(1, $prompts);
        self::assertSame('translate_prettyblocks', $prompts[0]->name);
        self::assertSame([Capability::CONTENT_READ, Capability::CONTENT_UPDATE], $prompts[0]->capabilities);

        $text = ($prompts[0]->builder)(['target_language' => 'EN', 'zone' => 'displayHome'], $this->context());

        self::assertStringContainsString('from Français (fr) into English (en)', $text);
        self::assertStringContainsString('shop_get_context', $text);
        self::assertStringContainsString('dry_run true (source_language "fr", target_language "en", zone_search "displayHome")', $text);
        self::assertStringContainsString("Style:\nWarm.", $text);
        self::assertStringNotContainsString('pb_get_translation_context', $text);
    }

    public function testLanguageLabel_InactiveLanguage_PointsToShopContext(): void
    {
        self::assertStringContainsString('shop_get_context', PrettyBlocksTranslationTools::languageLabel([], 'de'));
    }

    /**
     * @return list<ToolDefinition>
     */
    private function allTools(): array
    {
        $read = new PrettyBlocksReadTools(
            $this->createStub(BlockCatalog::class),
            $this->createStub(BlockRepository::class),
            new BlockReader(),
            new BlockTypePresenter(),
            $this->createStub(TranslationGuidelines::class),
            $this->createStub(LanguageResolver::class),
            $this->createStub(ShopDescriber::class)
        );

        return array_merge(
            $read->getTools(),
            $this->writeTools($this->createStub(BlockRepository::class), $this->createStub(LanguageResolver::class))->getTools(),
            $this->composeTools($this->createStub(BlockRepository::class))->getTools()
        );
    }

    private function writeTools(
        BlockRepository $repository,
        LanguageResolver $languages,
        ?RevisionStore $revisions = null,
        ?ModuleLogger $logger = null,
    ): PrettyBlocksWriteTools {
        return new PrettyBlocksWriteTools(
            $this->createStub(BlockCatalog::class),
            $repository,
            new BlockReader(),
            static fn (int $idShop): TextSanitizer => new TextSanitizer(),
            $revisions ?? $this->createStub(RevisionStore::class),
            $languages,
            $logger ?? $this->createStub(ModuleLogger::class)
        );
    }

    private function composeTools(BlockRepository $repository, ?RevisionStore $revisions = null, ?MediaImporter $media = null): PrettyBlocksComposeTools
    {
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('resolveIdLang')->willReturn(1);

        return new PrettyBlocksComposeTools(
            $this->createStub(BlockCatalog::class),
            $repository,
            new BlockReader(),
            $revisions ?? $this->createStub(RevisionStore::class),
            $this->createStub(EntityLookup::class),
            $media ?? $this->createStub(MediaImporter::class),
            static fn (int $idShop): TextSanitizer => new TextSanitizer(),
            $languages,
            $this->createStub(ModuleLogger::class)
        );
    }

    /**
     * @param list<ToolDefinition> $tools
     */
    private function tool(array $tools, string $name): ToolDefinition
    {
        foreach ($tools as $tool) {
            if ($name === $tool->name) {
                return $tool;
            }
        }

        self::fail($name . ' not registered');
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(int $id, string $code, string $zone): array
    {
        return [
            'id_prettyblocks' => $id, 'instance_id' => 'x', 'code' => $code, 'name' => $code, 'zone_name' => $zone, 'position' => 1,
            'template' => '', 'default_params' => '', 'id_lang' => 1, 'config' => '{}', 'state' => '[]',
        ];
    }

    /**
     * @param list<Capability> $extra
     */
    private function context(array $extra = [Capability::PRODUCTS_READ, Capability::CMS_READ]): AuthContext
    {
        $capabilities = array_merge([Capability::CONTENT_READ, Capability::CONTENT_UPDATE], $extra);

        return new AuthContext(
            new Token(1, 1, 1, 'test', 'mcp_test', $capabilities, [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(),
            1,
            1,
            new AccessReport($capabilities, []),
            '127.0.0.1'
        );
    }
}
