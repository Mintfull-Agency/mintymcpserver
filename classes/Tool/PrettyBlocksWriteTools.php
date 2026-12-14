<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockCatalog;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockPatcher;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockReader;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockRepository;
use Mintfull\MintyMcpServer\PrettyBlocks\DynamicZones;
use Mintfull\MintyMcpServer\PrettyBlocks\RevisionStore;
use Mintfull\MintyMcpServer\PrettyBlocks\TextSanitizer;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Tools that write PrettyBlocks texts, copy blocks to a language and restore revisions.
 * Bound to the shop of the connection; every write keeps a revision of the block.
 */
final class PrettyBlocksWriteTools implements ToolProviderInterface
{
    public const MAX_TEXTS = 300;
    private const SKIPPED_ZONES_SHOWN = 20;
    /** pb_copy_to_language writes unless dry_run=true is passed. */
    private const COPY_DRY_RUN_DEFAULT = false;

    /**
     * @param \Closure(int): TextSanitizer $sanitizerFor sanitizer of a shop (TextSanitizer::forShop in production)
     */
    public function __construct(
        private readonly BlockCatalog $catalog,
        private readonly BlockRepository $blocks,
        private readonly BlockReader $reader,
        private readonly \Closure $sanitizerFor,
        private readonly RevisionStore $revisions,
        private readonly LanguageResolver $languages,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(
            new BlockCatalog(),
            new BlockRepository(),
            new BlockReader(),
            static fn (int $idShop): TextSanitizer => TextSanitizer::forShop($idShop),
            new RevisionStore($logger),
            new LanguageResolver(),
            $logger
        );
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'pb_import_texts',
                'PrettyBlocks: import texts',
                'Write texts into blocks, the counterpart of pb_export_texts: same block_id and path, new text. Only text fields can be '
                . 'written; links, images and settings are left untouched. "editor" texts are HTML: keep the tags of the exported text. '
                . 'A block is written entirely or not at all, and the result says which blocks failed and why. Each written block keeps '
                . sprintf('a revision (pb_restore_block undoes it). Up to %d texts per call.', self::MAX_TEXTS),
                [
                    'texts' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'maxItems' => self::MAX_TEXTS,
                        'description' => 'Texts to write.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'block_id' => Schema::id('Block id, as exported.'),
                                'path' => Schema::string('Field path, as exported: "fields.title", "items.2.text".'),
                                'text' => Schema::string('New text.'),
                            ],
                            'required' => ['block_id', 'path', 'text'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                ['texts'],
                Capability::CONTENT_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->importTexts(self::textsByBlock($args->raw('texts')), $ctx),
                readOnly: false,
                destructive: true,
                idempotent: true
            ),
            new ToolDefinition(
                'pb_copy_to_language',
                'PrettyBlocks: copy blocks to a language',
                'Blocks exist per language. This copies the blocks of the source language into the target language, zone by zone, '
                . 'for the zones that have NO block yet in the target language (a zone holding only its native description block counts as empty: '
                . 'the copies go after that block); zones that already have blocks there are skipped and listed. '
                . 'The copies still hold the source texts: translate them next with pb_export_texts (target language) and pb_import_texts. '
                . 'Run it with dry_run true first.',
                [
                    'source_language' => Schema::string('ISO code of the language to copy from (e.g. "fr").'),
                    'target_language' => Schema::string('ISO code of the language to copy to (e.g. "en").'),
                    'zone_search' => Schema::string('Keep the zones whose name contains this text. Omit it for the whole shop.'),
                    'dry_run' => Schema::boolean('true to list what would be copied without writing anything. Default false.', self::COPY_DRY_RUN_DEFAULT),
                ],
                ['source_language', 'target_language'],
                Capability::CONTENT_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->copyToLanguage($args, $ctx),
                readOnly: false,
                destructive: false,
                idempotent: true
            ),
            new ToolDefinition(
                'pb_list_revisions',
                'PrettyBlocks: list block revisions',
                'List the saved revisions of a block, most recent first. A revision holds the block as it was just BEFORE a write made through these tools.',
                ['block_id' => Schema::id('Block id.')],
                ['block_id'],
                Capability::CONTENT_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listRevisions($args->requireInt('block_id', 1), $ctx)
            ),
            new ToolDefinition(
                'pb_restore_block',
                'PrettyBlocks: restore a block revision',
                'Put a block back to a saved revision. The current content is saved as a new revision first, so a restore can itself be undone. '
                . 'A deleted block is recreated at the end of its zone.',
                ['revision_id' => Schema::id('Revision id, from pb_list_revisions.')],
                ['revision_id'],
                Capability::CONTENT_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->restoreBlock($args->requireInt('revision_id', 1), $ctx),
                readOnly: false,
                destructive: true,
                idempotent: true
            ),
        ];
    }

    /**
     * Validates the "texts" argument and groups it by block: the last text given for a path wins.
     *
     * @return array<int, array<string, string>> block id => [path => text]
     *
     * @throws InvalidArgumentsException
     */
    public static function textsByBlock(mixed $texts): array
    {
        if (!is_array($texts) || !array_is_list($texts) || [] === $texts) {
            throw new InvalidArgumentsException(
                'Argument "texts" must be a non-empty array of {block_id, path, text} objects.',
                'Send the block_id and path exported by pb_export_texts, with the new text.'
            );
        }
        if (count($texts) > self::MAX_TEXTS) {
            throw new InvalidArgumentsException(
                sprintf('Argument "texts" cannot contain more than %d items.', self::MAX_TEXTS),
                'Split the texts into several calls. Nothing was written.'
            );
        }

        $byBlock = [];
        foreach ($texts as $index => $text) {
            $blockId = is_array($text) ? ($text['block_id'] ?? null) : null;
            if (is_string($blockId) && ctype_digit($blockId)) {
                $blockId = (int) $blockId;
            }
            $path = is_array($text) ? ($text['path'] ?? null) : null;
            $value = is_array($text) ? ($text['text'] ?? null) : null;
            if (!is_int($blockId) || $blockId <= 0 || !is_string($path) || '' === trim($path) || !is_string($value)) {
                throw new InvalidArgumentsException(
                    sprintf('texts[%d] must be an object {block_id: positive integer, path: string, text: string}.', $index),
                    'Fix that item and send the call again. Nothing was written.',
                    [sprintf('texts[%d]', $index) => 'Expected {block_id, path, text}.']
                );
            }
            $byBlock[$blockId][trim($path)] = $value;
        }

        return $byBlock;
    }

    /**
     * Zones to copy into the target language. A target zone counts as empty when it holds
     * nothing, or only the native description block PrettyBlocks adds on the first visit of the
     * page: the copies then go after it, without the source's own native block.
     *
     * @param array<string, list<string>> $source zone => block codes, source language
     * @param array<string, list<string>> $target zone => block codes, target language
     *
     * @return array{copy: array<string, array{blocks: int, skip: ?string}>, skipped: list<string>}
     */
    public static function copyPlan(array $source, array $target): array
    {
        $copy = [];
        $skipped = [];
        foreach ($source as $zone => $codes) {
            $zone = (string) $zone;
            $existing = $target[$zone] ?? [];
            $native = DynamicZones::nativeBlock($zone);
            $onlyNative = [] !== $existing && null !== $native && [] === array_diff($existing, [$native]);
            if ([] !== $existing && !$onlyNative) {
                $skipped[] = $zone;
                continue;
            }
            $skip = $onlyNative ? $native : null;
            $blocks = count(array_filter($codes, static fn (string $code): bool => $code !== $skip));
            if (0 === $blocks) {
                continue;
            }
            $copy[$zone] = ['blocks' => $blocks, 'skip' => $skip];
        }

        return ['copy' => $copy, 'skipped' => $skipped];
    }

    /**
     * Revisions of the block currently holding the id: those of another block type are left out.
     *
     * @return array<string, mixed>
     */
    private function listRevisions(int $blockId, AuthContext $ctx): array
    {
        $row = $this->blocks->find($ctx->idShop, $blockId);

        return [
            'block_id' => $blockId,
            'revisions' => $this->revisions->forBlock($ctx->idShop, $blockId, null === $row ? null : (string) $row['code']),
        ];
    }

    /**
     * @param array<int, array<string, string>> $byBlock
     *
     * @return array<string, mixed>
     */
    private function importTexts(array $byBlock, AuthContext $ctx): array
    {
        $written = [];
        $failed = [];
        foreach ($byBlock as $idBlock => $blockTexts) {
            try {
                $this->writeTexts($ctx->idShop, $idBlock, $blockTexts);
                $written[] = $idBlock;
            } catch (ToolException $e) {
                $failed[] = ['block_id' => $idBlock, 'error' => $e->getMessage()];
            } catch (\RuntimeException|\JsonException $e) {
                // Not the agent's fault (database, encoding): the details stay in the logs, they may hold server paths.
                $reference = bin2hex(random_bytes(4));
                $this->logger->error(sprintf('pb_import_texts: block write failed [ref %s]: %s', $reference, $e->getMessage()), [
                    'id_shop' => $ctx->idShop,
                    'id_block' => $idBlock,
                    'id_employee' => (int) $ctx->employee->id,
                    'file' => $e->getFile() . ':' . $e->getLine(),
                ], (int) $ctx->employee->id);
                $failed[] = ['block_id' => $idBlock, 'error' => sprintf('The block could not be saved because of an unexpected error (reference %s). It was left unchanged.', $reference)];
            }
        }
        $this->logger->info(sprintf('pb_import_texts: %d block(s) written, %d failed', count($written), count($failed)), [
            'tool' => 'pb_import_texts',
            'id_shop' => $ctx->idShop,
            'id_employee' => (int) $ctx->employee->id,
            'written_blocks' => implode(',', $written),
        ]);

        return ['written_blocks' => $written, 'failed_blocks' => $failed];
    }

    /**
     * @return array<string, mixed>
     */
    private function copyToLanguage(Args $args, AuthContext $ctx): array
    {
        $from = $this->languages->resolveIdLang($args->requireString('source_language', 12), $ctx->idShop, $ctx->idLang);
        $to = $this->languages->resolveIdLang($args->requireString('target_language', 12), $ctx->idShop, $ctx->idLang);
        if ($from === $to) {
            throw new InvalidArgumentsException('Source and target languages are the same.', 'Pass two different language ISO codes.');
        }
        $zoneSearch = $args->string('zone_search', null, 255);
        $dryRun = (bool) $args->bool('dry_run', self::COPY_DRY_RUN_DEFAULT);

        $plan = self::copyPlan(
            $this->blocks->zoneCodes($ctx->idShop, $from, $zoneSearch),
            $this->blocks->zoneCodes($ctx->idShop, $to, $zoneSearch)
        );
        $copiedZones = 0;
        $copiedBlocks = 0;
        foreach ($plan['copy'] as $zone => $copy) {
            ++$copiedZones;
            $copiedBlocks += $dryRun ? $copy['blocks'] : $this->blocks->copyZone($ctx->idShop, $zone, $from, $to, $copy['skip']);
        }
        $skipped = $plan['skipped'];
        if (!$dryRun) {
            $this->logger->info(sprintf('pb_copy_to_language: %d block(s) copied from lang %d to lang %d', $copiedBlocks, $from, $to), [
                'tool' => 'pb_copy_to_language',
                'id_shop' => $ctx->idShop,
                'id_employee' => (int) $ctx->employee->id,
                'id_lang_from' => $from,
                'id_lang_to' => $to,
            ]);
        }

        return [
            'dry_run' => $dryRun,
            'source_language' => $this->languages->isoCode($from, $ctx->idShop),
            'target_language' => $this->languages->isoCode($to, $ctx->idShop),
            'copied_zones' => $copiedZones,
            'copied_blocks' => $copiedBlocks,
            'skipped_zones_count' => count($skipped),
            'skipped_zones' => array_slice($skipped, 0, self::SKIPPED_ZONES_SHOWN),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function restoreBlock(int $revisionId, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $revision = $this->revisions->find($idShop, $revisionId);
        if (null === $revision) {
            throw new NotFoundException(sprintf('No revision %d on this shop.', $revisionId), 'List the revisions of a block with pb_list_revisions.');
        }
        $row = $this->blocks->find($idShop, $revision['id_prettyblocks']);
        $state = '' === $revision['state'] ? '[]' : $revision['state'];
        if (null === $row) {
            // Deleted since: recreated at the end of its zone, under its own id.
            if ('' === $revision['code'] || $revision['id_lang'] <= 0) {
                throw new ConflictException(
                    sprintf('Block %d no longer exists, and this revision is too old to recreate it.', $revision['id_prettyblocks']),
                    'Recreate the block with pb_add_block instead.'
                );
            }
            $this->blocks->insert(
                $idShop,
                $revision['id_lang'],
                $revision['zone_name'],
                $revision['code'],
                $revision['config'],
                $state,
                $revision['id_prettyblocks'],
                $revision['template'],
                $revision['default_params'],
                '' === $revision['name'] ? null : $revision['name']
            );
        } else {
            if ('' !== $revision['code'] && $revision['code'] !== (string) $row['code']) {
                throw new ConflictException(
                    sprintf(
                        'Revision %d belongs to a "%s" block, but block %d is now a "%s" block.',
                        $revisionId,
                        $revision['code'],
                        $revision['id_prettyblocks'],
                        (string) $row['code']
                    ),
                    'Pick a revision listed by pb_list_revisions for this block. Nothing was changed.'
                );
            }
            $this->revisions->snapshot($idShop, $row, 'pb_restore_block');
            if (!$this->blocks->updateContent($idShop, $revision['id_prettyblocks'], $revision['config'], $state, $revision['name'])) {
                throw new \RuntimeException('The block could not be restored.');
            }
        }
        $this->logger->info(sprintf('pb_restore_block: block %d restored to revision %d', $revision['id_prettyblocks'], $revisionId), [
            'tool' => 'pb_restore_block',
            'id_shop' => $idShop,
            'id_employee' => (int) $ctx->employee->id,
            'id_block' => $revision['id_prettyblocks'],
            'id_revision' => $revisionId,
        ]);

        $restored = $this->blocks->find($idShop, $revision['id_prettyblocks']);
        if (null === $restored) {
            throw new \RuntimeException('The block could not be restored.');
        }

        return $this->reader->present($restored, $this->catalog->get((string) $restored['code']));
    }

    /**
     * @param array<string, string> $texts
     *
     * @throws ToolException|\RuntimeException|\JsonException
     */
    private function writeTexts(int $idShop, int $idBlock, array $texts): void
    {
        $row = $this->blocks->find($idShop, $idBlock);
        if (null === $row) {
            throw new NotFoundException('No such block on this shop.');
        }
        $definition = $this->catalog->get((string) $row['code']);
        $patched = (new BlockPatcher(($this->sanitizerFor)($idShop)))->patchTexts($row['config'] ?? null, $row['state'] ?? null, $definition, $texts);

        // Read the result back the way the tools read it: a text that went in must come out.
        $after = $this->reader->present(['config' => $patched['config'], 'state' => $patched['state']] + $row, $definition);
        foreach ($texts as $path => $text) {
            if ('' !== trim(strip_tags($text)) && '' === $this->textAt($after, $path)) {
                throw new InvalidArgumentsException(sprintf('"%s" would not read back after the write.', $path));
            }
        }

        $this->revisions->snapshot($idShop, $row, 'pb_import_texts');
        if (!$this->blocks->updateContent($idShop, $idBlock, $patched['config'], $patched['state'])) {
            throw new \RuntimeException('The block could not be saved.');
        }
    }

    /**
     * @param array<string, mixed> $block a block as returned by BlockReader::present()
     */
    private function textAt(array $block, string $path): string
    {
        $value = $this->reader->valueAt($block, $path);
        if (is_array($value)) {
            $value = $value['text'] ?? '';
        }

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
