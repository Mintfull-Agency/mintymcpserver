<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Catalog\CatalogWriter;
use Mintfull\MintyMcpServer\Catalog\PartialWrite;
use Mintfull\MintyMcpServer\Catalog\ProductFilter;
use Mintfull\MintyMcpServer\Catalog\ProductFinder;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\Support\Args;

/**
 * Sorting the catalogue in bulk: select products with a rich filter, then add them to a
 * category, take them out, change their main category, or switch them on or off.
 */
final class CatalogTools implements ToolProviderInterface
{
    public const FILTER_HELP = 'Filter (every criterion given must match; inside a list, any value matches): product_ids, references, eans (lists; '
        . 'a reference or EAN-13 of a combination finds its product too, see catalog_get_product_images for the combination); '
        . 'manufacturer_ids, supplier_ids (lists of ids); category_ids (products in any of these categories); name_contains, '
        . 'description_contains (text); features (list of {"feature": "Skin type", "value": "Dry"}, names as shown in the shop language); '
        . 'price_min, price_max (price before tax); in_stock, active, has_images (true/false; has_images false = products without any photo '
        . 'on this shop). Brand ids come from manufacturers_list, category ids from categories_list (or pb_search_link_target when '
        . 'PrettyBlocks is installed).';
    public const FILTER_SCHEMA = [
        'type' => 'object',
        'description' => 'Selection of products',
        'properties' => [
            'product_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1]],
            'references' => ['type' => 'array', 'items' => ['type' => 'string']],
            'eans' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'EAN-13 of the product or of one of its combinations'],
            'manufacturer_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1]],
            'supplier_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1]],
            'category_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1]],
            'name_contains' => ['type' => 'string'],
            'description_contains' => ['type' => 'string'],
            'features' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => ['feature' => ['type' => 'string'], 'value' => ['type' => 'string']],
                    'required' => ['feature', 'value'],
                ],
            ],
            'price_min' => ['type' => 'number', 'minimum' => 0],
            'price_max' => ['type' => 'number', 'minimum' => 0],
            'in_stock' => ['type' => 'boolean'],
            'has_images' => ['type' => 'boolean', 'description' => 'false: products without any photo on this shop'],
            'active' => ['type' => 'boolean'],
        ],
        'additionalProperties' => false,
    ];

    private const MAX_PRODUCTS = 1000;
    private const SAMPLE = 20;
    private const ACTIONS = ['add_to_category', 'remove_from_category', 'set_default_category', 'activate', 'deactivate'];
    private const CATEGORY_ACTIONS = ['add_to_category', 'remove_from_category', 'set_default_category'];

    public function __construct(
        private readonly ProductFinder $finder,
        private readonly CatalogWriter $writer,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(new ProductFinder(), new CatalogWriter(), $logger);
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'catalog_find_products',
                'Catalog: find products',
                'List the products of this shop matching a filter, with their reference, MPN, the reference given by their default supplier, '
                . 'brand, main category, price before tax, stock and status. '
                . self::FILTER_HELP . ' Use it to check a selection before catalog_update_products. For a quick search by text or barcode, '
                . 'products_search is enough; for every detail of one product, use product_get.',
                [
                    'filter' => self::FILTER_SCHEMA,
                    'limit' => Schema::integer('Products listed, 100 at most (default 50).', 1, 100),
                    'offset' => Schema::integer('Products skipped, to read the next page.', 0),
                ],
                [],
                Capability::PRODUCTS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->findProducts($args, $ctx)
            ),
            new ToolDefinition(
                'catalog_update_products',
                'Catalog: update products in bulk',
                'Apply one action to every product of this shop matching a filter. Actions: add_to_category (an extra category, the main one '
                . 'does not change), remove_from_category (a product never leaves its main category), set_default_category (becomes the main '
                . 'category; the product is added to it), activate, deactivate. ' . self::FILTER_HELP . ' Always run it first with dry_run '
                . 'true, tell the user the action and the number of products, and wait for their go before running it with dry_run false. '
                . 'The result lists the product ids changed, to undo with the opposite action; set_default_category also gives '
                . 'previous_default_categories (set each group back with set_default_category) and added_to_category (then take those '
                . 'out with remove_from_category). At most 1000 matching products per call. Category membership is shared by every shop of a product: the employee must manage all of them. '
                . 'To change one product\'s full data (prices, stock, the whole list of categories at once), use product_update instead.',
                [
                    'filter' => self::FILTER_SCHEMA,
                    'action' => Schema::enum(self::ACTIONS, 'Action applied to every product of the selection.'),
                    'category_id' => Schema::id('Category of add_to_category, remove_from_category and set_default_category.'),
                    'dry_run' => Schema::boolean('true (default): count only, nothing is written.'),
                ],
                ['filter', 'action'],
                Capability::PRODUCTS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->updateProducts($args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: true
            ),
            new ToolDefinition(
                'catalog_create_category',
                'Catalog: create a category',
                'Create a category on this shop, under the home category or a given parent, with the same name in every language. Does '
                . 'nothing if the parent already has a category of that name: its id is returned (created false). Then fill it with '
                . 'catalog_update_products. Ask the user to confirm the name and the parent first. Unlike category_create (which always '
                . 'creates a new category, with texts per language, description and SEO), this one never makes a duplicate: use it to '
                . 'prepare a bulk sort, and catalog_update_category_texts or category_update to write its texts afterwards.',
                [
                    'name' => Schema::string('Category name, used in every language (rename it in the other languages with catalog_update_category_texts).'),
                    'parent_id' => Schema::id('Parent category (see categories_list). Defaults to the home category of the shop.'),
                    'active' => Schema::boolean('Visible on the shop (default true).'),
                ],
                ['name'],
                Capability::CATEGORIES_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->createCategory($args, $ctx),
                readOnly: false,
                destructive: false,
                idempotent: true
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function findProducts(Args $args, AuthContext $ctx): array
    {
        $filter = self::filter($args, false);
        $limit = (int) $args->int('limit', 50, 1, 100);
        $offset = (int) $args->int('offset', 0, 0);
        $total = $this->finder->count($ctx->idShop, $ctx->idLang, $filter);
        $ids = $offset < $total ? $this->finder->page($ctx->idShop, $ctx->idLang, $filter, $limit, $offset) : [];

        return [
            'total' => $total,
            'products' => $this->finder->describe($ctx->idShop, $ctx->idLang, $ids),
            'next_offset' => $offset + $limit < $total ? $offset + $limit : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function updateProducts(Args $args, AuthContext $ctx): array
    {
        $action = $args->requireEnum('action', self::ACTIONS);
        $selection = self::filter($args, true);
        if ($selection->isEmpty()) {
            throw new InvalidArgumentsException(
                'Give at least one criterion: a bulk change never applies to the whole catalogue.',
                'Narrow the selection with the filter (for example category_ids or product_ids).',
                ['filter' => 'empty']
            );
        }
        $categoryId = $args->int('category_id', null, 1);
        $dryRun = (bool) $args->bool('dry_run', true);
        $idShop = $ctx->idShop;
        $idLang = $ctx->idLang;

        $category = null;
        if (in_array($action, self::CATEGORY_ACTIONS, true)) {
            if (null === $categoryId) {
                throw new InvalidArgumentsException(sprintf('%s needs a category_id.', $action), 'Find the category id with categories_list.', ['category_id' => 'required']);
            }
            $category = $this->writer->category($idShop, $categoryId, $idLang);
        }

        // At most MAX + 1 ids are loaded: enough to know the selection is too large, before any IN (...) query.
        $matched = $this->finder->page($idShop, $idLang, $selection, self::MAX_PRODUCTS + 1);
        if (count($matched) > self::MAX_PRODUCTS) {
            throw new InvalidArgumentsException(
                sprintf('More than %d products match: at most %d per call, narrow the selection.', self::MAX_PRODUCTS, self::MAX_PRODUCTS),
                'Add criteria (for example active, category_ids or a price range) or split the selection over several calls. Nothing was changed.'
            );
        }
        [$changed, $unchanged, $notes] = $this->plan($idShop, $action, $categoryId, $matched);

        // Category membership (category_product) is shared by every shop of a product.
        $sharedWrite = $this->sharedWrite($action, (int) $categoryId, $changed);
        $refusal = self::shopRefusal($this->writer->productShops($sharedWrite), $ctx);

        $result = ['action' => $action, 'category' => $category, 'matched' => count($matched), 'unchanged' => $unchanged, 'notes' => $notes, 'dry_run' => $dryRun];
        if ($dryRun) {
            if (null !== $refusal) {
                $result['notes'][] = sprintf('Not allowed for your account: %s %s', $refusal->getMessage(), (string) $refusal->hint());
            }

            return $result + ['would_change' => count($changed), 'sample' => $this->finder->describe($idShop, $idLang, array_slice($changed, 0, self::SAMPLE))];
        }
        if (null !== $refusal) {
            throw $refusal;
        }

        $previous = 'set_default_category' === $action ? self::groupByCategory($this->writer->defaults($idShop, $changed)) : null;
        $added = null;
        try {
            match ($action) {
                'add_to_category' => $this->writer->addToCategory((int) $categoryId, $changed),
                'remove_from_category' => $this->writer->removeFromCategory((int) $categoryId, $changed),
                'set_default_category' => $added = $this->writer->setDefaultCategory($idShop, (int) $categoryId, $changed),
                'activate' => $this->writer->setActive($idShop, $changed, true),
                // deactivate: requireEnum() already refused anything else.
                default => $this->writer->setActive($idShop, $changed, false),
            };
        } catch (PartialWrite $e) {
            $this->logger->error(sprintf('catalog_update_products: %s stopped half-way: %s', $action, $e->getMessage()), [
                'id_shop' => $idShop,
                'id_category' => $categoryId,
                'done' => $e->done,
            ], (int) $ctx->employee->id);
            throw new ToolException(
                sprintf('%s stopped half-way. %s', $action, $e->done)
                    . (null === $previous ? '' : ' Main categories before the call, by category: ' . (string) json_encode($previous) . '.'),
                'Check the products with catalog_find_products, then finish or undo with the same tool. Details are in Advanced Parameters > Logs.'
            );
        }
        if ([] !== $changed) {
            $this->logger->info(sprintf('catalog_update_products: %s on %d products', $action, count($changed)), [
                'id_shop' => $idShop,
                'id_employee' => (int) $ctx->employee->id,
                'id_category' => $categoryId,
                'product_ids' => implode(',', $changed),
            ]);
        }

        $result += ['changed' => count($changed), 'changed_product_ids' => $changed]
            + (null === $previous ? [] : ['previous_default_categories' => $previous, 'added_to_category' => $added ?? []]);
        // Last: everything is written and the result built, a failing module hook can only cost a note.
        if (!$this->notify($changed, $ctx)) {
            $result['notes'][] = 'Everything above was saved, but a module failed on the "product saved" signal: search index or caches may lag. Details are in Advanced Parameters > Logs.';
        }

        return $result;
    }

    /**
     * The "product saved" signal, after every write: a failure is logged, never thrown.
     *
     * @param list<int> $productIds
     */
    private function notify(array $productIds, AuthContext $ctx): bool
    {
        try {
            $this->writer->notify($productIds);

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('catalog_update_products: actionProductSave hook failed after the write: ' . $e->getMessage(), [
                'id_shop' => $ctx->idShop,
                'file' => $e->getFile() . ':' . $e->getLine(),
            ], (int) $ctx->employee->id);

            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function createCategory(Args $args, AuthContext $ctx): array
    {
        $name = $args->requireString('name');
        $parentId = $args->int('parent_id', null, 1);
        $active = (bool) $args->bool('active', true);
        $idShop = $ctx->idShop;
        $idLang = $ctx->idLang;

        $idParent = $parentId ?? $this->writer->homeCategory($idShop);
        $parent = $this->writer->category($idShop, $idParent, $idLang);

        $existing = $this->writer->childrenByName($idShop, $idLang, $idParent)[mb_strtolower(trim($name))] ?? null;
        if (null !== $existing) {
            return ['category' => ['id' => $existing, 'name' => trim($name)], 'parent' => $parent, 'created' => false];
        }
        $idCategory = $this->writer->createCategory($idShop, $name, $idParent, $active);
        $this->logger->info(sprintf('catalog_create_category: category %d "%s" created', $idCategory, trim($name)), [
            'id_shop' => $idShop,
            'id_employee' => (int) $ctx->employee->id,
            'id_category' => $idCategory,
            'id_parent' => $idParent,
        ]);

        return ['category' => $this->writer->category($idShop, $idCategory, $idLang), 'parent' => $parent, 'created' => true, 'active' => $active];
    }

    public static function filter(Args $args, bool $required): ProductFilter
    {
        $raw = $args->raw('filter');
        if (null === $raw) {
            if ($required) {
                throw new InvalidArgumentsException('Argument "filter" is required.', self::FILTER_HELP, ['filter' => 'required']);
            }
            $raw = [];
        }
        if (!is_array($raw) || ([] !== $raw && array_is_list($raw))) {
            throw new InvalidArgumentsException(
                'Argument "filter" must be an object of criteria, e.g. {"category_ids": [12], "active": true}.',
                self::FILTER_HELP,
                ['filter' => 'not an object']
            );
        }

        return ProductFilter::fromArray($raw);
    }

    /**
     * Products whose category membership the action writes: that row is shared by every shop of the product.
     * The main category and the status are per shop (product_shop).
     *
     * @param list<int> $changed
     *
     * @return list<int>
     */
    private function sharedWrite(string $action, int $categoryId, array $changed): array
    {
        return match ($action) {
            'add_to_category', 'remove_from_category' => $changed,
            'set_default_category' => array_values(array_diff($changed, $this->writer->inCategory($categoryId, $changed))),
            default => [],
        };
    }

    /**
     * The refusal the multistore rule gives for these shops, without throwing it: a dry run reports it.
     *
     * @param list<int> $shopIds
     */
    private static function shopRefusal(array $shopIds, AuthContext $ctx): ?ForbiddenException
    {
        try {
            ShopAuthority::assertManagesAll($shopIds, $ctx->employee, 'product selection');
        } catch (ForbiddenException $e) {
            return $e;
        }

        return null;
    }

    /**
     * Products the action changes, the ones it leaves as they are, and why.
     *
     * @param list<int> $matched
     *
     * @return array{list<int>, int, list<string>}
     */
    private function plan(int $idShop, string $action, ?int $categoryId, array $matched): array
    {
        $notes = [];
        switch ($action) {
            case 'add_to_category':
                $changed = array_values(array_diff($matched, $this->writer->inCategory((int) $categoryId, $matched)));
                break;
            case 'remove_from_category':
                $in = $this->writer->inCategory((int) $categoryId, $matched);
                // Membership is shared by every shop: a product whose main category this is on ANY shop keeps it.
                $main = $this->writer->mainOnAnyShop((int) $categoryId, $in);
                $changed = array_values(array_diff($in, $main));
                if ([] !== $main) {
                    $notes[] = sprintf(
                        '%d products keep the category: it is their main one on this shop or on another shop (ids %s). Change their main category there first.',
                        count($main),
                        implode(',', array_slice($main, 0, 50))
                    );
                }
                break;
            case 'set_default_category':
                $changed = array_keys(array_filter($this->writer->defaults($idShop, $matched), static fn (int $id): bool => $id !== $categoryId));
                break;
            default:
                $changed = $this->writer->withStatus($idShop, $matched, 'activate' !== $action);
        }

        return [$changed, count($matched) - count($changed), $notes];
    }

    /**
     * @param array<int, int> $defaults category by product
     *
     * @return array<int, list<int>> products by category
     */
    private static function groupByCategory(array $defaults): array
    {
        $grouped = [];
        foreach ($defaults as $idProduct => $idCategory) {
            $grouped[$idCategory][] = $idProduct;
        }

        return $grouped;
    }
}
