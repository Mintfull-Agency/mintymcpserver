<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Catalog\CategoryTexts;
use Mintfull\MintyMcpServer\Catalog\CategoryTextWriter;
use Mintfull\MintyMcpServer\Catalog\ProductTexts;
use Mintfull\MintyMcpServer\Catalog\ProductTextWriter;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * The native texts of products and categories (name, descriptions, SEO), read and written in
 * a given language, by batches with a dry run: what translating a catalogue needs.
 */
final class CatalogTextTools implements ToolProviderInterface
{
    private const MAX_PRODUCTS = 50;
    private const MAX_CATEGORIES = 50;
    private const CATEGORY_IDS_HELP = 'Category ids come from categories_list (or pb_search_link_target with kind "category" when PrettyBlocks is installed).';
    private const CATEGORY_FIELDS_HELP = 'Fields: name, description (HTML, above the product list), additional_description (HTML, below the product list), '
        . 'meta_title, meta_description, link_rewrite (end of the URL; changing it breaks the old URL).';
    private const CATEGORY_FIELDS_SCHEMA = [
        'type' => 'object',
        'description' => 'Texts to write, only the fields given',
        'properties' => [
            'name' => ['type' => 'string'],
            'description' => ['type' => 'string', 'description' => 'HTML, above the product list'],
            'additional_description' => ['type' => 'string', 'description' => 'HTML, below the product list'],
            'meta_title' => ['type' => 'string'],
            'meta_description' => ['type' => 'string'],
            'link_rewrite' => ['type' => 'string', 'description' => 'End of the URL, e.g. "face-care". Changing it breaks the old URL.'],
        ],
        'additionalProperties' => false,
    ];
    private const FIELDS_HELP = 'Fields: name, summary (short description, HTML), description (HTML), meta_title, meta_description, '
        . 'link_rewrite (end of the URL; changing it breaks the old URL).';
    private const FIELDS_SCHEMA = [
        'type' => 'object',
        'description' => 'Texts to write, only the fields given',
        'properties' => [
            'name' => ['type' => 'string'],
            'summary' => ['type' => 'string', 'description' => 'Short description, HTML. Its text (tags not counted) is limited by the shop setting "Short description max size", 800 by default.'],
            'description' => ['type' => 'string', 'description' => 'HTML'],
            'meta_title' => ['type' => 'string', 'description' => '128 characters at most'],
            'meta_description' => ['type' => 'string'],
            'link_rewrite' => ['type' => 'string', 'description' => 'End of the URL, e.g. "cleansing-balm-125-ml". Changing it breaks the old URL.'],
        ],
        'additionalProperties' => false,
    ];

    public function __construct(
        private readonly ProductTextWriter $writer,
        private readonly CategoryTextWriter $categoryWriter,
        private readonly LanguageResolver $languages,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(new ProductTextWriter(), new CategoryTextWriter(), new LanguageResolver(), $logger);
    }

    public function getTools(): array
    {
        $language = Schema::string('Language ISO code of the texts (e.g. "en"). Defaults to the shop language.');

        return [
            new ToolDefinition(
                'catalog_get_product_texts',
                'Catalog: read product texts',
                'Read the native texts of products of this shop in one language: name, summary, description, meta title, meta description, '
                . 'URL. Use it to read the source texts before translating or rewriting them with catalog_update_product_texts, up to 50 '
                . 'products per call. Product ids come from catalog_find_products or products_search; languages from shop_get_context. For '
                . 'every detail of one product (prices, stock, all languages), use product_get.',
                [
                    'product_ids' => Schema::idList('Products to read, 50 at most.') + ['maxItems' => self::MAX_PRODUCTS],
                    'language' => $language,
                ],
                ['product_ids'],
                Capability::PRODUCTS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->getProductTexts($args, $ctx)
            ),
            new ToolDefinition(
                'catalog_update_product_texts',
                'Catalog: write product texts',
                'Write the native texts of many products of this shop in one language (only the fields given; the other languages and the '
                . 'other shops keep theirs). Use it to translate or rewrite products in bulk: read the source language with '
                . 'catalog_get_product_texts, follow the shop\'s translation guidelines (shop_get_context), then write the target language. '
                . self::FIELDS_HELP . ' Always run it first with dry_run true, show the user the texts and wait for their go before running '
                . 'it with dry_run false. The result keeps the previous texts, to write them back to undo. At most 50 products per call. '
                . 'To change one product\'s full data (prices, stock, categories, several languages at once), use product_update instead.',
                [
                    'products' => [
                        'type' => 'array',
                        'description' => 'One entry per product, 50 at most',
                        'maxItems' => self::MAX_PRODUCTS,
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'product_id' => ['type' => 'integer', 'minimum' => 1],
                                'fields' => self::FIELDS_SCHEMA,
                            ],
                            'required' => ['product_id', 'fields'],
                            'additionalProperties' => false,
                        ],
                    ],
                    'language' => $language,
                    'dry_run' => Schema::boolean('true (default): show the change, nothing is written.', true),
                ],
                ['products'],
                Capability::PRODUCTS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->updateProductTexts($args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: true
            ),
            new ToolDefinition(
                'catalog_get_category_texts',
                'Catalog: read category texts',
                'Read the texts of product categories of this shop: name, description, additional description, meta title, meta '
                . 'description, URL, in every language of the shop or in one (language). Empty texts show what is left to translate. Use '
                . 'it before catalog_update_category_texts, up to 50 categories per call. ' . self::CATEGORY_IDS_HELP . ' A category can '
                . 'belong to other shops (other_shops): they keep their own texts. category_get gives one category with its URL.',
                [
                    'category_ids' => Schema::idList('Categories to read, 50 at most.') + ['maxItems' => self::MAX_CATEGORIES],
                    'language' => Schema::string('Language ISO code of the texts (e.g. "en"). Defaults to every language of the shop.'),
                ],
                ['category_ids'],
                Capability::PRODUCTS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->getCategoryTexts($args, $ctx)
            ),
            new ToolDefinition(
                'catalog_update_category_texts',
                'Catalog: write category texts',
                'Write the texts of product categories of this shop in one language (only the fields given; the other languages and the '
                . 'other shops keep theirs). Use it to translate or rewrite categories in bulk: read them with catalog_get_category_texts, '
                . 'follow the shop\'s translation guidelines (shop_get_context), then write the target language. '
                . self::CATEGORY_FIELDS_HELP . ' If the shop shows a category description through a PrettyBlocks zone '
                . '(category-description-{id}), the text on the page is in that zone\'s blocks: write it with the pb_ tools. Always run it '
                . 'first with dry_run true, show the user the texts and wait for their go before running it with dry_run false. The result '
                . 'keeps the previous texts, to write them back to undo. At most 50 categories per call. To change one category\'s status '
                . 'or parent, use category_update.',
                [
                    'categories' => [
                        'type' => 'array',
                        'description' => 'One entry per category, 50 at most',
                        'maxItems' => self::MAX_CATEGORIES,
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'category_id' => ['type' => 'integer', 'minimum' => 1],
                                'fields' => self::CATEGORY_FIELDS_SCHEMA,
                            ],
                            'required' => ['category_id', 'fields'],
                            'additionalProperties' => false,
                        ],
                    ],
                    'language' => $language,
                    'dry_run' => Schema::boolean('true (default): show the change, nothing is written.', true),
                ],
                ['categories'],
                Capability::CATEGORIES_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->updateCategoryTexts($args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: true
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getProductTexts(Args $args, AuthContext $ctx): array
    {
        $ids = self::ids($args->intList('product_ids', 1000) ?? [], self::MAX_PRODUCTS, 'product', 'See catalog_find_products.');
        $idLang = $this->idLang($args, $ctx);
        $texts = $this->writer->texts($ctx->idShop, $idLang, $ids);

        return [
            'language' => $this->languages->isoCode($idLang, $ctx->idShop),
            'id_lang' => $idLang,
            'products' => array_map(
                static fn (int $id, array $product): array => ['id' => $id] + $product,
                array_keys($texts),
                array_values($texts)
            ),
            'not_on_this_shop' => array_values(array_diff($ids, array_keys($texts))),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function updateProductTexts(Args $args, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $idLang = $this->idLang($args, $ctx);
        $dryRun = (bool) $args->bool('dry_run', true);
        $entries = self::entries($args, 'products', self::MAX_PRODUCTS, 'product');

        // Every entry is checked before anything is written.
        $planned = [];
        foreach ($entries as $i => $entry) {
            $idProduct = self::entryId($entry, 'product_id', sprintf('products[%d]', $i));
            $texts = ProductTexts::fromArray(self::fields($entry, sprintf('products[%d]', $i), self::FIELDS_HELP));
            if ($texts->isEmpty()) {
                throw new InvalidArgumentsException(sprintf('products[%d]: no field to write. %s', $i, self::FIELDS_HELP));
            }
            if (isset($planned[$idProduct])) {
                throw new InvalidArgumentsException(sprintf('Product %d is given twice.', $idProduct), 'Merge its fields into one entry.');
            }
            $planned[$idProduct] = $this->writer->cleanHtml($idShop, $texts->columns);
        }
        $ids = array_keys($planned);
        $before = $this->writer->texts($idShop, $idLang, $ids);
        $missing = array_values(array_diff($ids, array_keys($before)));
        if ([] !== $missing) {
            throw new NotFoundException(sprintf('Not on this shop: product(s) %s.', implode(', ', $missing)), 'See catalog_find_products. Nothing was written.');
        }

        $changes = [];
        $toWrite = [];
        $notes = [];
        foreach ($planned as $idProduct => $columns) {
            $previous = [];
            $next = [];
            foreach ($columns as $column => $value) {
                $field = ProductTexts::fieldName($column);
                if (($before[$idProduct]['texts'][$field] ?? '') === $value) {
                    continue;
                }
                $previous[$field] = $before[$idProduct]['texts'][$field] ?? '';
                $next[$field] = $value;
                $toWrite[$idProduct][$column] = $value;
            }
            if ([] === $next) {
                continue;
            }
            if (isset($next['link_rewrite'])) {
                $notes[] = sprintf('Product %d: the URL changed, the old one (%s) no longer works in this language. Suggest a redirection to the user.', $idProduct, $previous['link_rewrite']);
            }
            $changes[$idProduct] = ['id' => $idProduct, 'reference' => $before[$idProduct]['reference'], 'previous_texts' => $previous, 'texts' => $next];
        }

        $result = [
            'language' => $this->languages->isoCode($idLang, $idShop),
            'id_lang' => $idLang,
            'dry_run' => $dryRun,
            'unchanged' => count($planned) - count($changes),
            'notes' => $notes,
        ];
        if ($dryRun) {
            return $result + ['would_change' => count($changes), 'changes' => array_values($changes)];
        }

        // The summary's length is checked with the other texts before (dry run included); the core
        // can still refuse on save (a module's hook): a refusal stops the batch, and says which
        // products were written.
        $written = [];
        foreach ($toWrite as $idProduct => $columns) {
            try {
                $this->writer->update($idShop, $idProduct, $idLang, $columns);
            } catch (\Throwable $e) {
                $this->logWritten('catalog_update_product_texts', 'products', $ctx, $idLang, $written);
                throw $this->stopped($e, sprintf('Product %d', $idProduct), $written, 'catalog_update_product_texts', $ctx);
            }
            $written[] = $idProduct;
        }
        $this->logWritten('catalog_update_product_texts', 'products', $ctx, $idLang, array_keys($changes));

        return $result + ['changed' => count($changes), 'changes' => array_values($changes)];
    }

    /**
     * @return array<string, mixed>
     */
    private function getCategoryTexts(Args $args, AuthContext $ctx): array
    {
        $ids = self::ids($args->intList('category_ids', 1000) ?? [], self::MAX_CATEGORIES, 'category', self::CATEGORY_IDS_HELP);
        $idShop = $ctx->idShop;
        $languages = $this->languages->languages($idShop);
        if ($args->has('language')) {
            $idLang = $this->idLang($args, $ctx);
            $languages = array_values(array_filter($languages, static fn (array $l): bool => $l['id_lang'] === $idLang));
        }
        $isoCodes = array_column($languages, 'iso_code', 'id_lang');
        $texts = $this->categoryWriter->texts($idShop, array_keys($isoCodes), $ids);
        $otherShops = $this->categoryWriter->otherShops($idShop, array_keys($texts));

        $categories = [];
        foreach ($texts as $id => $category) {
            $byLanguage = [];
            foreach ($category['texts'] as $idLang => $fields) {
                $byLanguage[] = ['language' => $isoCodes[$idLang], 'id_lang' => $idLang] + $fields;
            }
            $categories[] = [
                'id' => $id,
                'parent_id' => $category['parent_id'],
                'active' => $category['active'],
                'other_shops' => $otherShops[$id] ?? [],
                'texts' => $byLanguage,
            ];
        }

        return [
            'categories' => $categories,
            'not_on_this_shop' => array_values(array_diff($ids, array_keys($texts))),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function updateCategoryTexts(Args $args, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $idLang = $this->idLang($args, $ctx);
        $dryRun = (bool) $args->bool('dry_run', true);
        $entries = self::entries($args, 'categories', self::MAX_CATEGORIES, 'category');

        // Every entry is checked before anything is written.
        $planned = [];
        foreach ($entries as $i => $entry) {
            $idCategory = self::entryId($entry, 'category_id', sprintf('categories[%d]', $i));
            $texts = CategoryTexts::fromArray(self::fields($entry, sprintf('categories[%d]', $i), self::CATEGORY_FIELDS_HELP));
            if ($texts->isEmpty()) {
                throw new InvalidArgumentsException(sprintf('categories[%d]: no field to write. %s', $i, self::CATEGORY_FIELDS_HELP));
            }
            if (isset($planned[$idCategory])) {
                throw new InvalidArgumentsException(sprintf('Category %d is given twice.', $idCategory), 'Merge its fields into one entry.');
            }
            $planned[$idCategory] = $this->categoryWriter->prepare($idShop, $texts->columns);
        }
        $ids = array_keys($planned);
        $before = $this->categoryWriter->texts($idShop, [$idLang], $ids);
        $missing = array_values(array_diff($ids, array_keys($before)));
        if ([] !== $missing) {
            throw new NotFoundException(sprintf('Not on this shop: category(ies) %s.', implode(', ', $missing)), self::CATEGORY_IDS_HELP . ' Nothing was written.');
        }

        $changes = [];
        $toWrite = [];
        $notes = [];
        $incomplete = [];
        foreach ($planned as $idCategory => $columns) {
            $current = $before[$idCategory]['texts'][$idLang];
            // No texts row in this language yet: the core creates it whole, and requires a name and a URL.
            if (in_array($idLang, $before[$idCategory]['missing'], true)) {
                $required = CategoryTexts::missingForNewRow($columns);
                if ([] !== $required) {
                    $incomplete[] = sprintf('Category %d has no texts in this language yet: give %s too.', $idCategory, implode(' and ', $required));
                }
            }
            $previous = [];
            $next = [];
            foreach ($columns as $column => $value) {
                $field = CategoryTexts::fieldName($column);
                if ($current[$field] === $value) {
                    continue;
                }
                $previous[$field] = $current[$field];
                $next[$field] = $value;
                $toWrite[$idCategory][$column] = $value;
            }
            if ([] === $next) {
                continue;
            }
            if (isset($next['link_rewrite']) && '' !== $previous['link_rewrite']) {
                $notes[] = sprintf('Category %d: the URL changed, the old one (%s) no longer works in this language. Suggest a redirection to the user.', $idCategory, $previous['link_rewrite']);
            }
            $changes[$idCategory] = ['id' => $idCategory, 'previous_texts' => $previous, 'texts' => $next];
        }

        $result = [
            'language' => $this->languages->isoCode($idLang, $idShop),
            'id_lang' => $idLang,
            'dry_run' => $dryRun,
            'unchanged' => count($planned) - count($changes),
            'notes' => $notes,
        ];
        if ($dryRun) {
            foreach ($incomplete as $problem) {
                $result['notes'][] = $problem . ' The real run will refuse the whole batch until then.';
            }

            return $result + ['would_change' => count($changes), 'changes' => array_values($changes)];
        }
        if ([] !== $incomplete) {
            throw new InvalidArgumentsException(implode(' ', $incomplete), 'Add the missing fields to these entries. Nothing was written.');
        }

        // The core can still refuse on save (a broken category tree): a refusal stops the
        // batch, and says which categories were written.
        $written = [];
        foreach ($toWrite as $idCategory => $columns) {
            try {
                $this->categoryWriter->update($idShop, $idCategory, $idLang, $columns);
            } catch (\Throwable $e) {
                $this->logWritten('catalog_update_category_texts', 'categories', $ctx, $idLang, $written);
                throw $this->stopped($e, sprintf('Category %d', $idCategory), $written, 'catalog_update_category_texts', $ctx);
            }
            $written[] = $idCategory;
        }
        $this->logWritten('catalog_update_category_texts', 'categories', $ctx, $idLang, array_keys($changes));

        return $result + ['changed' => count($changes), 'changes' => array_values($changes)];
    }

    private function idLang(Args $args, AuthContext $ctx): int
    {
        return $this->languages->resolveIdLang($args->string('language', null, 5), $ctx->idShop, $ctx->idLang);
    }

    /**
     * A batch stopped by a refusal on save: the agent learns which entries were already written.
     *
     * @param list<int> $written
     */
    private function stopped(\Throwable $e, string $entry, array $written, string $tool, AuthContext $ctx): ToolException
    {
        $done = sprintf('Already written: %s; not written: the others.', [] === $written ? 'none' : implode(', ', $written));
        if ($e instanceof ToolException) {
            $class = $e instanceof InvalidArgumentsException ? InvalidArgumentsException::class : ToolException::class;

            return new $class($e->getMessage() . ' ' . $done, $e->hint(), $e->fields());
        }

        // Not one of ours (PrestaShopException: field validation, SQL, a module's hook): its message may
        // carry SQL or third-party details, so it goes to the logs only, under a reference.
        $reference = bin2hex(random_bytes(4));
        $this->logger->error(sprintf('%s: %s refused on save [ref %s]: %s', $tool, $entry, $reference, $e->getMessage()), [
            'id_shop' => $ctx->idShop,
            'file' => $e->getFile() . ':' . $e->getLine(),
        ], (int) $ctx->employee->id);

        return new ToolException(
            sprintf('%s was refused by PrestaShop on save (reference %s). %s', $entry, $reference, $done),
            sprintf('The details are in Advanced Parameters > Logs under reference %s. Fix the entry or leave it out, then send the entries not written.', $reference)
        );
    }

    /**
     * @param list<int> $ids
     */
    private function logWritten(string $tool, string $what, AuthContext $ctx, int $idLang, array $ids): void
    {
        if ([] === $ids) {
            return;
        }
        $this->logger->info(sprintf('%s: language %d, %d %s', $tool, $idLang, count($ids), $what), [
            'id_shop' => $ctx->idShop,
            'id_employee' => (int) $ctx->employee->id,
            'id_lang' => $idLang,
            'ids' => implode(',', $ids),
        ]);
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private static function ids(array $ids, int $max, string $what, string $hint): array
    {
        if ([] === $ids) {
            throw new InvalidArgumentsException(sprintf('Give at least one %s id.', $what), $hint);
        }
        if (count($ids) > $max) {
            throw new InvalidArgumentsException(sprintf('%d %s ids: at most %d per call.', count($ids), $what, $max), 'Split the list over several calls.');
        }

        return $ids;
    }

    /**
     * @return list<mixed>
     */
    private static function entries(Args $args, string $key, int $max, string $what): array
    {
        $entries = $args->raw($key);
        if (!is_array($entries) || !array_is_list($entries) || [] === $entries) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" must be a non-empty array of {%s_id, fields}.', $key, $what), null, [$key => 'invalid']);
        }
        if (count($entries) > $max) {
            throw new InvalidArgumentsException(sprintf('%d entries: at most %d %s per call.', count($entries), $max, $key), 'Split the list over several calls.');
        }

        return $entries;
    }

    private static function entryId(mixed $entry, string $key, string $label): int
    {
        if (!is_array($entry) || !isset($entry[$key]) || !is_int($entry[$key]) || $entry[$key] <= 0) {
            throw new InvalidArgumentsException(sprintf('%s: give a %s.', $label, $key));
        }

        return $entry[$key];
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(mixed $entry, string $label, string $help): array
    {
        $fields = is_array($entry) ? ($entry['fields'] ?? null) : null;
        if (null !== $fields && !is_array($fields)) {
            throw new InvalidArgumentsException(sprintf('%s: fields must be an object. %s', $label, $help));
        }

        return array_filter(is_array($fields) ? $fields : [], static fn (mixed $key): bool => is_string($key), ARRAY_FILTER_USE_KEY);
    }
}
