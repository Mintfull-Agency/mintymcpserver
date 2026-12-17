<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Catalog\ProductDuplicationGateway;
use Mintfull\MintyMcpServer\Catalog\ProductDuplicationRepository;
use Mintfull\MintyMcpServer\Catalog\ProductDuplicator;
use Mintfull\MintyMcpServer\CatalogStructure\ShopLinks;
use Mintfull\MintyMcpServer\CatalogStructure\ShopScope;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\DryRun;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * product_duplicate: the "Duplicate" action of the product list of the back office.
 */
final class ProductDuplicateTools implements ToolProviderInterface
{
    public function __construct(
        private readonly ProductDuplicator $duplicator,
        private readonly LanguageResolver $languages,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $languages = new LanguageResolver();

        return new self(new ProductDuplicator(
            new ProductDuplicationRepository($db),
            new ProductDuplicationGateway($logger, $db),
            new ShopScope(new ShopLinks($db)),
            $languages
        ), $languages);
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'product_duplicate',
                'Duplicate a product',
                'Copies a product as the "Duplicate" action of the back office does: texts, prices, categories, combinations (always copied, '
                . 'the core has no option to leave them out), the images this shop shows, specific prices, features, attachments, related products, tags, '
                . 'customization fields, carriers, suppliers, pack items and the file of a virtual product. The copy is always created DISABLED, '
                . 'on this shop only, named "copy of <name>" in each language unless name is given, and without stock. '
                . 'The reference, EAN-13, UPC, ISBN and MPN of the product and its combinations are kept: warnings lists those that will exist twice. '
                . 'Runs as a dry run by default: show the user what will be copied and the warnings, then call again with dry_run=false once they confirm. '
                . 'change_revert deletes the copy.',
                [
                    'id_product' => Schema::id('Product to copy (see products_search).'),
                    'name' => Schema::translatable(sprintf(
                        'Name of the copy (%d characters maximum): a plain string for every language, or an object such as {"fr": "...", "en": "..."}. '
                        . 'Languages left out get "copy of <name>", as in the back office. The friendly URL follows the name.',
                        ProductDuplicator::NAME_MAX_LENGTH
                    )),
                    'with_images' => Schema::boolean('Copy the images too (default true). false: the copy and its combinations have no image.'),
                    'dry_run' => Schema::boolean(DryRun::SCHEMA_DEFAULT_TRUE, true),
                    'language' => Schema::language(),
                ],
                ['id_product'],
                Capability::PRODUCTS_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->duplicate($args, $ctx),
                readOnly: false,
                destructive: false,
                idempotent: false
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function duplicate(Args $args, AuthContext $ctx): array
    {
        $names = null;
        if ($args->has('name')) {
            $defaultIdLang = (int) \Configuration::get('PS_LANG_DEFAULT', null, null, $ctx->idShop);
            $names = $this->languages->toLangValues($args->raw('name'), 'name', $ctx->idShop, $defaultIdLang, true, ProductDuplicator::NAME_MAX_LENGTH);
        }

        return $this->duplicator->duplicate(
            $args->requireInt('id_product', 1),
            $names,
            (bool) $args->bool('with_images', true),
            (bool) $args->bool('dry_run', true),
            $ctx->idShop,
            $this->languages->resolveIdLang($args->string('language', null, 5), $ctx->idShop, $ctx->idLang),
            $ctx->employee
        );
    }
}
