<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockCatalog;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockReader;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockRepository;
use Mintfull\MintyMcpServer\PrettyBlocks\BlockTypePresenter;
use Mintfull\MintyMcpServer\PrettyBlocks\ShopDescriber;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Translation\TranslationGuidelines;

/**
 * Read-only tools on PrettyBlocks content. Everything is bound to the shop of the connection.
 * Registered only when PrettyBlocks is installed and enabled (BlockCatalog::isAvailable()).
 */
final class PrettyBlocksReadTools implements ToolProviderInterface
{
    public const MAX_PAGE = 200;

    public function __construct(
        private readonly BlockCatalog $catalog,
        private readonly BlockRepository $blocks,
        private readonly BlockReader $reader,
        private readonly BlockTypePresenter $types,
        private readonly TranslationGuidelines $guidelines,
        private readonly LanguageResolver $languages,
        private readonly ShopDescriber $shops,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $languages = new LanguageResolver();

        return new self(
            new BlockCatalog(),
            new BlockRepository(),
            new BlockReader(),
            new BlockTypePresenter(),
            new TranslationGuidelines(),
            $languages,
            new ShopDescriber($languages)
        );
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'pb_list_block_types',
                'PrettyBlocks: list block types',
                'List the PrettyBlocks block types available on this shop. Pass a type code to get its fields: name, kind '
                . '(text, editor, select, selector, fileupload...), allowed choices, and the fields of its repeatable items.',
                ['type' => Schema::string('Block type code (e.g. "minty_hero"). Omit it to list every type.')],
                [],
                Capability::CONTENT_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listBlockTypes($args->string('type', null, 255))
            ),
            new ToolDefinition(
                'pb_list_zones',
                'PrettyBlocks: list zones',
                'List the zones of this shop that hold PrettyBlocks blocks in a language, with their block count. A zone is a slot of a page: '
                . '"displayHome" is the home page, "displayFooter" the footer, and page-specific zones end with the id of the product, '
                . 'category or CMS page (e.g. "product-header-5747", "category-bottom-12", "cms-description-4").',
                [
                    'language' => self::languageSchema(),
                    'search' => Schema::string('Keep the zones whose name contains this text, e.g. "product-header-" or "-5747".'),
                    'limit' => Schema::integer(sprintf('Page size (1-%d, default 100).', self::MAX_PAGE), 1, self::MAX_PAGE),
                    'offset' => Schema::integer('Number of zones to skip.', 0),
                ],
                [],
                Capability::CONTENT_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listZones($args, $ctx)
            ),
            new ToolDefinition(
                'pb_get_zone',
                'PrettyBlocks: read a zone',
                'Read every block of a zone in display order, with the value of each field and of each repeatable item.',
                [
                    'zone' => Schema::string('Exact zone name, as returned by pb_list_zones.'),
                    'language' => self::languageSchema(),
                ],
                ['zone'],
                Capability::CONTENT_READ,
                fn (Args $args, AuthContext $ctx): array => $this->getZone($args, $ctx)
            ),
            new ToolDefinition(
                'pb_get_block',
                'PrettyBlocks: read a block',
                'Read one block: its type, zone, language, the value of each field and of each repeatable item.',
                ['block_id' => Schema::id('Block id, as returned by pb_get_zone or pb_export_texts.')],
                ['block_id'],
                Capability::CONTENT_READ,
                fn (Args $args, AuthContext $ctx): array => $this->getBlock($args->requireInt('block_id', 1), $ctx)
            ),
            new ToolDefinition(
                'pb_export_texts',
                'PrettyBlocks: export texts',
                'Export the translatable texts of the PrettyBlocks blocks of a language as a flat list: block id, field path '
                . '("fields.title", "items.2.text"), field label, kind and text. "editor" texts are HTML: keep the tags. '
                . 'URLs, numbers and empty fields are left out. Paginated by block: call again with next_offset until it is null. '
                . 'When translating, follow translation_guidelines.',
                [
                    'language' => self::languageSchema(),
                    'zone_search' => Schema::string('Keep the zones whose name contains this text. Omit it to export the whole shop.'),
                    'limit' => Schema::integer(sprintf('Number of blocks per page (1-%d, default 50).', self::MAX_PAGE), 1, self::MAX_PAGE),
                    'offset' => Schema::integer('Number of blocks to skip.', 0),
                ],
                [],
                Capability::CONTENT_READ,
                fn (Args $args, AuthContext $ctx): array => $this->exportTexts($args, $ctx)
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function languageSchema(): array
    {
        return Schema::string('Language ISO code (e.g. "fr"). Defaults to the shop default language.');
    }

    /**
     * @return array<string, mixed>
     */
    private function listBlockTypes(?string $type): array
    {
        if (null !== $type && '' !== $type) {
            $definition = $this->catalog->get($type);
            if ([] === $definition) {
                throw new NotFoundException(
                    sprintf('Unknown block type "%s".', $type),
                    'Call pb_list_block_types without a type to list them.'
                );
            }

            return $this->types->detail($definition);
        }

        return ['block_types' => array_values(array_map([$this->types, 'summary'], $this->catalog->all()))];
    }

    /**
     * @return array<string, mixed>
     */
    private function listZones(Args $args, AuthContext $ctx): array
    {
        $idLang = $this->idLang($args, $ctx, 'language');
        $search = $args->string('search', null, 255);
        $limit = (int) $args->int('limit', 100, 1, self::MAX_PAGE);
        $offset = $args->offset();
        $total = $this->blocks->countZones($ctx->idShop, $idLang, $search);

        return $this->shops->describe($ctx->idShop) + [
            'language' => $this->languages->isoCode($idLang, $ctx->idShop),
            'language_id' => $idLang,
            'total' => $total,
            'next_offset' => $offset + $limit < $total ? $offset + $limit : null,
            'zones' => $this->blocks->zones($ctx->idShop, $idLang, $search, $limit, $offset),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getZone(Args $args, AuthContext $ctx): array
    {
        $zone = $args->requireString('zone', 255);
        $idLang = $this->idLang($args, $ctx, 'language');
        $rows = $this->blocks->byZone($ctx->idShop, $idLang, $zone);

        return [
            'zone' => $zone,
            'language' => $this->languages->isoCode($idLang, $ctx->idShop),
            'language_id' => $idLang,
            'blocks' => array_map([$this, 'present'], $rows),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getBlock(int $blockId, AuthContext $ctx): array
    {
        $row = $this->blocks->find($ctx->idShop, $blockId);
        if (null === $row) {
            throw new NotFoundException(sprintf('No block %d on this shop.', $blockId), 'Find the block ids with pb_list_zones and pb_get_zone.');
        }

        return [
            'language' => $this->languages->isoCode((int) $row['id_lang'], $ctx->idShop),
            'language_id' => (int) $row['id_lang'],
        ] + $this->present($row);
    }

    /**
     * @return array<string, mixed>
     */
    private function exportTexts(Args $args, AuthContext $ctx): array
    {
        $idLang = $this->idLang($args, $ctx, 'language');
        $zoneSearch = $args->string('zone_search', null, 255);
        $limit = (int) $args->int('limit', 50, 1, self::MAX_PAGE);
        $offset = $args->offset();
        $total = $this->blocks->count($ctx->idShop, $idLang, $zoneSearch);

        $texts = [];
        foreach ($this->blocks->page($ctx->idShop, $idLang, $zoneSearch, $limit, $offset) as $row) {
            $zone = (string) $row['zone_name'];
            foreach ($this->reader->texts($row, $this->catalog->get((string) $row['code'])) as $text) {
                $texts[] = ['zone' => $zone, 'block_type' => (string) $row['code']] + $text;
            }
        }

        return $this->shops->describe($ctx->idShop) + [
            'translation_guidelines' => $this->guidelines->get($ctx->idShop),
            'language' => $this->languages->isoCode($idLang, $ctx->idShop),
            'language_id' => $idLang,
            'total_blocks' => $total,
            'next_offset' => $offset + $limit < $total ? $offset + $limit : null,
            'texts' => $texts,
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        return $this->reader->present($row, $this->catalog->get((string) $row['code']));
    }

    private function idLang(Args $args, AuthContext $ctx, string $key): int
    {
        return $this->languages->resolveIdLang($args->string($key, null, 12), $ctx->idShop, $ctx->idLang);
    }
}
