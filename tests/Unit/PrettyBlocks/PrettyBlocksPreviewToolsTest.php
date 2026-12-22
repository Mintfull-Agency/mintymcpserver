<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\PrettyBlocks;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockCatalog;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockRepository;
use Mintfull\MintyMcpServer\PrettyBlocks\EntityLookup;
use Mintfull\MintyMcpServer\PrettyBlocks\PreviewStore;
use Mintfull\MintyMcpServer\PrettyBlocks\TextSanitizer;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\PrettyBlocksPreviewTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PrettyBlocksPreviewToolsTest extends TestCase
{
    private const DEFINITION = [
        'code' => 'minty_hero',
        'config' => ['fields' => [
            'title' => ['type' => 'text', 'label' => 'Title', 'default' => ''],
            'color' => ['type' => 'color', 'label' => 'Color', 'default' => '#000000'],
            'image' => ['type' => 'fileupload', 'label' => 'Image', 'default' => ['url' => '']],
        ]],
    ];

    public function testTool_ChangesNothingButNeedsContentUpdate(): void
    {
        $tool = $this->tool($this->tools($this->createStub(BlockRepository::class), $this->createStub(PreviewStore::class)));

        self::assertTrue($tool->readOnly);
        self::assertFalse($tool->destructive);
        self::assertSame(Capability::CONTENT_UPDATE, $tool->capability);
        self::assertSame(['zone', 'changes'], $tool->required);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidChanges(): iterable
    {
        yield 'not a list' => [['action' => 'update'], 'non-empty array'];
        yield 'empty' => [[], 'non-empty array'];
        yield 'unknown action' => [[['action' => 'move', 'block_id' => 1]], 'changes[0].action'];
        yield 'update without values' => [[['action' => 'update', 'block_id' => 1]], 'changes[0]: Argument "values" is required'];
        yield 'update with empty values' => [[['action' => 'update', 'block_id' => 1, 'values' => []]], 'at least one value'];
        yield 'remove without block' => [[['action' => 'remove']], 'changes[0]'];
        yield 'add without type' => [[['action' => 'remove', 'block_id' => 2], ['action' => 'add']], 'changes[1]'];
        yield 'too many' => [array_fill(0, PrettyBlocksPreviewTools::MAX_CHANGES + 1, ['action' => 'remove', 'block_id' => 1]), 'more than'];
    }

    #[DataProvider('invalidChanges')]
    public function testChanges_Invalid_Throws(mixed $changes, string $message): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        PrettyBlocksPreviewTools::changes($changes);
    }

    public function testInsertAt_PositionsAreOneBasedAndClamped(): void
    {
        $rows = [['id' => 1], ['id' => 2]];

        self::assertSame([['id' => 9], ['id' => 1], ['id' => 2]], PrettyBlocksPreviewTools::insertAt($rows, ['id' => 9], 1));
        self::assertSame([['id' => 1], ['id' => 9], ['id' => 2]], PrettyBlocksPreviewTools::insertAt($rows, ['id' => 9], 2));
        self::assertSame([['id' => 1], ['id' => 2], ['id' => 9]], PrettyBlocksPreviewTools::insertAt($rows, ['id' => 9], 40));
        self::assertSame([['id' => 1], ['id' => 2], ['id' => 9]], PrettyBlocksPreviewTools::insertAt($rows, ['id' => 9], null));
    }

    public function testPreview_Update_SavesADraftAndNeverWritesTheShop(): void
    {
        $repository = $this->zone([self::row(4, 'Welcome'), self::row(5, 'Second')]);
        $previews = $this->createMock(PreviewStore::class);
        $previews->expects(self::once())->method('save')
            ->with(1, 1, 0, 7, 'displayHome', self::callback(static function (array $blocks): bool {
                return 2 === count($blocks)
                    && 4 === $blocks[0]['id_prettyblocks']
                    && 'Big sale' === json_decode($blocks[0]['config'], true)['title']['value']
                    && '#ff0000' === json_decode($blocks[0]['config'], true)['color']['value']
                    && '{"title":{"type":"text","value":"Second"}}' === $blocks[1]['config']
                    && ['id_prettyblocks', 'instance_id', 'code', 'name', 'template', 'default_params', 'config', 'state'] === array_keys($blocks[0]);
            }))
            ->willReturn(['key' => str_repeat('a', 48), 'expires_at' => new \DateTimeImmutable('2026-12-18 12:00:00')]);

        $result = ($this->tool($this->tools($repository, $previews))->handler)(new Args([
            'zone' => 'displayHome',
            'changes' => [['action' => 'update', 'block_id' => 4, 'values' => ['fields.title' => 'Big sale', 'fields.color' => '#ff0000']]],
        ]), $this->context());

        self::assertSame('https://shop.test/preview?key=' . str_repeat('a', 48) . '&lang=1&shop=1', $result['preview_url']);
        self::assertFalse($result['shop_changed']);
        self::assertSame(['updated block 4'], $result['changes']);
    }

    public function testPreview_AddAndRemove_KeepTheOrderOfTheZone(): void
    {
        $previews = $this->createMock(PreviewStore::class);
        $previews->expects(self::once())->method('save')
            ->with(self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::callback(static function (array $blocks): bool {
                return [2_000_000_000, 6, 2_000_000_001] === array_column($blocks, 'id_prettyblocks')
                    && 'minty_hero' === $blocks[0]['code']
                    && 'https://cdn.example/hero.webp' === json_decode($blocks[0]['config'], true)['image']['value']['url'];
            }))
            ->willReturn(['key' => str_repeat('b', 48), 'expires_at' => new \DateTimeImmutable()]);

        $result = ($this->tool($this->tools($this->zone([self::row(4, 'One'), self::row(6, 'Two')]), $previews))->handler)(new Args([
            'zone' => 'displayHome',
            'changes' => [
                ['action' => 'remove', 'block_id' => 4],
                ['action' => 'add', 'type' => 'minty_hero', 'position' => 1, 'fields' => ['title' => 'Hero', 'image' => 'https://cdn.example/hero.webp']],
                ['action' => 'add', 'type' => 'minty_hero'],
            ],
        ]), $this->context());

        self::assertSame(3, $result['blocks_in_preview']);
    }

    public function testPreview_BlockOfAnotherZone_ThrowsAndSavesNothing(): void
    {
        $previews = $this->createMock(PreviewStore::class);
        $previews->expects(self::never())->method('save');

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('block 99 is not in zone "displayHome"');

        ($this->tool($this->tools($this->zone([self::row(4, 'One')]), $previews))->handler)(new Args([
            'zone' => 'displayHome',
            'changes' => [['action' => 'update', 'block_id' => 99, 'values' => ['fields.title' => 'x']]],
        ]), $this->context());
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function zone(array $rows): BlockRepository
    {
        $repository = $this->createMock(BlockRepository::class);
        $repository->method('byZone')->willReturn($rows);
        foreach (['updateContent', 'insert', 'delete', 'arrange', 'copyZone'] as $write) {
            $repository->expects(self::never())->method($write);
        }

        return $repository;
    }

    private function tools(BlockRepository $repository, PreviewStore $previews): PrettyBlocksPreviewTools
    {
        $catalog = $this->createStub(BlockCatalog::class);
        $catalog->method('get')->willReturnCallback(static fn (string $code): array => 'minty_hero' === $code ? self::DEFINITION : []);
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('resolveIdLang')->willReturn(1);
        $languages->method('isoCode')->willReturn('fr');

        return new PrettyBlocksPreviewTools(
            $catalog,
            $repository,
            $this->createStub(EntityLookup::class),
            $previews,
            static fn (int $idShop): TextSanitizer => new TextSanitizer(),
            static fn (string $key, int $idLang, int $idShop): string => sprintf('https://shop.test/preview?key=%s&lang=%d&shop=%d', $key, $idLang, $idShop),
            $languages,
            $this->createStub(ModuleLogger::class)
        );
    }

    private function tool(PrettyBlocksPreviewTools $tools): ToolDefinition
    {
        $all = $tools->getTools();
        self::assertCount(1, $all);
        self::assertSame('pb_preview', $all[0]->name);

        return $all[0];
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(int $id, string $title): array
    {
        return [
            'id_prettyblocks' => $id, 'instance_id' => 'i' . $id, 'code' => 'minty_hero', 'name' => 'Hero', 'zone_name' => 'displayHome', 'position' => $id,
            'template' => '', 'default_params' => '', 'id_lang' => 1,
            'config' => json_encode(['title' => ['type' => 'text', 'value' => $title]]), 'state' => '[]',
        ];
    }

    private function context(): AuthContext
    {
        $capabilities = [Capability::CONTENT_READ, Capability::CONTENT_UPDATE];

        return new AuthContext(
            new Token(7, 1, 1, 'test', 'mcp_test', $capabilities, [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(),
            1,
            1,
            new AccessReport($capabilities, []),
            '127.0.0.1'
        );
    }
}
