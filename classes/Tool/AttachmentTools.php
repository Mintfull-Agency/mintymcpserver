<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\CatalogStructure\AttachmentRepository;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Product attachments (Catalog > Files): the files offered for download on product pages.
 */
final class AttachmentTools implements ToolProviderInterface
{
    private const PRODUCTS_PER_FILE = 20;

    public function __construct(
        private readonly AttachmentRepository $attachments,
        private readonly LanguageResolver $languages,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(new AttachmentRepository($db), new LanguageResolver());
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'attachments_list',
                'Files: list product attachments',
                'Files offered for download on product pages (Catalog > Files): name, description, file name, type, size, and the products of this shop '
                . 'that offer each one (the first 20, with their count).',
                [
                    'query' => Schema::string('Filter on the name or the file name.'),
                    'product_id' => Schema::id('Only the files of this product.'),
                    'language' => Schema::language(),
                ] + Schema::pagination(50, 200),
                [],
                Capability::ATTACHMENTS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listAttachments($args, $ctx)
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listAttachments(Args $args, AuthContext $ctx): array
    {
        $idLang = $this->languages->resolveIdLang($args->string('language'), $ctx->idShop, $ctx->idLang);
        $query = $args->string('query', null, 128);
        $idProduct = $args->int('product_id', null, 1);
        $files = $this->attachments->attachments($ctx->idShop, $idLang, $query, $idProduct, $args->limit(50, 200), $args->offset());
        $products = $this->attachments->products(
            array_map(static fn (array $file): int => $file['id_attachment'], $files),
            $ctx->idShop,
            $idLang,
            self::PRODUCTS_PER_FILE
        );
        foreach ($files as $i => $file) {
            $files[$i]['products'] = $products[$file['id_attachment']] ?? [];
        }

        return [
            'attachments' => $files,
            'total' => $this->attachments->attachmentsCount($idLang, $query, $idProduct),
            'language' => $this->languages->isoCode($idLang, $ctx->idShop),
        ];
    }
}
