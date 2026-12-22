<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockCatalog;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockPatcher;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockReader;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockRepository;
use Mintfull\MintyMcpServer\PrettyBlocks\DynamicZones;
use Mintfull\MintyMcpServer\PrettyBlocks\EntityLookup;
use Mintfull\MintyMcpServer\PrettyBlocks\FieldValueWriter;
use Mintfull\MintyMcpServer\PrettyBlocks\MediaImporter;
use Mintfull\MintyMcpServer\PrettyBlocks\RevisionStore;
use Mintfull\MintyMcpServer\PrettyBlocks\TextSanitizer;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Tools that compose PrettyBlocks content: add, edit, move and delete blocks and their
 * items, links and media. Bound to the shop of the connection; every change keeps a revision.
 */
final class PrettyBlocksComposeTools implements ToolProviderInterface
{
    public const MAX_LINK_RESULTS = 50;
    public const MAX_ITEMS = 50;
    public const MAX_VALUES = 100;

    /** Right needed, on top of content.read, to list each kind of link target. */
    private const LINK_TARGET_RIGHTS = [
        'product' => Capability::PRODUCTS_READ,
        'category' => Capability::PRODUCTS_READ,
        'manufacturer' => Capability::PRODUCTS_READ,
        'cms' => Capability::CMS_READ,
    ];
    private const ZONE_PATTERN = '~^[A-Za-z0-9_-]{1,255}$~';
    private const VALUES_HELP = 'Plain values: text; HTML for "editor"; a choice key (or its label) for select / radio_group; a list of keys for multiselect; '
        . 'true/false for checkbox; a number for slider; YYYY-MM-DD for datepicker; "#rrggbb" for color; {"text": ..., "tag": "h2"} or a text for title; '
        . 'an entity id for selector (see pb_search_link_target); an http(s) URL for fileupload, copied onto the shop when it is elsewhere '
        . '(images and mp4/webm videos). pb_list_block_types gives the fields of each type.';

    /**
     * @param \Closure(int): TextSanitizer $sanitizerFor sanitizer of a shop (TextSanitizer::forShop in production)
     */
    public function __construct(
        private readonly BlockCatalog $catalog,
        private readonly BlockRepository $blocks,
        private readonly BlockReader $reader,
        private readonly RevisionStore $revisions,
        private readonly EntityLookup $entities,
        private readonly MediaImporter $media,
        private readonly \Closure $sanitizerFor,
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
            new RevisionStore(),
            new EntityLookup(),
            new MediaImporter(),
            static fn (int $idShop): TextSanitizer => TextSanitizer::forShop($idShop),
            new LanguageResolver(),
            $logger
        );
    }

    public function getTools(): array
    {
        $blockId = ['block_id' => Schema::id('Block id.')];

        return [
            new ToolDefinition(
                'pb_search_link_target',
                'PrettyBlocks: search a link target',
                'Find a product, category, CMS page or brand of this shop, to point a block at it: selector fields take its id, URL fields take its url. '
                . 'Products, categories and brands also need the right products.read; CMS pages need cms.read.',
                [
                    'kind' => Schema::enum(EntityLookup::KINDS, 'What to look for.'),
                    'query' => Schema::string('Words of the name (or the reference of a product), or an id.'),
                    'language' => PrettyBlocksReadTools::languageSchema(),
                    'limit' => Schema::integer(sprintf('Number of results (1-%d, default 20).', self::MAX_LINK_RESULTS), 1, self::MAX_LINK_RESULTS),
                ],
                ['kind', 'query'],
                Capability::CONTENT_READ,
                fn (Args $args, AuthContext $ctx): array => $this->searchLinkTarget($args, $ctx)
            ),
            new ToolDefinition(
                'pb_add_block',
                'PrettyBlocks: add a block',
                'Add a block to a zone, in one language (call it again for the other languages). Fields left out take the default of the block type. '
                . self::VALUES_HELP
                . ' In an empty product, category or CMS description zone, the block that shows the native description is added first, so that it stays visible.'
                . sprintf(' At most %d remote files (%d MB in all) are copied per call.', MediaImporter::MAX_FILES_PER_CALL, intdiv(MediaImporter::MAX_BYTES_PER_CALL, 1024 * 1024)),
                [
                    'zone' => Schema::string('Zone name, e.g. "displayHome" or "product-header-42" (see pb_list_zones).'),
                    'type' => Schema::string('Block type code (see pb_list_block_types).'),
                    'language' => PrettyBlocksReadTools::languageSchema(),
                    'position' => Schema::integer('1-based position in the zone. Omit it to add at the end.', 1),
                    'fields' => self::objectSchema('Values of the block fields, by field name.'),
                    'items' => [
                        'type' => 'array',
                        'maxItems' => self::MAX_ITEMS,
                        'description' => sprintf('Repeatable items, each with its values by field name (%d at most).', self::MAX_ITEMS),
                        'items' => ['type' => 'object', 'additionalProperties' => true],
                    ],
                ],
                ['zone', 'type'],
                Capability::CONTENT_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->withMedia(fn (): array => $this->addBlock($args, $ctx), 'pb_add_block', $ctx),
                readOnly: false,
                destructive: false,
                idempotent: false,
                openWorld: true
            ),
            new ToolDefinition(
                'pb_update_block',
                'PrettyBlocks: update a block',
                'Change some fields of a block; the others stay as they are. Paths are those of pb_get_block: "fields.<name>" or "items.<key>.<name>". '
                . self::VALUES_HELP
                . ' All values are written or none, and the block keeps a revision (pb_restore_block undoes it).',
                $blockId + ['values' => self::objectSchema('New value by field path.') + ['minProperties' => 1]],
                ['block_id', 'values'],
                Capability::CONTENT_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->withMedia(fn (): array => $this->updateBlock($args, $ctx), 'pb_update_block', $ctx),
                readOnly: false,
                destructive: true,
                idempotent: true,
                openWorld: true
            ),
            new ToolDefinition(
                'pb_delete_block',
                'PrettyBlocks: delete a block',
                'Delete a block from its zone, in its language only. Ask the user to confirm first. It can be brought back with pb_list_revisions and '
                . 'pb_restore_block. Deleting the native description block of a product, category or CMS zone hides that description while other blocks remain in the zone.',
                $blockId,
                ['block_id'],
                Capability::CONTENT_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->deleteBlock($args->requireInt('block_id', 1), $ctx),
                readOnly: false,
                destructive: true,
                idempotent: true
            ),
            new ToolDefinition(
                'pb_duplicate_block',
                'PrettyBlocks: duplicate a block',
                'Copy a block as it is (fields, items, media, links and its display settings such as spacing), in the same language, into the same zone '
                . 'or another one. Then change the copy with pb_update_block; pb_delete_block removes it.',
                $blockId + [
                    'zone' => Schema::string('Put the copy in this zone. Omit it to stay in the same zone.'),
                    'position' => Schema::integer('1-based position in the zone. Omit it to put the copy right after the original (or at the end of another zone).', 1),
                ],
                ['block_id'],
                Capability::CONTENT_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->duplicateBlock($args, $ctx),
                readOnly: false,
                destructive: false,
                idempotent: false
            ),
            new ToolDefinition(
                'pb_move_block',
                'PrettyBlocks: move a block',
                'Move a block within its zone, or to another zone of the same language.',
                $blockId + [
                    'position' => Schema::integer('1-based position in the zone.', 1),
                    'zone' => Schema::string('Move it to this zone. Omit it to stay in the same zone.'),
                ],
                ['block_id', 'position'],
                Capability::CONTENT_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->moveBlock($args, $ctx),
                readOnly: false,
                destructive: false,
                idempotent: true
            ),
            new ToolDefinition(
                'pb_add_item',
                'PrettyBlocks: add an item',
                'Add a repeatable item to a block (a slide, a card, a link...). ' . self::VALUES_HELP
                . ' With a position, the items are numbered again 1..n: use the keys returned.',
                $blockId + [
                    'fields' => self::objectSchema('Values of the new item by field name; the others take their default.'),
                    'position' => Schema::integer('1-based position among the items. Omit it to add at the end.', 1),
                ],
                ['block_id', 'fields'],
                Capability::CONTENT_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->withMedia(fn (): array => $this->addItem($args, $ctx), 'pb_add_item', $ctx),
                readOnly: false,
                destructive: false,
                idempotent: false,
                openWorld: true
            ),
            new ToolDefinition(
                'pb_remove_item',
                'PrettyBlocks: remove an item',
                'Remove a repeatable item from a block. The other items keep their keys. pb_restore_block undoes it.',
                $blockId + ['item_key' => Schema::string('Key of the item, as in pb_get_block.')],
                ['block_id', 'item_key'],
                Capability::CONTENT_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->removeItem($args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: true
            ),
            new ToolDefinition(
                'pb_move_item',
                'PrettyBlocks: move an item',
                'Move a repeatable item of a block. The items are then numbered again 1..n: use the keys returned.',
                $blockId + [
                    'item_key' => Schema::string('Key of the item, as in pb_get_block.'),
                    'position' => Schema::integer('1-based position among the items.', 1),
                ],
                ['block_id', 'item_key', 'position'],
                Capability::CONTENT_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->moveItem($args, $ctx),
                readOnly: false,
                destructive: false,
                idempotent: true
            ),
        ];
    }

    /**
     * A zone name made of letters, digits, "-" and "_", trimmed.
     *
     * @throws InvalidArgumentsException
     */
    public static function zoneName(string $zone): string
    {
        $zone = trim($zone);
        if (1 !== preg_match(self::ZONE_PATTERN, $zone)) {
            throw new InvalidArgumentsException('A zone name is made of letters, digits, "-" and "_".', 'Pick the zone name from pb_list_zones.');
        }

        return $zone;
    }

    /**
     * Ids in their new order: $idBlock inserted at the 1-based $position among the others.
     *
     * @param list<int> $others the other blocks of the zone, in order
     *
     * @return list<int>
     */
    public static function placed(array $others, int $idBlock, int $position): array
    {
        $others = array_values(array_filter($others, static fn (int $id): bool => $id !== $idBlock));
        array_splice($others, max(0, min(count($others), $position - 1)), 0, [$idBlock]);

        return $others;
    }

    /**
     * An object argument ({} or {"name": value}), as an array keyed by name.
     *
     * @return array<string, mixed>|null null when absent
     *
     * @throws InvalidArgumentsException
     */
    public static function objectArgument(Args $args, string $key, bool $required = false, bool $nonEmpty = false): ?array
    {
        if (!$args->has($key)) {
            if ($required) {
                throw new InvalidArgumentsException(sprintf('Argument "%s" is required.', $key));
            }

            return null;
        }
        $value = $args->raw($key);
        if (!is_array($value) || ([] !== $value && array_is_list($value))) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" must be an object keyed by name, e.g. {"title": "..."}.', $key));
        }
        if ($nonEmpty && [] === $value) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" must hold at least one value.', $key));
        }
        if (count($value) > self::MAX_VALUES) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" cannot hold more than %d values.', $key, self::MAX_VALUES), 'Split the change into several calls.');
        }

        return $value;
    }

    /**
     * The "items" argument: a list of objects.
     *
     * @return list<array<string, mixed>>|null
     *
     * @throws InvalidArgumentsException
     */
    public static function itemsArgument(Args $args): ?array
    {
        if (!$args->has('items')) {
            return null;
        }
        $items = $args->raw('items');
        if (!is_array($items) || !array_is_list($items)) {
            throw new InvalidArgumentsException('Argument "items" must be an array of objects keyed by field name.');
        }
        if (count($items) > self::MAX_ITEMS) {
            throw new InvalidArgumentsException(sprintf('Argument "items" cannot contain more than %d items.', self::MAX_ITEMS), 'Add the other items with pb_add_item.');
        }
        foreach ($items as $index => $item) {
            if (!is_array($item) || ([] !== $item && array_is_list($item))) {
                throw new InvalidArgumentsException(sprintf('items[%d] must be an object keyed by field name.', $index));
            }
            if (count($item) > self::MAX_VALUES) {
                throw new InvalidArgumentsException(sprintf('items[%d] cannot hold more than %d values.', $index, self::MAX_VALUES));
            }
        }

        return $items;
    }

    /**
     * Listing products (inactive ones and references included), categories, brands or CMS pages
     * needs the right that reads them, not only content.read.
     *
     * @throws ForbiddenException
     */
    public static function assertCanListLinkTarget(string $kind, AuthContext $ctx): void
    {
        $required = self::LINK_TARGET_RIGHTS[$kind] ?? null;
        if (null !== $required && !$ctx->can($required)) {
            throw new ForbiddenException(
                sprintf('Searching %s link targets needs the right "%s" (%s).', $kind, $required->value, $required->label()),
                'Ask an administrator to grant this right to the token and to your employee profile, or give the id yourself.'
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function objectSchema(string $description): array
    {
        return ['type' => 'object', 'description' => $description, 'maxProperties' => self::MAX_VALUES, 'additionalProperties' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function searchLinkTarget(Args $args, AuthContext $ctx): array
    {
        $kind = strtolower(trim($args->requireString('kind', 32)));
        if (!in_array($kind, EntityLookup::KINDS, true)) {
            throw new InvalidArgumentsException(sprintf('Unknown kind "%s".', $kind), sprintf('Use one of: %s.', implode(', ', EntityLookup::KINDS)));
        }
        self::assertCanListLinkTarget($kind, $ctx);
        if (!$args->has('query')) {
            throw new InvalidArgumentsException('Argument "query" is required.');
        }

        return ['results' => $this->entities->search(
            $kind,
            (string) $args->string('query', '', 255),
            $this->languages->resolveIdLang($args->string('language', null, 12), $ctx->idShop, $ctx->idLang),
            $ctx->idShop,
            (int) $args->int('limit', 20, 1, self::MAX_LINK_RESULTS)
        )];
    }

    /**
     * @return array<string, mixed>
     */
    private function addBlock(Args $args, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $zone = self::zoneName($args->requireString('zone', 255));
        $type = trim($args->requireString('type', 255));
        $idLang = $this->languages->resolveIdLang($args->string('language', null, 12), $idShop, $ctx->idLang);
        $position = $args->int('position', null, 1);
        $fields = self::objectArgument($args, 'fields') ?? [];
        $items = self::itemsArgument($args);
        $definition = $this->catalog->get($type);
        if ([] === $definition) {
            throw new NotFoundException(sprintf('Unknown block type "%s".', $type), 'List the block types with pb_list_block_types.');
        }

        $content = $this->patcher($idLang, $idShop)->newBlock($definition, $fields, $items);
        [$existing, $notes] = $this->prepareZone($idShop, $idLang, $zone, $type);
        $idBlock = $this->blocks->insert($idShop, $idLang, $zone, $type, $content['config'], $content['state']);
        // The block holds the imported media from now on: they must stay.
        $this->media->endBatch();
        if (null !== $position) {
            $this->blocks->arrange($idShop, $zone, self::placed($existing, $idBlock, $position));
        }
        $this->log($ctx, 'pb_add_block', sprintf('block %d (%s) added to %s, lang %d', $idBlock, $type, $zone, $idLang), $idBlock);

        return [
            'block' => $this->presentById($idShop, $idBlock),
            'zone_order' => $this->blocks->idsInZone($idShop, $idLang, $zone),
            'notes' => $notes,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function updateBlock(Args $args, AuthContext $ctx): array
    {
        $blockId = $args->requireInt('block_id', 1);
        $values = (array) self::objectArgument($args, 'values', true, true);
        [$row, $definition] = $this->load($ctx->idShop, $blockId);
        $patched = $this->patcher((int) $row['id_lang'], $ctx->idShop)->patchValues($row['config'] ?? null, $row['state'] ?? null, $definition, $values);
        $this->assertReadsBack($row, $definition, $patched, $values);
        $this->save($ctx, $row, $patched['config'], $patched['state'], 'pb_update_block');
        $this->media->endBatch();

        return ['block' => $this->presentById($ctx->idShop, $blockId)];
    }

    /**
     * @return array<string, mixed>
     */
    private function deleteBlock(int $blockId, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $row = $this->findBlock($idShop, $blockId);
        $this->revisions->snapshot($idShop, $row, 'pb_delete_block');
        if (!$this->blocks->delete($idShop, $blockId)) {
            throw new \RuntimeException('The block could not be deleted.');
        }
        $this->log($ctx, 'pb_delete_block', sprintf('block %d (%s) deleted from %s', $blockId, (string) $row['code'], (string) $row['zone_name']), $blockId);

        return [
            'deleted_block' => $blockId,
            'zone_order' => $this->blocks->idsInZone($idShop, (int) $row['id_lang'], (string) $row['zone_name']),
            'restore_with' => $this->revisions->forBlock($idShop, $blockId)[0] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function duplicateBlock(Args $args, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $blockId = $args->requireInt('block_id', 1);
        $zone = $args->string('zone', null, 255);
        $position = $args->int('position', null, 1);
        $row = $this->findBlock($idShop, $blockId);
        $idLang = (int) $row['id_lang'];
        $sameZone = null === $zone || '' === trim($zone) || trim($zone) === (string) $row['zone_name'];
        $target = $sameZone ? (string) $row['zone_name'] : self::zoneName((string) $zone);

        [$existing, $notes] = $this->prepareZone($idShop, $idLang, $target, (string) $row['code']);
        $idBlock = $this->blocks->insert(
            $idShop,
            $idLang,
            $target,
            (string) $row['code'],
            (string) ($row['config'] ?? '') ?: '[]',
            (string) ($row['state'] ?? ''),
            null,
            (string) ($row['template'] ?? ''),
            (string) ($row['default_params'] ?? ''),
            (string) ($row['name'] ?? '') ?: null
        );
        if (null === $position && $sameZone) {
            $position = (int) array_search($blockId, $existing, true) + 2;
        }
        if (null !== $position) {
            $this->blocks->arrange($idShop, $target, self::placed($existing, $idBlock, $position));
        }
        $this->log($ctx, 'pb_duplicate_block', sprintf('block %d duplicated as %d in %s, lang %d', $blockId, $idBlock, $target, $idLang), $idBlock);

        return [
            'block' => $this->presentById($idShop, $idBlock),
            'zone_order' => $this->blocks->idsInZone($idShop, $idLang, $target),
            'notes' => $notes,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function moveBlock(Args $args, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $blockId = $args->requireInt('block_id', 1);
        $position = $args->requireInt('position', 1);
        $zone = $args->string('zone', null, 255);
        $row = $this->findBlock($idShop, $blockId);
        $target = null === $zone || '' === trim($zone) ? (string) $row['zone_name'] : self::zoneName($zone);
        $idLang = (int) $row['id_lang'];
        $notes = [];
        if ($target === (string) $row['zone_name']) {
            $existing = $this->blocks->idsInZone($idShop, $idLang, $target);
        } else {
            // Moving into an empty description zone must not hide the native description.
            [$existing, $notes] = $this->prepareZone($idShop, $idLang, $target, (string) $row['code']);
        }
        $others = array_values(array_filter($existing, static fn (int $id): bool => $id !== $blockId));
        $this->blocks->arrange($idShop, $target, self::placed($others, $blockId, $position));
        $this->log($ctx, 'pb_move_block', sprintf('block %d moved to %s, position %d', $blockId, $target, $position), $blockId);

        return ['zone' => $target, 'zone_order' => $this->blocks->idsInZone($idShop, $idLang, $target), 'notes' => $notes];
    }

    /**
     * @return array<string, mixed>
     */
    private function addItem(Args $args, AuthContext $ctx): array
    {
        $blockId = $args->requireInt('block_id', 1);
        $fields = (array) self::objectArgument($args, 'fields', true);
        $position = $args->int('position', null, 1);
        [$row, $definition] = $this->load($ctx->idShop, $blockId);
        $added = $this->patcher((int) $row['id_lang'], $ctx->idShop)->addItem($row['state'] ?? null, $definition, $fields, $position);
        $this->save($ctx, $row, (string) ($row['config'] ?? '') ?: '[]', $added['state'], 'pb_add_item');
        $this->media->endBatch();

        return ['item_key' => $added['key'], 'block' => $this->presentById($ctx->idShop, $blockId)];
    }

    /**
     * @return array<string, mixed>
     */
    private function removeItem(Args $args, AuthContext $ctx): array
    {
        $blockId = $args->requireInt('block_id', 1);
        $itemKey = trim($args->requireString('item_key', 32));
        [$row] = $this->load($ctx->idShop, $blockId);
        $removed = (new BlockPatcher())->removeItem($row['state'] ?? null, $itemKey);
        $this->save($ctx, $row, (string) ($row['config'] ?? '') ?: '[]', $removed['state'], 'pb_remove_item');

        return ['block' => $this->presentById($ctx->idShop, $blockId)];
    }

    /**
     * @return array<string, mixed>
     */
    private function moveItem(Args $args, AuthContext $ctx): array
    {
        $blockId = $args->requireInt('block_id', 1);
        $itemKey = trim($args->requireString('item_key', 32));
        $position = $args->requireInt('position', 1);
        [$row] = $this->load($ctx->idShop, $blockId);
        $moved = (new BlockPatcher())->moveItem($row['state'] ?? null, $itemKey, $position);
        $this->save($ctx, $row, (string) ($row['config'] ?? '') ?: '[]', $moved['state'], 'pb_move_item');

        return ['item_key' => $moved['key'], 'block' => $this->presentById($ctx->idShop, $blockId)];
    }

    /**
     * Runs a tool that may import media within the per-call budget, and deletes the files it
     * imported when the block write does not happen.
     *
     * @param \Closure(): array<string, mixed> $work
     *
     * @return array<string, mixed>
     */
    private function withMedia(\Closure $work, string $tool, AuthContext $ctx): array
    {
        $this->media->startBatch();
        try {
            return $work();
        } catch (\Throwable $e) {
            $deleted = $this->media->discardBatch();
            if ($deleted > 0) {
                $this->logger->info(sprintf('%s: %d imported file(s) deleted, the block was not written', $tool, $deleted), [
                    'tool' => $tool,
                    'id_shop' => $ctx->idShop,
                    'id_employee' => (int) $ctx->employee->id,
                ]);
            }

            throw $e;
        }
    }

    /**
     * Blocks already in the zone, after adding the native description block an empty
     * dynamic zone needs to keep showing it.
     *
     * @return array{list<int>, list<string>} block ids in order, notes for the agent
     */
    private function prepareZone(int $idShop, int $idLang, string $zone, string $type): array
    {
        $notes = [];
        $existing = $this->blocks->idsInZone($idShop, $idLang, $zone);
        $native = DynamicZones::nativeBlock($zone);
        if ([] === $existing && null !== $native && $native !== $type) {
            $existing[] = $this->blocks->insert($idShop, $idLang, $zone, $native, '[]', '{"1":{}}');
            $notes[] = sprintf('The native description block (%s) was added first, so that it stays visible.', $native);
        }
        if (null === $native && !$this->blocks->zoneUsed($idShop, $zone)) {
            $notes[] = 'This zone held no block yet: check that the theme displays it.';
        }

        return [$existing, $notes];
    }

    /**
     * Writer bound to the language of the block: selectors are labelled in it.
     */
    private function patcher(int $idLang, int $idShop): BlockPatcher
    {
        $sanitizer = ($this->sanitizerFor)($idShop);

        return new BlockPatcher($sanitizer, new FieldValueWriter(
            $sanitizer,
            fn (string $collection, int $id): ?string => $this->entities->name($collection, $id, $idLang, $idShop),
            fn (string $url, array $declaration): string => $this->media->import($url, $declaration, $idShop)
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function findBlock(int $idShop, int $blockId): array
    {
        $row = $this->blocks->find($idShop, $blockId);
        if (null === $row) {
            throw new NotFoundException(sprintf('No block %d on this shop.', $blockId), 'Find the block ids with pb_list_zones and pb_get_zone.');
        }

        return $row;
    }

    /**
     * @return array{array<string, mixed>, array<string, mixed>} the block row and its type definition
     */
    private function load(int $idShop, int $blockId): array
    {
        $row = $this->findBlock($idShop, $blockId);
        $definition = $this->catalog->get((string) $row['code']);
        if ([] === $definition) {
            throw new ConflictException(
                'The type of this block is no longer registered on the shop: it cannot be edited.',
                'Enable the module that provides this block type again, or delete the block with pb_delete_block.'
            );
        }

        return [$row, $definition];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function save(AuthContext $ctx, array $row, string $config, string $state, string $tool): void
    {
        $idBlock = (int) $row['id_prettyblocks'];
        $this->revisions->snapshot($ctx->idShop, $row, $tool);
        if (!$this->blocks->updateContent($ctx->idShop, $idBlock, $config, $state)) {
            throw new \RuntimeException('The block could not be saved.');
        }
        $this->log($ctx, $tool, sprintf('block %d updated', $idBlock), $idBlock);
    }

    /**
     * A value that went in must come out the way the tools read the block.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $definition
     * @param array{config: string, state: string} $patched
     * @param array<string, mixed> $values
     */
    private function assertReadsBack(array $row, array $definition, array $patched, array $values): void
    {
        $after = $this->reader->present(['config' => $patched['config'], 'state' => $patched['state']] + $row, $definition);
        foreach ($values as $path => $value) {
            if (self::isEmpty($value)) {
                continue;
            }
            $read = $this->reader->valueAt($after, (string) $path);
            if (is_array($read) && array_key_exists('text', $read)) {
                $read = $read['text'];
            }
            if (null === $read || '' === $read || [] === $read) {
                throw new InvalidArgumentsException(sprintf('"%s" would not read back after the write.', $path), 'Nothing was saved. Check the value against pb_list_block_types.');
            }
        }
    }

    private static function isEmpty(mixed $value): bool
    {
        return null === $value || false === $value || '' === $value || [] === $value || 0 === $value
            || (is_string($value) && '' === trim(strip_tags($value)));
    }

    /**
     * @return array<string, mixed>
     */
    private function presentById(int $idShop, int $idBlock): array
    {
        $row = $this->blocks->find($idShop, $idBlock);
        if (null === $row) {
            throw new \RuntimeException(sprintf('Block %d cannot be read back.', $idBlock));
        }

        return [
            'language' => $this->languages->isoCode((int) $row['id_lang'], $idShop),
            'language_id' => (int) $row['id_lang'],
        ] + $this->reader->present($row, $this->catalog->get((string) $row['code']));
    }

    private function log(AuthContext $ctx, string $tool, string $message, int $idBlock): void
    {
        $this->logger->info($tool . ': ' . $message, [
            'tool' => $tool,
            'id_shop' => $ctx->idShop,
            'id_employee' => (int) $ctx->employee->id,
            'id_block' => $idBlock,
        ]);
    }
}
