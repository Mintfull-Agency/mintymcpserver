<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Catalog\CatalogWriter;
use Mintfull\MintyMcpServer\Catalog\PartialWrite;
use Mintfull\MintyMcpServer\Catalog\ProductCarrierPlan;
use Mintfull\MintyMcpServer\Catalog\ProductCarrierRepository;
use Mintfull\MintyMcpServer\Catalog\ProductFilter;
use Mintfull\MintyMcpServer\Catalog\ProductFinder;
use Mintfull\MintyMcpServer\Catalog\ProductRedirect;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Repository\CatalogRepository;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\Support\Args;

/**
 * Sorting the catalogue in bulk: select products with a rich filter, then add them to a
 * category, take them out, change their main category, switch them on or off, set their brand,
 * their MPN, or the carriers ticked on them.
 */
final class CatalogTools implements ToolProviderInterface
{
    public const FILTER_HELP = 'Filter (every criterion given must match; inside a list, any value matches): product_ids, references, eans (lists; '
        . 'a reference or EAN-13 of a combination finds its product too, see catalog_get_product_images for the combination); '
        . 'manufacturer_ids, supplier_ids (lists of ids); category_ids (products in any of these categories); name_contains, '
        . 'description_contains (text); features (list of {"feature": "Skin type", "value": "Dry"}, names as shown in the shop language); '
        . 'price_min, price_max (price before tax); in_stock, active, has_images (true/false; has_images false = products without any photo '
        . 'on this shop); carrier_ids (products with any of these carriers ticked on this shop); has_carriers (false = no enabled carrier '
        . 'ticked on this shop, none or only disabled ones, so the product accepts every carrier). Brand ids come from manufacturers_list, category ids from categories_list '
        . '(or pb_search_link_target when PrettyBlocks is installed), carrier ids from carriers_list.';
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
            'carrier_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'description' => 'Products with any of these carriers ticked on this shop'],
            'has_carriers' => ['type' => 'boolean', 'description' => 'false: products with no enabled carrier ticked on this shop, none or only disabled ones (they accept every carrier)'],
        ],
        'additionalProperties' => false,
    ];

    private const MAX_PRODUCTS = 1000;
    /** Matching products allowed when the call changes them in steps (max_changes); each call still changes at most MAX_PRODUCTS. */
    private const MAX_PRODUCTS_IN_STEPS = 10000;
    private const SAMPLE = 20;
    private const ACTIONS = [
        'add_to_category', 'remove_from_category', 'set_default_category', 'activate', 'deactivate', 'set_brand', 'copy_supplier_reference_to_mpn',
        ProductCarrierPlan::ADD, ProductCarrierPlan::REMOVE, ProductCarrierPlan::SET, ProductCarrierPlan::CLEAR,
    ];
    /** Size of the product mpn column and ProductSettings::MAX_MPN_LENGTH (Validate::isMpn) on PrestaShop 8.1+. */
    private const MAX_MPN_LENGTH = 40;
    /** Written by SQL and told to the history product by product: one call changes no more than a change set keeps. */
    private const RECORDED_ACTIONS = [
        'set_brand', 'copy_supplier_reference_to_mpn',
        ProductCarrierPlan::ADD, ProductCarrierPlan::REMOVE, ProductCarrierPlan::SET, ProductCarrierPlan::CLEAR,
    ];
    /** Ids listed in a note before the rest is only counted. */
    private const NOTE_IDS = 50;
    private const CATEGORY_ACTIONS = ['add_to_category', 'remove_from_category', 'set_default_category'];

    public function __construct(
        private readonly ProductFinder $finder,
        private readonly CatalogWriter $writer,
        private readonly ModuleLogger $logger,
        private readonly ProductCarrierRepository $carriers = new ProductCarrierRepository(),
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $carriers = new ProductCarrierRepository();

        return new self(new ProductFinder($carriers), new CatalogWriter(new CatalogRepository($db)), $logger, $carriers);
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'catalog_find_products',
                'Catalog: find products',
                'List the products of this shop matching a filter, with their reference, MPN, the reference given by their default supplier, '
                . 'brand, main category, price before tax, stock, status and the carriers ticked on this shop (all_carriers true: none is ticked, '
                . 'so the product accepts every carrier; a ticked carrier with active false is offered nowhere). '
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
                . 'category; the product is added to it), activate, deactivate (with redirect_type, also sets what visitors of the product '
                . 'page get while it is disabled: 301-category without redirect_target_id sends each one to its own main category), '
                . 'set_brand (manufacturer_id, 0 removes the brand), '
                . 'copy_supplier_reference_to_mpn (the reference supplier_id gives the product itself becomes its MPN; products that '
                . 'already have another MPN keep it unless overwrite_mpn is true; references longer than 40 characters are skipped; '
                . 'combinations keep their own MPN); add_carriers, remove_carriers, set_carriers (carriers: ids or names from carriers_list; '
                . 'set_carriers makes them the only ones ticked) and clear_carriers (unticks them all) change the carriers ticked on the product '
                . 'page (Shipping > Carriers), on this shop only. Two PrestaShop rules to tell the user before any carrier change: a product with '
                . 'no enabled carrier ticked (none, or only disabled ones) accepts every carrier of the shop (so add_carriers on such a product '
                . 'restricts it to the carriers given, clear_carriers opens it to all of them, and remove_carriers never unticks the last enabled '
                . 'carrier of a product, which would open it to all, the removed one included); a disabled carrier is offered nowhere, even on '
                . 'the products where it is ticked. A ticked carrier is then offered only where its zones, groups and ranges allow. The dry '
                . 'run says which products each rule concerns. ' . self::FILTER_HELP . ' Always run it first with dry_run '
                . 'true, tell the user the action and the number of products, and wait for their go before running it with dry_run false. '
                . 'The result lists the product ids changed, to undo with the opposite action; set_default_category also gives '
                . 'previous_default_categories (set each group back with set_default_category) and added_to_category (then take those '
                . 'out with remove_from_category); deactivate with redirect_type gives previous_redirects (undo with change_revert); '
                . 'set_brand gives previous_brands (set each group back with set_brand); '
                . 'copy_supplier_reference_to_mpn gives previous_mpns and the carrier actions previous_carriers (undo with change_revert from '
                . 'the history). At most ' . self::MAX_PRODUCTS . ' matching products per call, and set_brand, copy_supplier_reference_to_mpn, '
                . 'the carrier actions and deactivate with redirect_type change at most ' . ChangeRecording::MAX_OBJECTS . ' of them, so that change_revert can undo the whole '
                . 'call. For a larger selection, give max_changes: each call changes that many products at most (lowest ids first) and '
                . 'gives remaining; call again with the same arguments until remaining is 0 (up to ' . self::MAX_PRODUCTS_IN_STEPS . ' matching '
                . 'products). The dry run then gives calls, the number of calls needed, each one a change set of its own in the history: tell '
                . 'the user before their go, which covers all of them. Category membership, brand and MPN are shared by every '
                . 'shop of a product: the employee must manage all of them. '
                . 'To change one product\'s full data (prices, stock, the whole list of categories at once), use product_update instead.',
                [
                    'filter' => self::FILTER_SCHEMA,
                    'action' => Schema::enum(self::ACTIONS, 'Action applied to every product of the selection.'),
                    'category_id' => Schema::id('Category of add_to_category, remove_from_category and set_default_category.'),
                    'manufacturer_id' => Schema::integer('Brand of set_brand (see manufacturers_list), 0 to remove the brand.', 0),
                    'supplier_id' => Schema::id('Supplier of copy_supplier_reference_to_mpn (see suppliers_list).'),
                    'overwrite_mpn' => Schema::boolean('copy_supplier_reference_to_mpn: also replace an MPN already set (default false).'),
                    'carriers' => [
                        'type' => 'array',
                        'items' => ['anyOf' => [['type' => 'integer', 'minimum' => 1], ['type' => 'string']]],
                        'maxItems' => ProductCarrierPlan::MAX_DESIGNATIONS,
                        'description' => 'Carriers of add_carriers, remove_carriers and set_carriers: ids or names, as carriers_list gives them '
                            . '(an id of an older version of an edited carrier names it too; a name made of digits only is read as an id, give '
                            . 'that carrier\'s id instead).',
                    ],
                    'redirect_type' => Schema::enum(
                        ProductRedirect::TYPES,
                        'deactivate only: what visitors of the product pages get once disabled (see product_update). 301-category or '
                        . '302-category without redirect_target_id: each product\'s own main category; 301/302-product needs redirect_target_id.'
                    ),
                    'redirect_target_id' => Schema::id('deactivate with a 301/302 redirect_type: the enabled product or category every product is sent to.'),
                    'max_changes' => Schema::integer(
                        'Change at most this many products in this call (lowest ids first), for a selection too large for one call; '
                        . 'remaining gives the products left for the next calls with the same arguments. Capped at '
                        . ChangeRecording::MAX_OBJECTS . ' for the actions recorded product by product.',
                        1,
                        self::MAX_PRODUCTS
                    ),
                    'dry_run' => Schema::boolean('true (default): count only, nothing is written.', true),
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
        $maxChanges = $args->int('max_changes', null, 1, self::MAX_PRODUCTS);
        $idShop = $ctx->idShop;
        $idLang = $ctx->idLang;

        $category = null;
        if (in_array($action, self::CATEGORY_ACTIONS, true)) {
            if (null === $categoryId) {
                throw new InvalidArgumentsException(sprintf('%s needs a category_id.', $action), 'Find the category id with categories_list.', ['category_id' => 'required']);
            }
            $category = $this->writer->category($idShop, $categoryId, $idLang);
        }
        $manufacturerId = $args->int('manufacturer_id', null, 0);
        $supplierId = $args->int('supplier_id', null, 1);
        $overwriteMpn = (bool) $args->bool('overwrite_mpn', false);
        $target = null;
        if ('set_brand' === $action) {
            if (null === $manufacturerId) {
                throw new InvalidArgumentsException('set_brand needs a manufacturer_id (0 removes the brand).', 'Find the brand id with manufacturers_list.', ['manufacturer_id' => 'required']);
            }
            $target = ['brand' => 0 === $manufacturerId ? null : $this->writer->manufacturer($idShop, $manufacturerId)];
        } elseif ('copy_supplier_reference_to_mpn' === $action) {
            if (null === $supplierId) {
                throw new InvalidArgumentsException('copy_supplier_reference_to_mpn needs a supplier_id.', 'Find the supplier id with suppliers_list.', ['supplier_id' => 'required']);
            }
            $target = ['supplier' => $this->writer->supplier($idShop, $supplierId), 'overwrite_mpn' => $overwriteMpn];
        }
        $isCarrierAction = in_array($action, ProductCarrierPlan::ACTIONS, true);
        $carriers = [];
        if ($isCarrierAction) {
            $carriers = $this->carrierTarget($action, $args, $idShop);
            $target = ['carriers' => array_map(static fn (array $c): array => ['id' => $c['id'], 'name' => $c['name'], 'active' => $c['active']], $carriers)];
        }
        $redirect = $this->redirect($args, $action, $idShop);
        // deactivate with a redirect: activate does not put the redirects back, only change_revert does,
        // so the call stays within what the history can undo.
        $isRecorded = in_array($action, self::RECORDED_ACTIONS, true) || null !== $redirect;
        if (null !== $redirect) {
            $target = ['redirect' => [
                'redirect_type' => $redirect->type,
                'redirect_target_id' => ProductRedirect::hasTarget($redirect->type) ? $redirect->targetId : null,
                'when_disabled' => ProductRedirect::describe($redirect->type, $redirect->targetId, self::shopRedirectDefault($idShop)),
            ]];
        }

        // At most MAX + 1 ids are loaded: enough to know the selection is too large, before any IN (...) query.
        $maxMatched = null === $maxChanges ? self::MAX_PRODUCTS : self::MAX_PRODUCTS_IN_STEPS;
        $matched = $this->finder->page($idShop, $idLang, $selection, $maxMatched + 1);
        if (count($matched) > $maxMatched) {
            throw null === $maxChanges
                ? new InvalidArgumentsException(
                    sprintf('More than %d products match: at most %d per call, narrow the selection.', self::MAX_PRODUCTS, self::MAX_PRODUCTS),
                    sprintf('Add criteria (for example active, category_ids or a price range), or give max_changes to change them over several calls (up to %d matching products). Nothing was changed.', self::MAX_PRODUCTS_IN_STEPS)
                )
                : new InvalidArgumentsException(
                    sprintf('More than %d products match, even over several calls: narrow the selection.', self::MAX_PRODUCTS_IN_STEPS),
                    'Add criteria (for example active, category_ids or a price range). Nothing was changed.'
                );
        }
        $carrierState = null;
        if ($isCarrierAction) {
            [$changed, $notes, $carrierState] = $this->planCarriers($idShop, $action, $matched, $carriers);
            $unchanged = count($matched) - count($changed);
            $mpns = [];
            $skipped = [];
        } else {
            [$changed, $unchanged, $notes, $mpns, $skipped] = $this->plan($idShop, $action, $categoryId, $matched, (int) $manufacturerId, (int) $supplierId, $overwriteMpn, $redirect);
        }
        // In steps: this call changes the first products (lowest ids); the same call again changes the next ones, since the
        // products already changed are left as they are.
        $toChange = count($changed);
        $remaining = [];
        if (null !== $maxChanges) {
            $step = $isRecorded ? min($maxChanges, ChangeRecording::MAX_OBJECTS) : $maxChanges;
            $changed = array_slice($changed, 0, $step);
            $mpns = array_intersect_key($mpns, array_flip($changed));
            $left = $toChange - count($changed);
            $remaining = ['remaining' => $left];
            if ($dryRun) {
                $remaining['calls'] = (int) ceil($toChange / $step);
            }
            if ($left > 0) {
                $notes[] = sprintf(
                    $dryRun
                        ? 'In steps: %4$d products to change, %2$d per call, so %1$d calls with the same arguments, each one a change set of its own in '
                            . 'the history (changes_revert_batch undoes them together). The notes above count all %4$d products; would_change and the sample, this call only.'
                        : 'In steps: %3$d products are left, for %1$d more calls with the same arguments (%2$d per call). The notes above count the %4$d '
                            . 'products this call started from, not only those it changed.',
                    (int) ceil(($dryRun ? $toChange : $left) / $step),
                    $step,
                    $left,
                    $toChange
                );
            }
        }
        // Beyond this the history marks the call too large to be undone: refused, the dry run included, as above.
        if ($isRecorded && count($changed) > ChangeRecording::MAX_OBJECTS) {
            throw new InvalidArgumentsException(
                sprintf('%s would change %d products: at most %d per call, so that change_revert can undo it.', $action, count($changed), ChangeRecording::MAX_OBJECTS),
                sprintf(
                    'Give max_changes %d and call again with the same arguments until remaining is 0, or narrow the selection (for example with category_ids, a price range or product_ids). Nothing was changed.',
                    ChangeRecording::MAX_OBJECTS
                )
            );
        }

        // Category membership (category_product) is shared by every shop of a product.
        $sharedWrite = $this->sharedWrite($action, (int) $categoryId, $changed);
        $refusal = self::shopRefusal($this->writer->productShops($sharedWrite), $ctx);

        $result = ['action' => $action, 'category' => $category] + ($target ?? []) + ['matched' => count($matched), 'unchanged' => $unchanged]
            + ([] === $skipped ? [] : ['skipped' => $skipped]) + ['notes' => $notes, 'dry_run' => $dryRun];
        $isMpnCopy = 'copy_supplier_reference_to_mpn' === $action;
        $previousMpns = $isMpnCopy ? $this->writer->mpns($changed) : [];
        if ($dryRun) {
            if (null !== $refusal) {
                $result['notes'][] = sprintf('Not allowed for your account: %s %s', $refusal->getMessage(), (string) $refusal->hint());
            }

            return $result + ['would_change' => count($changed)] + $remaining
                + ['sample' => $this->finder->describe($idShop, $idLang, array_slice($changed, 0, self::SAMPLE))]
                + ([] === $mpns ? [] : ['sample_mpns' => self::mpnSample($mpns, $previousMpns)])
                + (null === $carrierState ? [] : ['sample_carriers' => self::carrierSample(array_slice($changed, 0, self::SAMPLE), $carrierState)]);
        }
        if (null !== $refusal) {
            throw $refusal;
        }

        $previous = 'set_default_category' === $action ? self::groupByCategory($this->writer->defaults($idShop, $changed)) : null;
        // A list, not a map keyed by brand id: "no brand" is id 0, which JSON would turn into a plain array.
        $previousBrands = null;
        if ('set_brand' === $action) {
            $previousBrands = [];
            foreach (self::groupByCategory($this->writer->manufacturers($changed)) as $idBrand => $ids) {
                $previousBrands[] = ['manufacturer_id' => $idBrand, 'product_ids' => $ids];
            }
        }
        $previousRedirects = null === $redirect ? null : self::groupRedirects($this->writer->redirects($idShop, $changed));
        $added = null;
        try {
            match ($action) {
                'add_to_category' => $this->writer->addToCategory((int) $categoryId, $changed),
                'remove_from_category' => $this->writer->removeFromCategory((int) $categoryId, $changed),
                'set_default_category' => $added = $this->writer->setDefaultCategory($idShop, (int) $categoryId, $changed),
                'activate' => $this->writer->setActive($idShop, $changed, true),
                'set_brand' => $this->writer->setManufacturer($changed, (int) $manufacturerId),
                'copy_supplier_reference_to_mpn' => $this->writer->setMpns($mpns),
                ProductCarrierPlan::ADD => $this->carriers->add($idShop, $changed, array_column($carriers, 'id_reference')),
                ProductCarrierPlan::REMOVE => $this->carriers->remove($idShop, $changed, array_column($carriers, 'id_reference')),
                ProductCarrierPlan::SET => $this->carriers->set($idShop, $changed, array_column($carriers, 'id_reference')),
                ProductCarrierPlan::CLEAR => $this->carriers->set($idShop, $changed, []),
                // deactivate: requireEnum() already refused anything else.
                default => $this->writer->setActive($idShop, $changed, false, $redirect),
            };
        } catch (PartialWrite $e) {
            $this->logger->error(sprintf('catalog_update_products: %s stopped half-way: %s', $action, $e->getMessage()), [
                'id_shop' => $idShop,
                'id_category' => $categoryId,
                'id_manufacturer' => $manufacturerId,
                'id_supplier' => $supplierId,
                'id_carrier_references' => implode(',', array_column($carriers, 'id_reference')),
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
                'id_manufacturer' => $manufacturerId,
                'id_supplier' => $supplierId,
                'id_carrier_references' => implode(',', array_column($carriers, 'id_reference')),
                'product_ids' => implode(',', $changed),
            ]);
        }

        $result += ['changed' => count($changed)] + $remaining + ['changed_product_ids' => $changed]
            + (null === $previous ? [] : ['previous_default_categories' => $previous, 'added_to_category' => $added ?? []])
            + (null === $carrierState ? [] : ['previous_carriers' => ProductCarrierPlan::previous($carrierState['current'], $changed, $carrierState['known'])])
            + (null === $previousBrands ? [] : ['previous_brands' => $previousBrands])
            + (null === $previousRedirects ? [] : ['previous_redirects' => $previousRedirects])
            // Empty MPNs are kept (undoing writes them back) and an empty map stays a JSON object.
            + ($isMpnCopy ? ['previous_mpns' => [] === $previousMpns ? new \stdClass() : $previousMpns] : []);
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
     * Products whose shared data the action writes: category membership, brand and MPN are shared by every
     * shop of the product. The main category and the status are per shop (product_shop), and so are the
     * carriers ticked (product_carrier).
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
            'set_brand', 'copy_supplier_reference_to_mpn' => $changed,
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
     * @return array{list<int>, int, list<string>, array<int, string>, array<string, list<int>>} changed, unchanged (the skipped
     *         ones included), notes, the new MPN by product, and the products left out by reason
     */
    private function plan(int $idShop, string $action, ?int $categoryId, array $matched, int $manufacturerId, int $supplierId, bool $overwriteMpn, ?ProductRedirect $redirect = null): array
    {
        $notes = [];
        $mpns = [];
        $skipped = [];
        switch ($action) {
            case 'set_brand':
                $changed = array_keys(array_filter($this->writer->manufacturers($matched), static fn (int $id): bool => $id !== $manufacturerId));
                break;
            case 'copy_supplier_reference_to_mpn':
                [$mpns, $notes] = $this->planMpns($supplierId, $matched, $overwriteMpn);
                $changed = array_keys($mpns);
                break;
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
                $note = $this->mainCategoryRedirectNote($idShop, (int) $categoryId, $changed);
                if (null !== $note) {
                    $notes[] = $note;
                }
                break;
            default:
                $changed = $this->writer->withStatus($idShop, $matched, 'activate' !== $action);
                if (null !== $redirect) {
                    [$changed, $notes, $skipped] = $this->planRedirect($idShop, $matched, $changed, $redirect);
                }
        }

        return [$changed, count($matched) - count($changed), $notes, $mpns, $skipped];
    }

    /**
     * deactivate with a redirect: the enabled products, and the disabled ones whose redirect differs.
     * The target product itself is left out, and so is, for a redirect to the main category, a product
     * whose main category visitors cannot reach (disabled, a root or not on the shop): they would get a 404.
     *
     * @param list<int> $matched
     * @param list<int> $enabled the products of the selection still enabled on the shop
     *
     * @return array{list<int>, list<string>, array<string, list<int>>} changed, notes, products left out by reason
     */
    private function planRedirect(int $idShop, array $matched, array $enabled, ProductRedirect $redirect): array
    {
        $notes = [];
        $skipped = [];
        $current = $this->writer->redirects($idShop, $matched);
        $changed = [];
        foreach ($matched as $idProduct) {
            if ($redirect->isProduct() && $idProduct === $redirect->targetId) {
                $notes[] = sprintf('Product %d is the redirect target: it is left as it is.', $idProduct);
                continue;
            }
            $now = $current[$idProduct] ?? null;
            $same = null !== $now && $now['redirect_type'] === $redirect->type && $now['redirect_target_id'] === $redirect->targetId;
            if (!$same || in_array($idProduct, $enabled, true)) {
                $changed[] = $idProduct;
            }
        }
        if ($redirect->isCategory() && 0 === $redirect->targetId) {
            $unreachable = $this->writer->withUnreachableMainCategory($idShop, $changed);
            if ([] !== $unreachable) {
                $changed = array_values(array_diff($changed, $unreachable));
                $skipped['main_category_unreachable'] = $unreachable;
                $more = count($unreachable) - self::NOTE_IDS;
                $notes[] = sprintf(
                    'Left as they are, %d products: their main category is disabled, a root or missing from this shop, so their visitors '
                    . 'would land on an error page (ids %s). Give them another main category first, or pass redirect_target_id.',
                    count($unreachable),
                    implode(',', array_slice($unreachable, 0, self::NOTE_IDS)) . ($more > 0 ? sprintf(' and %d more', $more) : '')
                );
            }
        }

        return [$changed, $notes, $skipped];
    }

    /**
     * set_default_category to a category visitors cannot be sent to: the products whose redirect, as
     * it stands (their own, or the shop's for "default"), goes to their main category would answer a
     * 404 once disabled. The write goes on (the redirect only matters for a disabled product), with a note.
     *
     * @param list<int> $changed
     */
    private function mainCategoryRedirectNote(int $idShop, int $idCategory, array $changed): ?string
    {
        if ([] === $changed) {
            return null;
        }
        $reason = ProductRedirect::unreachableReason($this->writer->redirectTarget(false, $idCategory, $idShop));
        if (null === $reason) {
            return null;
        }
        $shopDefault = self::shopRedirectDefault($idShop);
        $affected = [];
        foreach ($this->writer->redirects($idShop, $changed) as $idProduct => $redirect) {
            $type = ProductRedirect::effective($redirect['redirect_type'], $shopDefault);
            if (in_array($type, ProductRedirect::CATEGORY_TYPES, true) && 0 === $redirect['redirect_target_id']) {
                $affected[] = $idProduct;
            }
        }
        if ([] === $affected) {
            return null;
        }
        sort($affected);
        $more = count($affected) - self::NOTE_IDS;

        return sprintf(
            'Category %d %s, and %d products redirect to their main category (ids %s): while disabled, their visitors would get a 404, '
            . 'not a redirect. Offer the user another main category, or catalog_update_products deactivate with redirect_target_id.',
            $idCategory,
            $reason,
            count($affected),
            implode(',', array_slice($affected, 0, self::NOTE_IDS)) . ($more > 0 ? sprintf(' and %d more', $more) : '')
        );
    }

    /**
     * The redirect arguments, which only go with deactivate; the target is checked on the shop.
     */
    private function redirect(Args $args, string $action, int $idShop): ?ProductRedirect
    {
        $type = $args->enum('redirect_type', ProductRedirect::TYPES);
        $targetId = $args->int('redirect_target_id', null, 1);
        if (null === $type && null === $targetId) {
            return null;
        }
        if ('deactivate' !== $action) {
            throw new InvalidArgumentsException(
                'redirect_type and redirect_target_id only go with the action deactivate.',
                'Leave them out, or use deactivate. Nothing was changed.',
                ['redirect_type' => 'deactivate only']
            );
        }
        if (null === $type) {
            throw new InvalidArgumentsException(
                'redirect_target_id needs redirect_type.',
                'Pass redirect_type too, e.g. "301-category". Nothing was changed.',
                ['redirect_type' => 'required with redirect_target_id']
            );
        }
        $redirect = ProductRedirect::fromArguments($type, $targetId);
        if (0 !== $redirect->targetId) {
            $redirect->assertTarget(0, $this->writer->redirectTarget($redirect->isProduct(), $redirect->targetId, $idShop));
        }

        return $redirect;
    }

    private static function shopRedirectDefault(int $idShop): string
    {
        return (string) \Configuration::get('PS_PRODUCT_REDIRECTION_DEFAULT', null, null, $idShop);
    }

    /**
     * Products by redirect, as a list (the undo data of deactivate with a redirect).
     *
     * @param array<int, array{redirect_type: string, redirect_target_id: int}> $redirects
     *
     * @return list<array{redirect_type: string, redirect_target_id: int, product_ids: list<int>}>
     */
    private static function groupRedirects(array $redirects): array
    {
        $groups = [];
        foreach ($redirects as $idProduct => $redirect) {
            $key = $redirect['redirect_type'] . ':' . $redirect['redirect_target_id'];
            $groups[$key] ??= $redirect + ['product_ids' => []];
            $groups[$key]['product_ids'][] = $idProduct;
        }

        return array_values($groups);
    }

    /**
     * New MPN of each product the copy changes, and why the others are left as they are.
     *
     * @param list<int> $matched
     *
     * @return array{array<int, string>, list<string>}
     */
    private function planMpns(int $supplierId, array $matched, bool $overwrite): array
    {
        $references = $this->writer->supplierReferences($supplierId, $matched);
        $current = $this->writer->mpns($matched);
        $mpns = [];
        $skipped = ['no_reference' => [], 'too_long' => [], 'kept' => []];
        foreach ($matched as $idProduct) {
            $reference = $references[$idProduct] ?? '';
            $mpn = trim($current[$idProduct] ?? '');
            if ('' === $reference) {
                $skipped['no_reference'][] = $idProduct;
            } elseif (mb_strlen($reference) > self::MAX_MPN_LENGTH) {
                $skipped['too_long'][] = $idProduct;
            } elseif ($mpn === $reference) {
                continue;
            } elseif ('' !== $mpn && !$overwrite) {
                $skipped['kept'][] = $idProduct;
            } else {
                $mpns[$idProduct] = $reference;
            }
        }
        $reasons = [
            'no_reference' => '%d products have no reference from this supplier for the product itself (ids %s).',
            'too_long' => '%d products have a supplier reference longer than ' . self::MAX_MPN_LENGTH . ' characters, the MPN limit (ids %s).',
            'kept' => '%d products keep the MPN they already have; set overwrite_mpn true to replace it (ids %s).',
        ];
        $notes = [];
        foreach ($skipped as $reason => $ids) {
            if ([] !== $ids) {
                $more = count($ids) - self::NOTE_IDS;
                $notes[] = sprintf($reasons[$reason], count($ids), implode(',', array_slice($ids, 0, self::NOTE_IDS)) . ($more > 0 ? sprintf(' and %d more', $more) : ''));
            }
        }

        return [$mpns, $notes];
    }

    /**
     * @param array<int, string> $mpns new MPN by product
     * @param array<int, string> $previous current MPN by product
     *
     * @return list<array{id: int, from: string, to: string}>
     */
    private static function mpnSample(array $mpns, array $previous): array
    {
        $sample = [];
        foreach (array_slice($mpns, 0, self::SAMPLE, true) as $idProduct => $mpn) {
            $sample[] = ['id' => $idProduct, 'from' => $previous[$idProduct] ?? '', 'to' => $mpn];
        }

        return $sample;
    }

    /**
     * The carriers of a carrier action, as the shop has them ([] for clear_carriers).
     *
     * @return list<array{id: int, id_reference: int, name: string, active: bool, on_shop: bool}>
     */
    private function carrierTarget(string $action, Args $args, int $idShop): array
    {
        $designations = ProductCarrierPlan::designations($args->raw('carriers'));
        if (ProductCarrierPlan::CLEAR === $action) {
            if ([] !== $designations) {
                throw new InvalidArgumentsException(
                    'clear_carriers takes no carriers: it unticks every carrier, and the products then accept all of them.',
                    'To keep only some carriers, use set_carriers with them; to untick some, remove_carriers. Nothing was changed.',
                    ['carriers' => 'not used by clear_carriers']
                );
            }

            return [];
        }
        if ([] === $designations) {
            throw new InvalidArgumentsException(
                sprintf('%s needs carriers: a list of carrier ids or names.', $action),
                'Find them with carriers_list. Nothing was changed.',
                ['carriers' => 'required']
            );
        }
        $ids = array_values(array_filter($designations, 'is_int'));

        return ProductCarrierPlan::resolve($this->carriers->shopCarriers($idShop), $designations, $this->carriers->referencesOfIds($ids));
    }

    /**
     * Products a carrier action changes, in id order, the notes for the user, and what the result needs
     * from before the write.
     *
     * @param list<int> $matched
     * @param list<array{id: int, id_reference: int, name: string, active: bool, on_shop: bool}> $carriers
     *
     * @return array{list<int>, list<string>, array{current: array<int, list<int>>, after: array<int, list<int>>, known: array<int, array{id: int, id_reference: int, name: string, active: bool, on_shop: bool}>}}
     */
    private function planCarriers(int $idShop, string $action, array $matched, array $carriers): array
    {
        $current = $this->carriers->references($idShop, $matched);
        $references = array_column($carriers, 'id_reference');
        foreach ($current as $ticked) {
            array_push($references, ...$ticked);
        }
        $known = $this->carriers->carriers($idShop, array_values(array_unique($references)));
        $plan = ProductCarrierPlan::plan($action, $matched, $current, $carriers, $known);

        return [array_keys($plan->after), $plan->notes, ['current' => $current, 'after' => $plan->after, 'known' => $known]];
    }

    /**
     * @param list<int> $productIds
     * @param array{current: array<int, list<int>>, after: array<int, list<int>>, known: array<int, array{id: int, id_reference: int, name: string, active: bool, on_shop: bool}>} $state
     *
     * @return list<array{id: int, from: list<string>, to: list<string>}> carrier names, [] = none ticked (every carrier accepted)
     */
    private static function carrierSample(array $productIds, array $state): array
    {
        $names = static fn (array $references): array => array_values(array_map(
            static fn (int $reference): string => $state['known'][$reference]['name'] ?? ('reference ' . $reference),
            $references
        ));
        $sample = [];
        foreach ($productIds as $idProduct) {
            $sample[] = ['id' => $idProduct, 'from' => $names($state['current'][$idProduct] ?? []), 'to' => $names($state['after'][$idProduct] ?? [])];
        }

        return $sample;
    }

    /**
     * @param array<int, int> $defaults category (or brand) by product
     *
     * @return array<int, list<int>> products by category (or brand)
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
