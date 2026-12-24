<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Catalog\CatalogWriter;
use Mintfull\MintyMcpServer\Catalog\ProductCarrierRepository;
use Mintfull\MintyMcpServer\Catalog\ProductFilter;
use Mintfull\MintyMcpServer\Catalog\ProductFinder;
use Mintfull\MintyMcpServer\Catalog\ProductSearchIndex;
use Mintfull\MintyMcpServer\Catalog\ProductShopGateway;
use Mintfull\MintyMcpServer\Catalog\ProductShopPlan;
use Mintfull\MintyMcpServer\Catalog\ProductShopRepository;
use Mintfull\MintyMcpServer\Combination\CombinationGateway;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Repository\CatalogRepository;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Stock\StockGateway;
use Mintfull\MintyMcpServer\Support\Args;

/**
 * Multistore: adding to this shop products that exist on another shop, and taking products off this
 * shop, in bulk, as the "Shops" boxes of the product page do one product at a time.
 */
final class ProductShopTools implements ToolProviderInterface
{
    /** Products added or taken off per call: each one is a whole copy (shop row, combinations, stock, images, search). */
    public const MAX_CHANGES = 50;
    private const MAX_PRODUCTS = 1000;
    /** Matching products allowed when the call changes them in steps (max_changes). */
    private const MAX_PRODUCTS_IN_STEPS = 10000;
    private const SAMPLE = 20;
    /** Ids listed in a note before the rest is only counted. */
    private const NOTE_IDS = 50;
    private const ADD = 'catalog_add_products_to_shop';
    private const REMOVE = 'catalog_remove_products_from_shop';

    public function __construct(
        private readonly ProductFinder $finder,
        private readonly ProductShopRepository $repository,
        private readonly ProductShopGateway $gateway,
        private readonly ProductSearchIndex $search,
        private readonly CatalogWriter $writer,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $carriers = new ProductCarrierRepository();
        $repository = new ProductShopRepository($db);
        $search = new ProductSearchIndex();
        $gateway = new ProductShopGateway($repository, new CombinationGateway(), new StockGateway($logger), $carriers, $search);

        return new self(new ProductFinder($carriers), $repository, $gateway, $search, new CatalogWriter(new CatalogRepository($db)), $logger);
    }

    public function getTools(): array
    {
        $steps = 'At most ' . self::MAX_PRODUCTS . ' matching products and ' . self::MAX_CHANGES . ' changed per call. For a larger '
            . 'selection, give max_changes: each call changes that many products at most (lowest ids first) and gives remaining; call again '
            . 'with the same arguments until remaining is 0 (up to ' . self::MAX_PRODUCTS_IN_STEPS . ' matching products). The dry run then '
            . 'gives calls, the number of calls needed, each one a change set of its own in the history: tell the user before their go, which '
            . 'covers all of them. ';

        return [
            new ToolDefinition(
                self::ADD,
                'Catalog: add products of another shop to this shop',
                'Multistore only. Add to this shop products that already exist on another shop (source_shop_id), as ticking this shop in the '
                . '"Shops" boxes of the product page does: each product gets here the price, status, texts, combinations, stock, carriers and '
                . 'images it has on the source shop, and this shop\'s search finds it (the source shop\'s search is left as it is). The filter '
                . 'is read on the source shop; products already on this shop are skipped. Categories are shared by every shop: a product keeps '
                . 'all its categories; its main category here is that of the source shop when this shop has it, else the first of its categories '
                . 'this shop has, else this shop\'s home category, which it then joins (on every shop that has that category). The dry run '
                . 'counts the products, those already here, those that would be shown in the home category only, and those enabled (visible '
                . 'here at once). Specific prices set for the source shop only are not copied. ' . CatalogTools::FILTER_HELP . ' Always run it '
                . 'first with dry_run true, tell the user the number of products and the notes, and wait for their go. ' . $steps . 'The '
                . 'employee must manage both shops, and every shop of a product that joins the home category. change_revert '
                . 'takes the products off this shop again, as catalog_remove_products_from_shop does.',
                [
                    'source_shop_id' => Schema::id('Shop the products come from (an unknown id gets the list of shops).'),
                    'filter' => CatalogTools::FILTER_SCHEMA,
                    'max_changes' => Schema::integer(
                        'Add at most this many products in this call (lowest ids first); remaining gives those left for the next calls with the same arguments.',
                        1,
                        self::MAX_CHANGES
                    ),
                    'dry_run' => Schema::boolean('true (default): count only, nothing is written.', true),
                ],
                ['source_shop_id', 'filter'],
                Capability::PRODUCTS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->addProducts($args, $ctx),
                readOnly: false,
                destructive: false,
                idempotent: true
            ),
            new ToolDefinition(
                self::REMOVE,
                'Catalog: take products off this shop',
                'Multistore only. Take products off this shop, as unticking this shop in the "Shops" boxes of the product page does: they stay '
                . 'on their other shops, unchanged. Never off their default shop nor their last shop (to delete a product everywhere, use '
                . 'product_delete): the dry run lists them apart. Lost on this shop: the values the product had here (price, status, texts), its '
                . 'stock here (unless this shop shares it with another shop of its group that keeps the product), its carriers and its place '
                . 'in this shop\'s search. Its specific prices for this shop are kept. ' . CatalogTools::FILTER_HELP . ' Always run it first '
                . 'with dry_run true, tell the user the number of products and the notes, and wait for their go. ' . $steps . 'change_revert '
                . 'adds them back, with the values of their default shop and no stock, not those they had here.',
                [
                    'filter' => CatalogTools::FILTER_SCHEMA,
                    'max_changes' => Schema::integer(
                        'Take at most this many products off in this call (lowest ids first); remaining gives those left for the next calls with the same arguments.',
                        1,
                        self::MAX_CHANGES
                    ),
                    'dry_run' => Schema::boolean('true (default): count only, nothing is written.', true),
                ],
                ['filter'],
                Capability::PRODUCTS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->removeProducts($args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: true,
                alsoRequires: [Capability::PRODUCTS_DELETE]
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function addProducts(Args $args, AuthContext $ctx): array
    {
        $this->assertMultistore();
        $idShop = $ctx->idShop;
        $fromShop = $args->requireInt('source_shop_id', 1);
        if ($fromShop === $idShop) {
            throw new InvalidArgumentsException(
                'source_shop_id is this shop: give the shop the products come from.',
                'Shops: ' . $this->shopList() . '. Nothing was changed.',
                ['source_shop_id' => 'this shop']
            );
        }
        $source = $this->repository->shop($fromShop);
        $target = $this->repository->shop($idShop);
        if (null === $source || null === $target) {
            throw new NotFoundException(sprintf('Shop #%d not found.', null === $source ? $fromShop : $idShop), 'Shops: ' . $this->shopList() . '. Nothing was changed.');
        }
        $selection = self::selection($args);
        $dryRun = (bool) $args->bool('dry_run', true);
        $maxChanges = $args->int('max_changes', null, 1, self::MAX_CHANGES);

        $matched = $this->match($fromShop, $ctx->idLang, $selection, $maxChanges);
        $shops = $this->repository->shopsOf($matched);
        $plan = ProductShopPlan::additions($matched, $shops, $idShop);
        $toAdd = $plan['add'];
        [$changed, $remaining, $stepNote] = self::steps($toAdd, $maxChanges, $dryRun, 'add');
        $onShop = $this->repository->categoriesOnShop($idShop, $toAdd);
        $notes = $this->additionNotes($toAdd, $fromShop, $target, $onShop, $shops);
        if (null !== $stepNote) {
            $notes[] = $stepNote;
        }
        $joiners = ProductShopPlan::homeJoiners($changed, $onShop);
        $refusal = self::shopRefusal([$fromShop, $idShop], $ctx)
            ?? self::homeCategoryRefusal(ProductShopPlan::joinersShops($joiners, $shops), $joiners, $ctx);

        $result = [
            'source_shop' => ['id_shop' => $source['id_shop'], 'name' => $source['name']],
            'shop' => ['id_shop' => $target['id_shop'], 'name' => $target['name']],
            'matched' => count($matched),
        ] + ([] === $plan['skipped'] ? [] : ['skipped' => $plan['skipped']]) + ['notes' => $notes, 'dry_run' => $dryRun];
        if ($dryRun) {
            if (null !== $refusal) {
                $result['notes'][] = sprintf('Not allowed for your account: %s %s', $refusal->getMessage(), (string) $refusal->hint());
            }

            return $result + ['would_add' => count($changed)] + $remaining
                + ['sample' => $this->finder->describe($fromShop, $ctx->idLang, array_slice($changed, 0, self::SAMPLE))];
        }
        if (null !== $refusal) {
            throw $refusal;
        }

        $done = [];
        $indexed = true;
        $notIndexed = [];
        foreach ($changed as $idProduct) {
            try {
                $this->gateway->addToShop($idProduct, $fromShop, $idShop, $ctx->employee);
            } catch (\Throwable $e) {
                $this->stopped(self::ADD, $idProduct, $done, $e, $ctx, ['id_source_shop' => $fromShop]);
            }
            $done[] = $idProduct;
            // The product is on the shop: a search failure is reported, it does not stop the others.
            try {
                $indexed = $this->search->refresh($idProduct) && $indexed;
            } catch (\Throwable $e) {
                $notIndexed[] = $idProduct;
                $this->logger->error(sprintf('%s: product %d added, but its search index failed: %s', self::ADD, $idProduct, $e->getMessage()), [
                    'id_shop' => $idShop,
                    'file' => $e->getFile() . ':' . $e->getLine(),
                ], (int) $ctx->employee->id);
            }
        }
        if ([] !== $done) {
            $this->logger->info(sprintf('%s: %d products added from shop %d', self::ADD, count($done), $fromShop), [
                'id_shop' => $idShop,
                'id_employee' => (int) $ctx->employee->id,
                'product_ids' => implode(',', $done),
            ]);
        }
        $result += ['added' => count($done)] + $remaining + ['added_product_ids' => $done];
        if (!$indexed) {
            $result['notes'][] = 'The automatic search indexation is off: these products are marked to index. Add them to this shop\'s search '
                . 'from Shop Parameters > Search ("Add missing products to the index").';
        }
        if ([] !== $notIndexed) {
            $result['notes'][] = sprintf(
                'Added, but their search index failed (%s): they are marked to index. Add them from Shop Parameters > Search ("Add missing '
                . 'products to the index"). Details are in Advanced Parameters > Logs.',
                self::idList($notIndexed)
            );
        }
        if (!$this->notify($done, $ctx, self::ADD)) {
            $result['notes'][] = 'Everything above was saved, but a module failed on the "product saved" signal: caches may lag. Details are in Advanced Parameters > Logs.';
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function removeProducts(Args $args, AuthContext $ctx): array
    {
        $this->assertMultistore();
        $idShop = $ctx->idShop;
        $selection = self::selection($args);
        $dryRun = (bool) $args->bool('dry_run', true);
        $maxChanges = $args->int('max_changes', null, 1, self::MAX_CHANGES);

        $matched = $this->match($idShop, $ctx->idLang, $selection, $maxChanges);
        $shops = $this->repository->shopsOf($matched);
        $plan = ProductShopPlan::removals(
            $matched,
            $shops,
            $this->repository->defaultShops($matched),
            $this->repository->advancedStockManaged($idShop, $matched),
            $idShop
        );
        $toRemove = $plan['remove'];
        [$changed, $remaining, $stepNote] = self::steps($toRemove, $maxChanges, $dryRun, 'take off');
        $notes = $this->removalNotes($toRemove, $shops, $idShop, $plan['skipped']);
        if (null !== $stepNote) {
            $notes[] = $stepNote;
        }
        // Taking a product off a shop writes no shared data: only this shop, which the token is for.
        $result = ['matched' => count($matched)] + ([] === $plan['skipped'] ? [] : ['skipped' => $plan['skipped']])
            + ['notes' => $notes, 'dry_run' => $dryRun];
        if ($dryRun) {
            return $result + ['would_remove' => count($changed)] + $remaining
                + ['sample' => $this->finder->describe($idShop, $ctx->idLang, array_slice($changed, 0, self::SAMPLE))];
        }

        $done = [];
        foreach ($changed as $idProduct) {
            try {
                $this->gateway->removeFromShop($idProduct, $idShop);
                $done[] = $idProduct;
            } catch (\Throwable $e) {
                $this->stopped(self::REMOVE, $idProduct, $done, $e, $ctx, []);
            }
        }
        if ([] !== $done) {
            $this->logger->info(sprintf('%s: %d products taken off the shop', self::REMOVE, count($done)), [
                'id_shop' => $idShop,
                'id_employee' => (int) $ctx->employee->id,
                'product_ids' => implode(',', $done),
            ]);
        }
        $result += ['removed' => count($done)] + $remaining + ['removed_product_ids' => $done];
        if (!$this->notify($done, $ctx, self::REMOVE)) {
            $result['notes'][] = 'Everything above was saved, but a module failed on the "product saved" signal: caches may lag. Details are in Advanced Parameters > Logs.';
        }

        return $result;
    }

    /**
     * @param list<int> $toAdd
     * @param array{id_shop: int, name: string, id_shop_group: int, id_category: int, share_stock: bool} $target
     * @param array<int, list<int>> $onShop categories of each product that this shop has
     * @param array<int, list<int>> $shops shops of each product
     *
     * @return list<string>
     */
    private function additionNotes(array $toAdd, int $fromShop, array $target, array $onShop, array $shops): array
    {
        if ([] === $toAdd) {
            return [];
        }
        $idShop = $target['id_shop'];
        $notes = [];
        $active = $this->repository->activeOn($fromShop, $toAdd);
        $notes[] = sprintf(
            '%d enabled and %d disabled on the source shop: they get the same status here, so the enabled ones are visible on this shop as soon as they are added.',
            count($active),
            count($toAdd) - count($active)
        );
        $homeOnly = ProductShopPlan::homeOnly($toAdd, $onShop, $target['id_category']);
        if ([] !== $homeOnly) {
            $notes[] = sprintf(
                '%d products have no category of this shop but its home category: they would be shown in the home category only (%s). '
                . 'Put them in categories of this shop afterwards with catalog_update_products (add_to_category, set_default_category).',
                count($homeOnly),
                self::idList($homeOnly)
            );
        }
        $joiners = ProductShopPlan::homeJoiners($toAdd, $onShop);
        $alsoOn = ProductShopPlan::homeAlsoShownOn($joiners, $shops, $this->repository->shopsWithCategory($target['id_category']), $idShop);
        if ([] !== $alsoOn) {
            $notes[] = sprintf(
                '%d of them join this home category (#%d): the categories of a product are shared by every shop, so they show in it on '
                . 'shops %s too, which have this category. Changing them needs your account to manage every shop they are on.',
                count($joiners),
                $target['id_category'],
                implode(', ', $alsoOn)
            );
        }
        $moved = array_values(array_diff(ProductShopPlan::mainCategoryChanges($toAdd, $this->repository->mainCategories($fromShop, $toAdd), $onShop), $homeOnly));
        if ([] !== $moved) {
            $notes[] = sprintf(
                '%d products have a main category on the source shop that this shop does not have: their main category here becomes the first '
                . 'of their categories this shop has (%s).',
                count($moved),
                self::idList($moved)
            );
        }
        $notes = array_merge($notes, $this->stockNotes($toAdd, $fromShop, $idShop));
        $prices = $this->repository->shopSpecificPrices($fromShop, $toAdd);
        if ($prices > 0) {
            $notes[] = sprintf('%d specific prices are set for the source shop only: they are not copied (those for all shops apply here too).', $prices);
        }
        if (!$this->search->isAutomatic()) {
            $notes[] = 'The automatic search indexation is off: the products are only marked to index, and found by this shop\'s search once '
                . 'added from Shop Parameters > Search ("Add missing products to the index").';
        }
        $notes[] = 'change_revert takes them off this shop again (with the stock and the values they get here).';

        return $notes;
    }

    /**
     * @param list<int> $toAdd
     *
     * @return list<string>
     */
    private function stockNotes(array $toAdd, int $fromShop, int $idShop): array
    {
        if (in_array($fromShop, $this->repository->stockSharingShops($idShop), true)) {
            return ['This shop sells from the same stock as the source shop (its group shares its stock): nothing to copy, the quantities stay shared.'];
        }
        $notes = [];
        // A line of the group of this shop, when it shares its stock and another shop of it already has the product.
        $kept = array_keys($this->repository->stockOnShop($idShop, $toAdd));
        if ([] !== $kept) {
            $notes[] = sprintf(
                '%d products already have stock on this shop\'s group, which shares its stock: it is kept as it is (%s).',
                count($kept),
                self::idList($kept)
            );
        }
        $copied = array_filter(
            array_diff_key($this->repository->stockOnShop($fromShop, $toAdd), array_flip($kept)),
            static fn (int $quantity): bool => 0 !== $quantity
        );
        if ([] !== $copied) {
            $notes[] = sprintf(
                '%d products have stock on the source shop: the same quantities are set here (with a stock movement), then each shop counts its own stock.',
                count($copied)
            );
        }

        return $notes;
    }

    /**
     * @param list<int> $toRemove
     * @param array<int, list<int>> $shops
     * @param array<string, list<int>> $skipped
     *
     * @return list<string>
     */
    private function removalNotes(array $toRemove, array $shops, int $idShop, array $skipped): array
    {
        $notes = [];
        $reasons = [
            ProductShopPlan::SKIP_LAST_SHOP => 'on no other shop (product_delete deletes a product)',
            ProductShopPlan::SKIP_DEFAULT_SHOP => 'this is their default shop (change it on the product page first)',
            ProductShopPlan::SKIP_ADVANCED_STOCK => 'the advanced stock management handles their stock, which PrestaShop would delete on every shop',
        ];
        foreach ($reasons as $reason => $why) {
            if (isset($skipped[$reason])) {
                $notes[] = sprintf('%d products are left on this shop: %s (%s).', count($skipped[$reason]), $why, self::idList($skipped[$reason]));
            }
        }
        if ([] === $toRemove) {
            return $notes;
        }
        $sharing = $this->repository->stockSharingShops($idShop);
        // The stock line of a group that shares its stock stays while another shop of the group has the product.
        $lost = array_values(array_filter(
            array_keys(array_filter($this->repository->stockOnShop($idShop, $toRemove), static fn (int $quantity): bool => 0 !== $quantity)),
            static fn (int $id): bool => [] === array_diff(array_intersect($shops[$id] ?? [], $sharing), [$idShop])
        ));
        if ([] !== $lost) {
            $notes[] = sprintf('%d products have stock on this shop: it is deleted with them, and change_revert does not bring it back (%s).', count($lost), self::idList($lost));
        }
        $prices = $this->repository->shopSpecificPrices($idShop, $toRemove);
        if ($prices > 0) {
            $notes[] = sprintf('%d specific prices set for this shop are kept: they apply again if the products come back.', $prices);
        }
        $notes[] = 'change_revert adds them back to this shop, with the values of their default shop (price, status, texts) and no '
            . 'stock, not those they had here.';

        return $notes;
    }

    /**
     * The products of the selection, refused when there are too many for one call or for a call in steps.
     *
     * @return list<int>
     */
    private function match(int $idShop, int $idLang, ProductFilter $selection, ?int $maxChanges): array
    {
        // At most MAX + 1 ids are loaded: enough to know the selection is too large.
        $maxMatched = null === $maxChanges ? self::MAX_PRODUCTS : self::MAX_PRODUCTS_IN_STEPS;
        $matched = $this->finder->page($idShop, $idLang, $selection, $maxMatched + 1);
        if (count($matched) > $maxMatched) {
            throw null === $maxChanges
                ? new InvalidArgumentsException(
                    sprintf('More than %d products match: at most %d per call, narrow the selection.', self::MAX_PRODUCTS, self::MAX_PRODUCTS),
                    sprintf('Add criteria, or give max_changes to go over several calls (up to %d matching products). Nothing was changed.', self::MAX_PRODUCTS_IN_STEPS)
                )
                : new InvalidArgumentsException(
                    sprintf('More than %d products match, even over several calls: narrow the selection.', self::MAX_PRODUCTS_IN_STEPS),
                    'Add criteria (for example category_ids, manufacturer_ids or product_ids). Nothing was changed.'
                );
        }

        return $matched;
    }

    /**
     * The products this call changes, what is left for the next calls, and the note that says so.
     *
     * @param list<int> $planned
     *
     * @return array{0: list<int>, 1: array<string, int>, 2: string|null}
     */
    private static function steps(array $planned, ?int $maxChanges, bool $dryRun, string $verb): array
    {
        if (null === $maxChanges) {
            if (count($planned) > self::MAX_CHANGES) {
                throw new InvalidArgumentsException(
                    sprintf('%d products to %s: at most %d per call.', count($planned), $verb, self::MAX_CHANGES),
                    sprintf('Give max_changes %d and call again with the same arguments until remaining is 0, or narrow the selection. Nothing was changed.', self::MAX_CHANGES)
                );
            }

            return [$planned, [], null];
        }
        $changed = array_slice($planned, 0, $maxChanges);
        $left = count($planned) - count($changed);
        $remaining = ['remaining' => $left] + ($dryRun ? ['calls' => (int) ceil(count($planned) / $maxChanges)] : []);
        if (0 === $left) {
            return [$changed, $remaining, null];
        }
        $note = $dryRun
            ? sprintf(
                'In steps: %d products to %s, %d per call, so %d calls with the same arguments, each one a change set of its own in the history '
                . '(changes_revert_batch undoes them together). The notes above count all of them; would_* and the sample, this call only.',
                count($planned),
                $verb,
                $maxChanges,
                (int) ceil(count($planned) / $maxChanges)
            )
            : sprintf(
                'In steps: %d products are left, for %d more calls with the same arguments (%d per call). The notes above count the %d products '
                . 'this call started from.',
                $left,
                (int) ceil($left / $maxChanges),
                $maxChanges,
                count($planned)
            );

        return [$changed, $remaining, $note];
    }

    /**
     * @param list<int> $done
     * @param array<string, int> $context
     */
    private function stopped(string $tool, int $idProduct, array $done, \Throwable $e, AuthContext $ctx, array $context): never
    {
        // The products done before it are saved: modules get their signal all the same.
        if ([] !== $done) {
            $this->notify($done, $ctx, $tool);
        }
        $this->logger->error(sprintf('%s stopped at product %d: %s', $tool, $idProduct, $e->getMessage()), $context + [
            'id_shop' => $ctx->idShop,
            'done' => implode(',', $done),
            'file' => $e->getFile() . ':' . $e->getLine(),
        ], (int) $ctx->employee->id);
        $before = [] === $done ? 'No product was changed before it.' : sprintf('Changed before it: %s.', implode(', ', $done));

        throw new ToolException(
            sprintf('%s stopped at product %d: %s %s', $tool, $idProduct, $e instanceof ToolException ? $e->getMessage() : 'unexpected error.', $before),
            sprintf(
                'Product %d may be half done on this shop: check it in the back office. The products changed are in the history (change_revert '
                . 'undoes them, product %d included). Calling again with the same arguments skips the products already done. Details are in Advanced Parameters > Logs.',
                $idProduct,
                $idProduct
            )
        );
    }

    /**
     * The "product saved" signal, after every write: a failure is logged, never thrown.
     *
     * @param list<int> $productIds
     */
    private function notify(array $productIds, AuthContext $ctx, string $tool): bool
    {
        try {
            $this->writer->notify($productIds);

            return true;
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('%s: actionProductSave hook failed after the write: %s', $tool, $e->getMessage()), [
                'id_shop' => $ctx->idShop,
                'file' => $e->getFile() . ':' . $e->getLine(),
            ], (int) $ctx->employee->id);

            return false;
        }
    }

    private function assertMultistore(): void
    {
        if (!$this->gateway->multistoreActive()) {
            throw new ConflictException(
                'The multistore feature is off: products are on one shop only.',
                'Turn the multistore feature on first (Shop Parameters > General). Nothing was changed.'
            );
        }
    }

    private static function selection(Args $args): ProductFilter
    {
        $selection = CatalogTools::filter($args, true);
        if ($selection->isEmpty()) {
            throw new InvalidArgumentsException(
                'Give at least one criterion: a bulk change never applies to the whole catalogue.',
                'Narrow the selection with the filter (for example category_ids or product_ids).',
                ['filter' => 'empty']
            );
        }

        return $selection;
    }

    /**
     * Adding products copies the values of the source shop into this one: the employee must manage both.
     *
     * @param list<int> $shopIds
     */
    private static function shopRefusal(array $shopIds, AuthContext $ctx): ?ForbiddenException
    {
        $employee = $ctx->employee;
        if ($employee->isSuperAdmin()) {
            return null;
        }
        foreach ($shopIds as $idShop) {
            if (!$employee->hasAuthOnShop($idShop)) {
                return new ForbiddenException(
                    sprintf('Your employee account cannot manage shop #%d: adding products from one shop to another needs both.', $idShop),
                    'Ask an administrator to give your profile access to both shops, or to add the products from the back office.'
                );
            }
        }

        return null;
    }

    /**
     * Products that join the home category of this shop get that link on every shop they are on: the
     * employee must manage them all, as catalog_update_products requires for a category change.
     *
     * @param list<int> $shopIds shops of those products
     * @param list<int> $joiners
     */
    private static function homeCategoryRefusal(array $shopIds, array $joiners, AuthContext $ctx): ?ForbiddenException
    {
        $employee = $ctx->employee;
        if ($employee->isSuperAdmin()) {
            return null;
        }
        foreach ($shopIds as $idShop) {
            if (!$employee->hasAuthOnShop($idShop)) {
                return new ForbiddenException(
                    sprintf(
                        'Your employee account cannot manage shop #%d: products %s have no category of this shop and would join its home '
                        . 'category, a link they get on every shop they are on.',
                        $idShop,
                        self::idList($joiners)
                    ),
                    'Ask an administrator to give your profile access to every shop of these products, or leave them out of the filter.'
                );
            }
        }

        return null;
    }

    private function shopList(): string
    {
        return implode(', ', array_map(
            static fn (array $shop): string => sprintf('#%d %s', $shop['id_shop'], $shop['name']),
            $this->repository->shops()
        ));
    }

    /**
     * @param list<int> $ids
     */
    private static function idList(array $ids): string
    {
        $listed = implode(', ', array_slice($ids, 0, self::NOTE_IDS));

        return count($ids) > self::NOTE_IDS ? sprintf('%s and %d more', $listed, count($ids) - self::NOTE_IDS) : $listed;
    }
}
