<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Catalog\OutOfStock;
use Mintfull\MintyMcpServer\Catalog\ProductRedirect;
use Mintfull\MintyMcpServer\Catalog\ProductTypeSwitch;
use Mintfull\MintyMcpServer\Catalog\TagList;
use Mintfull\MintyMcpServer\Dto\ProductChanges;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Pricing\GuardedCall;
use Mintfull\MintyMcpServer\Pricing\PriceGuard;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Service\ProductService;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\DryRun;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Support\ScriptUrl;

final class ProductTools implements ToolProviderInterface
{
    /**
     * Scalar arguments => [Product property, type].
     */
    private const SCALAR_FIELDS = [
        'reference' => ['reference', 'string'],
        'ean13' => ['ean13', 'string'],
        'isbn' => ['isbn', 'string'],
        'mpn' => ['mpn', 'string'],
        'upc' => ['upc', 'string'],
        'price_tax_excl' => ['price', 'price'],
        'wholesale_price' => ['wholesale_price', 'price'],
        'ecotax_tax_excl' => ['ecotax', 'price'],
        'unit_price_tax_excl' => ['unit_price', 'price'],
        'unity' => ['unity', 'string'],
        'on_sale' => ['on_sale', 'bool'],
        'low_stock_alert' => ['low_stock_alert', 'bool'],
        'available_date' => ['available_date', 'date'],
        'weight' => ['weight', 'dimension'],
        'width' => ['width', 'dimension'],
        'height' => ['height', 'dimension'],
        'depth' => ['depth', 'dimension'],
        'active' => ['active', 'bool'],
        'available_for_order' => ['available_for_order', 'bool'],
        'show_price' => ['show_price', 'bool'],
        'online_only' => ['online_only', 'bool'],
        'minimal_quantity' => ['minimal_quantity', 'positive_int'],
        'visibility' => ['visibility', 'visibility'],
        'condition' => ['condition', 'condition'],
    ];

    /**
     * Fallback length limits of the string arguments (PrestaShop 8.1+ values: ProductSettings::MAX_MPN_LENGTH,
     * Upc::MAX_LENGTH, Ean13::MAX_LENGTH), used when Product::$definition does not give the size of the field.
     * The limit of the running shop wins: PrestaShop 9 accepts a 14-digit GTIN in ean13 (Gtin::MAX_LENGTH).
     */
    private const STRING_MAX_LENGTHS = ['reference' => 64, 'ean13' => 13, 'isbn' => 32, 'mpn' => 40, 'upc' => 12, 'unity' => 255];

    /**
     * Multilingual arguments => [Product property, max length (0 = unlimited)].
     * meta_title follows the column and the back-office form (ProductSettings::MAX_META_TITLE_LENGTH = 128),
     * not the 255 of the legacy Product definition, which MySQL would refuse.
     */
    private const LANG_FIELDS = [
        'name' => ['name', 128],
        'description_short' => ['description_short', 0],
        'description' => ['description', 0],
        'meta_title' => ['meta_title', 128],
        'meta_description' => ['meta_description', 512],
        'link_rewrite' => ['link_rewrite', 128],
        'available_now' => ['available_now', 255],
        'available_later' => ['available_later', 255],
    ];

    /** Value PrestaShop stores for "no available date" (DateTimeUtil::NULL_DATE). */
    private const NULL_DATE = '0000-00-00';

    /** Multilingual arguments holding HTML, saved by the ObjectModel (purifier and isCleanHtml only). */
    private const HTML_FIELDS = ['description_short', 'description'];

    /**
     * What PrestaShop 9 lets an employee set with AdminProducts CREATE alone: a disabled product with a name.
     */
    private const CREATE_ONLY_ARGUMENTS = ['name', 'link_rewrite', 'language'];

    private const MAX_ACCESSORIES = 50;

    public function __construct(
        private readonly ProductService $products,
        private readonly LanguageResolver $languages,
    ) {
    }

    public function getTools(): array
    {
        $languageArg = ['language' => Schema::language()];

        return [
            new ToolDefinition(
                'products_search',
                'Search products',
                'Searches the catalog of this shop. Matches the name, the reference, the EAN13/UPC/MPN or the id. '
                . 'Use max_quantity to find products with low or no stock. Returns a page of results and the total count.',
                [
                    'query' => Schema::string('Text to look for in names, references and barcodes.'),
                    'id_category' => Schema::id('Only products associated with this category.'),
                    'id_manufacturer' => Schema::id('Only products of this manufacturer (brand).'),
                    'active' => Schema::boolean('true: enabled products only, false: disabled products only.'),
                    'max_quantity' => Schema::integer('Only products whose stock is lower than or equal to this value.'),
                    'sort' => Schema::enum(['id_desc', 'name', 'quantity_asc', 'date_upd_desc'], 'Sort order, id_desc by default.'),
                ] + $languageArg + Schema::pagination(),
                [],
                Capability::PRODUCTS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->products->search(
                    [
                        'query' => $args->string('query', null, 128),
                        'id_category' => $args->int('id_category', null, 1),
                        'id_manufacturer' => $args->int('id_manufacturer', null, 1),
                        'active' => $args->bool('active'),
                        'max_quantity' => $args->int('max_quantity'),
                    ],
                    $ctx->idShop,
                    $this->idLang($args, $ctx),
                    $args->limit(),
                    $args->offset(),
                    (string) $args->enum('sort', ['id_desc', 'name', 'quantity_asc', 'date_upd_desc'], 'id_desc')
                )
            ),
            new ToolDefinition(
                'product_get',
                'Get a product',
                'Returns every detail of a product: type (standard, virtual, combinations, pack), prices (tax excluded and included '
                . 'for the shop default country: price_tax_incl = price_tax_excl * (1 + tax_rate_applied / 100) + ecotax_tax_incl, where '
                . 'tax_rate_applied is 0 when taxes are disabled on the shop and ecotax_tax_incl 0 when the ecotax is disabled; tax_rate is '
                . 'the rate of the tax rules group whatever those settings), stock, categories, accessories (related products), the carriers ticked on this shop '
                . '(all_carriers true: none is ticked, so every carrier is accepted; a ticked carrier with active false is offered nowhere; '
                . 'change them with catalog_update_products), texts and tags in every language, '
                . 'images, combinations (with their MPN, 100 at most) and public URL, and the suppliers of this shop with the reference each '
                . 'one gives the product and the listed combinations (the default supplier first, 500 references at most: suppliers_truncated '
                . 'is true when some were left out). product_update sets the MPN of the product itself, combination_update that of a '
                . 'combination (combinations_list gives every field of the combinations).',
                ['id_product' => Schema::id('Product id.')] + $languageArg,
                ['id_product'],
                Capability::PRODUCTS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->products->get(
                    $args->requireInt('id_product', 1),
                    $ctx->idShop,
                    $this->idLang($args, $ctx)
                )
            ),
            new ToolDefinition(
                'categories_list',
                'List categories',
                'Lists the categories of this shop in tree order (depth gives the level), to pick ids for product_create or product_update.',
                [
                    'query' => Schema::string('Filter categories by name.'),
                    'limit' => Schema::integer('Maximum number of categories (1-500, default 200).', 1, 500),
                ] + $languageArg,
                [],
                Capability::PRODUCTS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->products->listCategories(
                    $ctx->idShop,
                    $this->idLang($args, $ctx),
                    $args->string('query', null, 128),
                    (int) $args->int('limit', 200, 1, 500)
                )
            ),
            new ToolDefinition(
                'tax_rules_groups_list',
                'List tax rules',
                'Lists the tax rules groups usable on products, with their rate for the shop default country.',
                [],
                [],
                Capability::PRODUCTS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->products->listTaxRulesGroups($ctx->idShop)
            ),
            new ToolDefinition(
                'manufacturers_list',
                'List brands',
                'Lists the manufacturers (brands) of this shop.',
                [
                    'query' => Schema::string('Filter by name.'),
                    'limit' => Schema::integer('Maximum number of results (1-500, default 100).', 1, 500),
                ],
                [],
                Capability::PRODUCTS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->products->listManufacturers(
                    $ctx->idShop,
                    $args->string('query', null, 128),
                    (int) $args->int('limit', 100, 1, 500)
                )
            ),
            new ToolDefinition(
                'product_create',
                'Create a product',
                'Creates a product without combinations (add them afterwards with combinations_generate): standard, or virtual (a service or download, without shipping) with product_type. '
                . 'The product is created DISABLED unless active is true. '
                . 'A plain string for a text field fills every language; use an object such as {"fr": "...", "en": "..."} for translations. '
                . 'Prices are tax excluded, or give price_tax_incl instead. Without id_tax_rules_group, the most used tax rules group is applied (see tax_rules_groups_list). '
                . 'Descriptions accept HTML. As in the PrestaShop back office, setting anything else than the name and URL '
                . '(status, prices, stock, categories, texts...) also requires products.update; without it the product is created disabled with a name only.',
                $this->productProperties(true),
                ['name'],
                Capability::PRODUCTS_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->products->create(
                    $this->changes($this->assertCreationScope($args, $ctx), $ctx, true),
                    $ctx->idShop,
                    $this->idLang($args, $ctx),
                    $ctx->employee,
                    (bool) $args->bool('all_shops', false)
                ),
                readOnly: false,
                destructive: false,
                idempotent: false
            ),
            new ToolDefinition(
                'product_update',
                'Update a product',
                'Updates only the fields passed. A plain string for a text field only changes the shop default language; '
                . 'use an object such as {"en": "..."} to change other languages. category_ids and accessory_ids REPLACE the whole list; '
                . 'tags REPLACES the tags of the languages passed ("" or {"fr": []} removes them). product_type switches between standard and virtual. '
                . 'quantity sets the stock of a product without combinations, with a stock movement as stock_set_quantity does '
                . '(a stock shared with other shops needs all_shops, so does out_of_stock). Changing the name does not change the URL unless link_rewrite is passed. '
                . 'price_tax_incl is converted with the tax rate of the product (shop default country) and its ecotax, as the back office does; '
                . 'the result gives both prices in price_conversion. redirect_type says what visitors of the product page get while the product '
                . 'is disabled (an enabled product with visibility "none" still answers normally); disabling without it tells you the shop default. '
                . 'A new price (tax excluded) more than the shop "Maximum price change (%)" away from the former one, up or down, is refused '
                . 'unless confirm_over_limit is true; tell the user the old and new prices and ask them before confirming.',
                ['id_product' => Schema::id('Product id.')] + $this->productProperties(false) + [PriceGuard::CONFIRM_ARGUMENT => PriceGuard::schema()],
                ['id_product'],
                Capability::PRODUCTS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->products->update(
                    $args->requireInt('id_product', 1),
                    $this->changes($args, $ctx, false),
                    $ctx->idShop,
                    $this->idLang($args, $ctx),
                    $ctx->employee,
                    (bool) $args->bool('all_shops', false),
                    GuardedCall::of('product_update', $args, $ctx)
                ),
                readOnly: false,
                destructive: true,
                idempotent: true
            ),
            new ToolDefinition(
                'product_delete',
                'Delete a product',
                'Permanently deletes a product with its images and combinations. This cannot be undone: '
                . 'prefer product_update with active=false to hide a product. Runs as a dry run by default: show the user the product it '
                . 'names, then call again with dry_run=false once they confirm.',
                [
                    'id_product' => Schema::id('Product id.'),
                    'dry_run' => Schema::boolean(DryRun::SCHEMA_DEFAULT_TRUE, true),
                ],
                ['id_product'],
                Capability::PRODUCTS_DELETE,
                fn (Args $args, AuthContext $ctx): array => $this->products->delete(
                    $args->requireInt('id_product', 1),
                    $ctx->idShop,
                    $ctx->idLang,
                    (bool) $args->bool('dry_run', true)
                ),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function productProperties(bool $creation): array
    {
        return [
            'name' => Schema::translatable('Product name (128 characters maximum).'),
            'description_short' => Schema::translatable('Short description (HTML allowed).'),
            'description' => Schema::translatable('Full description (HTML allowed).'),
            'meta_title' => Schema::translatable('SEO title (128 characters maximum).'),
            'meta_description' => Schema::translatable('SEO meta description.'),
            'link_rewrite' => Schema::translatable($creation
                ? 'Friendly URL slug. Generated from the name when omitted.'
                : 'Friendly URL slug. Changing it changes the product URL.'),
            'reference' => Schema::string('Merchant reference (SKU).'),
            'ean13' => Schema::string('EAN-13 barcode (13 digits maximum, 14 on PrestaShop 9 which accepts a GTIN-14).'),
            'mpn' => Schema::string('Manufacturer part number (40 characters maximum).'),
            'upc' => Schema::string('UPC barcode (12 digits maximum).'),
            'price_tax_excl' => Schema::number('Retail price, tax excluded.', 0),
            'price_tax_incl' => Schema::number(
                'Retail price, tax included (instead of price_tax_excl): the tax excluded price is computed with the tax rules group of the '
                . 'product (or id_tax_rules_group when passed too) for the shop default country, the ecotax included as in the back office.',
                0
            ),
            'ecotax_tax_excl' => Schema::number('Ecotax, tax excluded (applied only when the ecotax is enabled in the tax settings; not on virtual products).', 0),
            'unit_price_tax_excl' => Schema::number('Price per unit, tax excluded, shown next to the price (e.g. 12.50 for "per kg"); 0 removes it.', 0),
            'unity' => Schema::string('Unit of unit_price_tax_excl, e.g. "per kg" or "per litre" (255 characters maximum).'),
            'on_sale' => Schema::boolean('Shows the "On sale!" flag on the product (it does not change the price).'),
            'out_of_stock' => Schema::enum(
                array_keys(OutOfStock::VALUES),
                'When the stock is 0: deny orders, allow orders (backorders), or follow the shop default (Product settings). '
                . 'Applies to the product and all its combinations. Shared stock needs all_shops.'
            ),
            'available_date' => Schema::string('Date the product is available again when out of stock (YYYY-MM-DD); "" removes it.'),
            'available_now' => Schema::translatable('Label shown when the product is in stock, e.g. "Ships in 24 h" (255 characters maximum, "" for the shop default).'),
            'available_later' => Schema::translatable('Label shown when it is out of stock but orders are allowed (255 characters maximum, "" for the shop default).'),
            'low_stock_threshold' => [
                'description' => 'Quantity at or under which the stock is low (back office alert and, with low_stock_alert, the e-mail); null removes it.',
                'anyOf' => [['type' => 'integer', 'minimum' => 0], ['type' => 'null']],
            ],
            'low_stock_alert' => Schema::boolean('Send the low stock e-mail to the merchant when the quantity reaches low_stock_threshold.'),
            'isbn' => Schema::string('ISBN of a book (32 characters maximum).'),
            'redirect_type' => Schema::enum(
                ProductRedirect::TYPES,
                'What visitors of the product page get while the product is disabled: default (the shop setting), 404 or 410 (error page), '
                . '200-displayed, 404-displayed or 410-displayed (the page stays, marked unavailable, with that status), '
                . '301-product or 302-product (to redirect_target_id), 301-category or 302-category (to redirect_target_id, or the main category '
                . 'of the product when omitted). 301 is permanent: search engines move the ranking to the target.'
            ),
            'redirect_target_id' => Schema::id('Target of a 301/302 redirect_type: an enabled product of this shop (not this one) or an enabled category.'),
            'wholesale_price' => Schema::number('Cost price, tax excluded.', 0),
            'id_tax_rules_group' => Schema::integer('Tax rules group id (0 = no tax).', 0),
            'quantity' => Schema::integer('Available stock (products without combinations only), saved with a stock movement.'),
            'all_shops' => Schema::boolean('With quantity: allow the change of a stock shared with other shops of the group (tell the user which shops first).'),
            'id_category_default' => Schema::id('Main category. Defaults to the first of category_ids, or Home.'),
            'category_ids' => Schema::idList('Categories the product belongs to.'),
            'product_type' => Schema::enum(
                ProductTypeSwitch::TYPES,
                $creation
                    ? 'standard (default) or virtual: a service or a download, sold without shipping.'
                    : 'standard or virtual (a service or a download, sold without shipping). Products with combinations or packs '
                    . 'cannot be switched here, nor a virtual product that has a downloadable file.'
            ),
            'accessory_ids' => Schema::idList(sprintf('Related products (accessories) suggested with this product, up to %d.', self::MAX_ACCESSORIES)
                . ($creation ? '' : ' Replaces the current list; [] removes them all.')),
            'tags' => [
                'description' => sprintf(
                    'Tags (%d characters each, %d per language at most): a comma separated string or an array of strings, '
                    . 'or an object keyed by language ISO code such as {"fr": ["Licence"], "en": ["License"]}. '
                    . 'PrestaShop does not store an order: product_get shows them as themes read them.',
                    TagList::MAX_LENGTH,
                    TagList::MAX_TAGS
                ) . ($creation
                    ? ' A string or an array fills every language.'
                    : ' A string or an array only replaces the tags of the shop default language.'),
                'anyOf' => [
                    ['type' => 'string'],
                    ['type' => 'array', 'items' => ['type' => 'string']],
                    [
                        'type' => 'object',
                        'additionalProperties' => [
                            'anyOf' => [['type' => 'string'], ['type' => 'array', 'items' => ['type' => 'string']]],
                        ],
                    ],
                ],
            ],
            'id_manufacturer' => Schema::integer('Manufacturer (brand) id, 0 for none.', 0),
            'active' => Schema::boolean($creation ? 'Enable the product (false by default).' : 'Enable or disable the product.'),
            'visibility' => Schema::enum(['both', 'catalog', 'search', 'none'], 'Where the product is visible.'),
            'condition' => Schema::enum(['new', 'used', 'refurbished'], 'Product condition.'),
            'available_for_order' => Schema::boolean('Whether customers can order it.'),
            'show_price' => Schema::boolean('Whether the price is displayed.'),
            'online_only' => Schema::boolean('Only sold online.'),
            'minimal_quantity' => Schema::integer('Minimum quantity per order.', 1),
            'weight' => Schema::number('Weight, in the shop weight unit.', 0),
            'width' => Schema::number('Width, in the shop dimension unit.', 0),
            'height' => Schema::number('Height, in the shop dimension unit.', 0),
            'depth' => Schema::number('Depth, in the shop dimension unit.', 0),
            'language' => Schema::language(),
        ];
    }

    /**
     * Size of the Product field in the running shop (Product::$definition), so that a value the
     * ObjectModel would refuse is refused with the argument name before the product is loaded.
     */
    private function stringMaxLength(string $argument, string $property): int
    {
        $size = \Product::$definition['fields'][$property]['size'] ?? null;

        return is_int($size) && $size > 0 ? $size : self::STRING_MAX_LENGTHS[$argument];
    }

    private function changes(Args $args, AuthContext $ctx, bool $creation): ProductChanges
    {
        if ($creation && $ctx->can(Capability::PRODUCTS_UPDATE) && !$args->has('price_tax_excl') && !$args->has('price_tax_incl')) {
            throw new InvalidArgumentsException('Argument "price_tax_excl" (or "price_tax_incl") is required.');
        }
        if ($args->has('price_tax_excl') && $args->has('price_tax_incl')) {
            throw new InvalidArgumentsException(
                'Pass price_tax_excl or price_tax_incl, not both.',
                'Give the price the user stated: tax excluded, or tax included (converted with the product tax rate). Nothing was changed.',
                ['price_tax_incl' => 'conflicts with price_tax_excl']
            );
        }

        $scalar = [];
        foreach (self::SCALAR_FIELDS as $argument => [$property, $type]) {
            if (!$args->has($argument)) {
                continue;
            }
            $scalar[$property] = match ($type) {
                'string' => (string) $args->trimmedString($argument, null, $this->stringMaxLength($argument, $property)),
                'price' => (float) $args->float($argument, null, 0, 1e9),
                'dimension' => (float) $args->float($argument, null, 0, 1e6),
                'bool' => (bool) $args->bool($argument),
                'positive_int' => (int) $args->int($argument, null, 1, 1000000),
                'visibility' => (string) $args->enum($argument, ['both', 'catalog', 'search', 'none']),
                'condition' => (string) $args->enum($argument, ['new', 'used', 'refurbished']),
                'date' => '' === trim((string) $args->string($argument)) ? self::NULL_DATE : (string) $args->date($argument),
            };
        }
        if (array_key_exists('low_stock_threshold', $args->all())) {
            // null is a value here: it removes the threshold (the column allows NULL).
            $scalar['low_stock_threshold'] = $args->int('low_stock_threshold', null, 0, 1000000);
        }

        $idTaxRulesGroup = $args->int('id_tax_rules_group', null, 0);
        if (null !== $idTaxRulesGroup) {
            $scalar['id_tax_rules_group'] = $idTaxRulesGroup;
        }
        $idManufacturer = $args->int('id_manufacturer', null, 0);
        if (null !== $idManufacturer) {
            $scalar['id_manufacturer'] = $idManufacturer;
        }

        $defaultIdLang = (int) \Configuration::get('PS_LANG_DEFAULT', null, null, $ctx->idShop);
        $lang = [];
        foreach (self::LANG_FIELDS as $argument => [$property, $maxLength]) {
            if ($args->has($argument)) {
                $lang[$property] = $this->languages->toLangValues(
                    $args->raw($argument),
                    $argument,
                    $ctx->idShop,
                    $defaultIdLang,
                    $creation,
                    $maxLength
                );
                if (in_array($argument, self::HTML_FIELDS, true)) {
                    self::assertNoScriptUrl($lang[$property], $argument);
                }
            }
        }
        if (isset($lang['link_rewrite'])) {
            $lang['link_rewrite'] = array_map(static fn (string $slug): string => \Tools::str2url($slug), $lang['link_rewrite']);
        }

        $outOfStock = $args->enum('out_of_stock', array_keys(OutOfStock::VALUES));

        return new ProductChanges(
            $scalar,
            $lang,
            $args->intList('category_ids', 50),
            $args->int('id_category_default', null, 1),
            $idTaxRulesGroup,
            $idManufacturer,
            $args->int('quantity', null, -1000000, 1000000),
            $args->enum('product_type', ProductTypeSwitch::TYPES),
            $args->intList('accessory_ids', self::MAX_ACCESSORIES),
            $args->has('tags') ? $this->tags($args->raw('tags'), $ctx, $defaultIdLang, $creation) : null,
            $args->float('price_tax_incl', null, 0, 1e9),
            null === $outOfStock ? null : OutOfStock::VALUES[$outOfStock],
            $this->redirect($args)
        );
    }

    private function redirect(Args $args): ?ProductRedirect
    {
        $type = $args->enum('redirect_type', ProductRedirect::TYPES);
        $target = $args->int('redirect_target_id', null, 1);
        if (null === $type) {
            if (null !== $target) {
                throw new InvalidArgumentsException(
                    'redirect_target_id needs redirect_type.',
                    'Pass redirect_type too, e.g. "301-product" or "301-category". Nothing was changed.',
                    ['redirect_type' => 'required with redirect_target_id']
                );
            }

            return null;
        }

        return ProductRedirect::fromArguments($type, $target);
    }

    /**
     * The ObjectModel only purifies and runs isCleanHtml, which let encoded javascript: links and
     * iframe srcdoc through when PS_USE_HTMLPURIFIER is off.
     *
     * @param array<int, string> $values
     */
    private static function assertNoScriptUrl(array $values, string $argument): void
    {
        foreach ($values as $html) {
            if (ScriptUrl::htmlHasScriptUrl($html)) {
                throw new InvalidArgumentsException(
                    sprintf('Argument "%s" holds a javascript: link or an iframe srcdoc.', $argument),
                    'Remove the script links and srcdoc attributes from the HTML. Nothing was saved.',
                    [$argument => 'unsafe HTML']
                );
            }
        }
    }

    /**
     * @return array<int, list<string>> id_lang => tags
     */
    private function tags(mixed $value, AuthContext $ctx, int $defaultIdLang, bool $creation): array
    {
        // JSON {} and [] both decode to []: on an update it names no language, so it must not clear the default one.
        if ([] === $value && !$creation) {
            throw new InvalidArgumentsException(
                'Argument "tags" is empty: it names no language.',
                'Pass "" to remove the tags of the shop default language, or {"fr": []} for a given language. Nothing was changed.'
            );
        }

        if (is_string($value) || (is_array($value) && array_is_list($value))) {
            $tags = TagList::parse($value, 'tags');
            $ids = $creation ? $this->languages->languageIds($ctx->idShop) : [$defaultIdLang];

            return array_fill_keys($ids, $tags);
        }

        // [] is a list (handled above): what remains is a non-empty object, or garbage.
        if (!is_array($value)) {
            throw new InvalidArgumentsException(
                'Argument "tags" must be a string, an array of strings or an object keyed by language ISO code.',
                'Examples: "Licence, Module" or ["Licence"] or {"fr": ["Licence"], "en": ["License"]}. Nothing was changed.'
            );
        }

        $result = [];
        foreach ($value as $isoCode => $tags) {
            $idLang = $this->languages->resolveIdLang((string) $isoCode, $ctx->idShop, $defaultIdLang);
            if (isset($result[$idLang])) {
                throw new InvalidArgumentsException(
                    sprintf('Argument "tags" gives the language "%s" twice.', (string) $isoCode),
                    'Pass each language once, e.g. {"fr": [...], "en": [...]}. Nothing was changed.'
                );
            }
            $result[$idLang] = TagList::parse($tags, 'tags.' . $isoCode);
        }

        return $result;
    }

    /**
     * Without products.update, only what PrestaShop's own creation form allows.
     */
    private function assertCreationScope(Args $args, AuthContext $ctx): Args
    {
        if ($ctx->can(Capability::PRODUCTS_UPDATE)) {
            return $args;
        }

        $passed = array_keys(array_filter($args->all(), static fn (mixed $value): bool => null !== $value));
        $extra = array_values(array_diff(array_map('strval', $passed), self::CREATE_ONLY_ARGUMENTS));
        if ([] !== $extra) {
            throw new ForbiddenException(sprintf(
                'Setting %s on a new product requires the capability "products.update", as in the PrestaShop back office. '
                . 'Without it, create the product with a name only: it will be created disabled.',
                implode(', ', $extra)
            ));
        }

        return $args;
    }

    private function idLang(Args $args, AuthContext $ctx): int
    {
        return $this->languages->resolveIdLang($args->string('language', null, 5), $ctx->idShop, $ctx->idLang);
    }
}
