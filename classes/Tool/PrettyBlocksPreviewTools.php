<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockCatalog;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockPatcher;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockRepository;
use Mintfull\MintyMcpServer\PrettyBlocks\DynamicZones;
use Mintfull\MintyMcpServer\PrettyBlocks\EntityLookup;
use Mintfull\MintyMcpServer\PrettyBlocks\FieldValueWriter;
use Mintfull\MintyMcpServer\PrettyBlocks\PreviewStore;
use Mintfull\MintyMcpServer\PrettyBlocks\TextSanitizer;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * pb_preview: shows a PrettyBlocks zone as it would be after some changes, without writing them.
 *
 * The changes are applied to a copy of the zone, saved as a draft (PreviewStore) and rendered by the
 * "preview" front controller with the shop theme. The shop itself is left untouched: the agent
 * makes the real change afterwards with pb_update_block, pb_add_block or pb_delete_block.
 */
final class PrettyBlocksPreviewTools implements ToolProviderInterface
{
    public const MAX_CHANGES = 20;
    public const ACTIONS = ['update', 'add', 'remove'];
    /** Id of the first added block in a draft: distinct for each, as scripts may rely on it, and far above the real ones. */
    private const ADDED_BLOCK_ID = 2_000_000_000;
    /** Keys of a block row kept in a draft: what the renderer needs, nothing else. */
    private const DRAFT_KEYS = ['id_prettyblocks', 'instance_id', 'code', 'name', 'template', 'default_params', 'config', 'state'];

    /**
     * @param \Closure(int): TextSanitizer $sanitizerFor sanitizer of a shop (TextSanitizer::forShop in production)
     * @param \Closure(string, int, int): string $previewUrl URL of the preview page, given the key, the language and the shop
     */
    public function __construct(
        private readonly BlockCatalog $catalog,
        private readonly BlockRepository $blocks,
        private readonly EntityLookup $entities,
        private readonly PreviewStore $previews,
        private readonly \Closure $sanitizerFor,
        private readonly \Closure $previewUrl,
        private readonly LanguageResolver $languages,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(
            new BlockCatalog(),
            new BlockRepository(),
            new EntityLookup(),
            new PreviewStore(),
            static fn (int $idShop): TextSanitizer => TextSanitizer::forShop($idShop),
            static fn (string $key, int $idLang, int $idShop): string => (string) \Context::getContext()->link->getModuleLink(
                'mintymcpserver',
                'preview',
                ['key' => $key],
                true,
                $idLang,
                $idShop
            ),
            new LanguageResolver(),
            $logger
        );
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'pb_preview',
                'PrettyBlocks: preview changes',
                'Show a zone as it would look after some changes, WITHOUT changing the shop: returns a link to a page of the shop theme that '
                . 'renders the zone with the changes applied. Use it before a visual change the user wants to see first, then make the change '
                . 'with pb_update_block, pb_add_block or pb_delete_block and the same values. Give the link to the user; if you have a browser, '
                . 'you may open it and take a screenshot. Only this zone is rendered, inside the header and footer of the shop. '
                . sprintf('The link works for %d minutes, for anyone who has it: share it only with the user. ', intdiv(PreviewStore::LIFETIME_SECONDS, 60))
                . 'Remote images and videos are shown from their address; they are copied onto the shop only by the real write. '
                . 'Values: as in pb_update_block (paths "fields.<name>" or "items.<key>.<name>") and pb_add_block (fields by name, items).',
                [
                    'zone' => Schema::string('Zone name, e.g. "displayHome" (see pb_list_zones).'),
                    'language' => PrettyBlocksReadTools::languageSchema(),
                    'changes' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'maxItems' => self::MAX_CHANGES,
                        'description' => sprintf('Changes to apply to the zone, in order (%d at most).', self::MAX_CHANGES),
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'action' => Schema::enum(self::ACTIONS, '"update" a block, "add" a block, or "remove" a block from the preview.'),
                                'block_id' => Schema::id('update, remove: id of a block of this zone and language.'),
                                'values' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'update: new value by field path.'],
                                'type' => Schema::string('add: block type code (see pb_list_block_types).'),
                                'fields' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'add: values of the block fields, by field name.'],
                                'items' => [
                                    'type' => 'array',
                                    'maxItems' => PrettyBlocksComposeTools::MAX_ITEMS,
                                    'description' => 'add: repeatable items, each with its values by field name.',
                                    'items' => ['type' => 'object', 'additionalProperties' => true],
                                ],
                                'position' => Schema::integer('add: 1-based position in the zone. Omit it to add at the end.', 1),
                            ],
                            'required' => ['action'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                ['zone', 'changes'],
                Capability::CONTENT_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->preview($args, $ctx),
                readOnly: true
            ),
        ];
    }

    /**
     * Validates the "changes" argument.
     *
     * @return list<array{action: string, args: Args}>
     *
     * @throws InvalidArgumentsException
     */
    public static function changes(mixed $changes): array
    {
        if (!is_array($changes) || !array_is_list($changes) || [] === $changes) {
            throw new InvalidArgumentsException(
                'Argument "changes" must be a non-empty array of {action, ...} objects.',
                'Send at least one change: {"action": "update", "block_id": 12, "values": {"fields.title": "..."}}.'
            );
        }
        if (count($changes) > self::MAX_CHANGES) {
            throw new InvalidArgumentsException(sprintf('Argument "changes" cannot contain more than %d items.', self::MAX_CHANGES));
        }

        $valid = [];
        foreach ($changes as $index => $change) {
            $field = sprintf('changes[%d]', $index);
            $action = is_array($change) ? ($change['action'] ?? null) : null;
            if (!is_string($action) || !in_array($action, self::ACTIONS, true)) {
                throw new InvalidArgumentsException(
                    sprintf('%s.action must be one of: %s.', $field, implode(', ', self::ACTIONS)),
                    null,
                    [$field . '.action' => 'Expected update, add or remove.']
                );
            }
            /** @var array<string, mixed> $change */
            $args = new Args($change);
            try {
                if ('add' === $action) {
                    $args->requireString('type', 255);
                    PrettyBlocksComposeTools::objectArgument($args, 'fields');
                    PrettyBlocksComposeTools::itemsArgument($args);
                    $args->int('position', null, 1);
                } else {
                    $args->requireInt('block_id', 1);
                    if ('update' === $action) {
                        PrettyBlocksComposeTools::objectArgument($args, 'values', true, true);
                    }
                }
            } catch (InvalidArgumentsException $e) {
                throw new InvalidArgumentsException($field . ': ' . $e->getMessage(), 'Fix that change and call pb_preview again. Nothing was saved.');
            }
            $valid[] = ['action' => $action, 'args' => $args];
        }

        return $valid;
    }

    /**
     * Inserts a block at a 1-based position of the zone, or at its end.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $row
     *
     * @return list<array<string, mixed>>
     */
    public static function insertAt(array $rows, array $row, ?int $position): array
    {
        $index = null === $position ? count($rows) : max(0, min(count($rows), $position - 1));
        array_splice($rows, $index, 0, [$row]);

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function preview(Args $args, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $zone = PrettyBlocksComposeTools::zoneName($args->requireString('zone', 255));
        $idLang = $this->languages->resolveIdLang($args->string('language', null, 12), $idShop, $ctx->idLang);
        $changes = self::changes($args->raw('changes'));

        $rows = $this->blocks->byZone($idShop, $idLang, $zone);
        $notes = [];
        $patcher = $this->patcher($idLang, $idShop);
        $changed = [];
        foreach ($changes as $index => $change) {
            $changeArgs = $change['args'];
            if ('add' === $change['action']) {
                $type = trim($changeArgs->requireString('type', 255));
                $definition = $this->catalog->get($type);
                if ([] === $definition) {
                    throw new NotFoundException(sprintf('changes[%d]: unknown block type "%s".', $index, $type), 'List the block types with pb_list_block_types.');
                }
                $native = DynamicZones::nativeBlock($zone);
                if ([] === $rows && null !== $native && $native !== $type) {
                    // As pb_add_block does: an empty description zone keeps showing the native description.
                    $rows[] = ['id_prettyblocks' => 0, 'instance_id' => 'preview-native', 'code' => $native, 'name' => $native, 'config' => '[]', 'state' => '{"1":{}}'];
                    $notes[] = sprintf('The native description block (%s) is shown first, as pb_add_block would add it.', $native);
                }
                $content = $patcher->newBlock(
                    $definition,
                    PrettyBlocksComposeTools::objectArgument($changeArgs, 'fields') ?? [],
                    PrettyBlocksComposeTools::itemsArgument($changeArgs)
                );
                $rows = self::insertAt($rows, [
                    'id_prettyblocks' => 0,
                    'instance_id' => sprintf('preview-%d', $index),
                    'code' => $type,
                    'name' => $type,
                    'config' => $content['config'],
                    'state' => $content['state'],
                ], $changeArgs->int('position', null, 1));
                $changed[] = sprintf('added a "%s" block', $type);
                continue;
            }

            $blockId = $changeArgs->requireInt('block_id', 1);
            $at = $this->indexOf($rows, $blockId);
            if (null === $at) {
                throw new NotFoundException(
                    sprintf('changes[%d]: block %d is not in zone "%s" in this language.', $index, $blockId, $zone),
                    'Read the blocks of the zone with pb_get_zone.'
                );
            }
            if ('remove' === $change['action']) {
                array_splice($rows, $at, 1);
                $changed[] = sprintf('removed block %d', $blockId);
                continue;
            }
            $row = $rows[$at];
            $definition = $this->catalog->get((string) $row['code']);
            if ([] === $definition) {
                throw new ConflictException(sprintf('changes[%d]: the type of block %d is no longer registered on the shop.', $index, $blockId));
            }
            $patched = $patcher->patchValues(
                $row['config'] ?? null,
                $row['state'] ?? null,
                $definition,
                (array) PrettyBlocksComposeTools::objectArgument($changeArgs, 'values', true, true)
            );
            $rows[$at] = ['config' => $patched['config'], 'state' => $patched['state']] + $row;
            $changed[] = sprintf('updated block %d', $blockId);
        }
        if ([] === $rows) {
            $notes[] = 'The zone is empty after these changes: the preview page shows no block.';
        }

        $added = self::ADDED_BLOCK_ID;
        $draft = array_map(static function (array $row) use (&$added): array {
            $block = [];
            foreach (self::DRAFT_KEYS as $key) {
                $block[$key] = 'id_prettyblocks' === $key ? (int) ($row[$key] ?? 0) : (string) ($row[$key] ?? '');
            }
            if (0 === $block['id_prettyblocks']) {
                $block['id_prettyblocks'] = $added++;
            }

            return $block;
        }, $rows);
        $saved = $this->previews->save($idShop, $idLang, (int) $ctx->employee->id, $ctx->token->id, $zone, $draft);
        $this->logger->info(sprintf('pb_preview: draft of %s, lang %d (%s)', $zone, $idLang, implode(', ', $changed)), [
            'tool' => 'pb_preview',
            'id_shop' => $idShop,
            'id_employee' => (int) $ctx->employee->id,
        ]);

        return [
            'preview_url' => ($this->previewUrl)($saved['key'], $idLang, $idShop),
            'expires_at' => $saved['expires_at']->format(\DateTimeInterface::ATOM),
            'zone' => $zone,
            'language' => $this->languages->isoCode($idLang, $idShop),
            'changes' => $changed,
            'blocks_in_preview' => count($draft),
            'notes' => $notes,
            'shop_changed' => false,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function indexOf(array $rows, int $blockId): ?int
    {
        foreach ($rows as $index => $row) {
            if ((int) ($row['id_prettyblocks'] ?? 0) === $blockId) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Writer bound to the language of the zone. Media URLs are kept as given: nothing is copied onto the shop.
     */
    private function patcher(int $idLang, int $idShop): BlockPatcher
    {
        $sanitizer = ($this->sanitizerFor)($idShop);

        return new BlockPatcher($sanitizer, new FieldValueWriter(
            $sanitizer,
            fn (string $collection, int $id): ?string => $this->entities->name($collection, $id, $idLang, $idShop)
        ));
    }
}
