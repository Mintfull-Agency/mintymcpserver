<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Admin\TabPath;
use Mintfull\MintyMcpServer\Catalog\Images\DroppedImageStore;
use Mintfull\MintyMcpServer\Catalog\Images\ImageFingerprint;
use Mintfull\MintyMcpServer\Catalog\Images\ImagePreparer;
use Mintfull\MintyMcpServer\Catalog\Images\ImageRemover;
use Mintfull\MintyMcpServer\Catalog\Images\PhotoAttachments;
use Mintfull\MintyMcpServer\Catalog\Images\PhotoFolders;
use Mintfull\MintyMcpServer\Catalog\Images\PhotoOrder;
use Mintfull\MintyMcpServer\Catalog\Images\PhotoTargets;
use Mintfull\MintyMcpServer\Catalog\Images\ProductImageAttacher;
use Mintfull\MintyMcpServer\Catalog\ProductFinder;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolOutput;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Product photos. An MCP connector carries text, not files: the photos are dropped in
 * the back office (Photos tab of the module page), and put on their products from their
 * folder or file names; the agent looks at them only when the names do not tell. Every
 * picture it sees stays in its conversation, so previews are opt-in and small. Duplicates
 * are told by what the picture looks like, not by its file.
 */
final class CatalogImageTools implements ToolProviderInterface
{
    public const DROP_PAGE = TabPath::ROOT . ' > Photos';
    public const PAGE_SIZE = 20;
    public const MAX_PRODUCTS = 20;
    public const MAX_DELETIONS = 20;
    private const WRITE_SECONDS = 40;
    private const NEXT_CALL = 'next call';
    private const NEXT_HINT = 'Call again with the same arguments to put the remaining photos.';

    public function __construct(
        private readonly DroppedImageStore $store,
        private readonly ProductImageAttacher $attacher,
        private readonly ProductFinder $finder,
        private readonly PhotoTargets $targets,
        private readonly ImagePreparer $preparer,
        private readonly LanguageResolver $languages,
        private readonly ModuleLogger $logger,
    ) {
    }

    /**
     * The domain classes read the database through Db::getInstance(), as the core does.
     */
    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $preparer = new ImagePreparer();

        return new self(
            new DroppedImageStore($preparer),
            new ProductImageAttacher($preparer, new ImageRemover($db, $logger)),
            new ProductFinder(),
            new PhotoTargets(),
            $preparer,
            new LanguageResolver(),
            $logger
        );
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'catalog_list_dropped_images',
                'Catalog: list dropped photos',
                'List the photos dropped in the back office (' . self::DROP_PAGE . ') and not yet put on a product, oldest first, 20 per page, '
                . 'with the folders they were dropped in ("MINISAC26/face.jpg": the folder often names the product). '
                . 'When folders or file names carry references or EAN-13 codes, use catalog_attach_dropped_folders instead: it places them all without looking. '
                . 'Otherwise find each product with catalog_find_products (reference, EAN or name in the file name) and put the photos on it with catalog_attach_dropped_images. '
                . 'Previews cost a lot: ask for them (previews true) only for the photos whose name does not tell the product. '
                . 'When the user has photos to add, tell them to drop them on that back office page first (files or whole folders): they cannot be sent through the conversation.',
                [
                    'page' => Schema::integer('Page, from 1.', 1),
                    'include_attached' => Schema::boolean('Also list the photos already put on a product (default false).'),
                    'previews' => Schema::boolean('Show the photos, small (default false).'),
                ],
                [],
                Capability::PRODUCTS_READ,
                fn (Args $args, AuthContext $ctx): ToolOutput => $this->listDroppedImages($args, $ctx)
            ),
            new ToolDefinition(
                'catalog_get_product_images',
                'Catalog: read product photos',
                'Read the photos of products of this shop: id, order, cover, alternative text, and optionally a preview; '
                . 'and their combinations (variants: shade, size…) with reference, EAN-13 and the image ids each one shows. '
                . 'Use it to check what a product already shows before adding photos, to tell which combination a photo shows, '
                . 'or before ordering them (catalog_arrange_product_images). Products without any photo: catalog_find_products with has_images false.',
                [
                    'product_ids' => Schema::idList(sprintf('Products, %d at most.', self::MAX_PRODUCTS)),
                    'previews' => Schema::boolean('Show the photos (default false).'),
                ],
                ['product_ids'],
                Capability::PRODUCTS_READ,
                fn (Args $args, AuthContext $ctx): ToolOutput => $this->getProductImages($args, $ctx)
            ),
            new ToolDefinition(
                'catalog_attach_dropped_images',
                'Catalog: put dropped photos on products',
                'Put photos dropped in the back office (see catalog_list_dropped_images) on products of this shop. '
                . 'Each photo goes at the end of the product\'s photos, in the order given, on every shop of the product, with all its thumbnails. '
                . 'A photo the product already shows on any of its shops (same picture, even resized or compressed again) is not added again: '
                . 'it only goes on the shops of the product that lack it, on the combinations given, and becomes the cover if asked. The photos were already resized for the shop when dropped. '
                . 'The alternative text (legends, at most 128 characters, read by search engines and screen readers) is the product name, with the combination values, unless given. '
                . 'Set cover true on the photo that should be the main one; a product without photos gets its first one as cover. '
                . 'When the photo shows given combinations (a shade, a size: see catalog_get_product_images), list them in combination_ids: '
                . 'on the shop, a combination with photos linked shows only those, so link every photo that suits it. '
                . 'A photo the product already shows is then only linked to the combinations. '
                . 'Always run it first with dry_run true, show the user which photo goes on which product and wait for their go, then run it with dry_run false. '
                . 'At most 10 photos per call. A run, dry or not, stops after about 40 seconds: while remaining is above 0, call it again with the same arguments. '
                . 'To replace the photos of a product, put the new ones on it, then delete the old ones with catalog_delete_product_images.',
                [
                    'attachments' => [
                        'type' => 'array',
                        'description' => sprintf('One entry per photo to put on a product, %d at most.', PhotoAttachments::MAX_PER_CALL),
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'dropped_image_id' => Schema::id('Dropped photo (catalog_list_dropped_images).'),
                                'product_id' => Schema::id('Product.'),
                                'cover' => Schema::boolean('Make it the main photo of the product.'),
                                'combination_ids' => Schema::idList('Combinations of the product this photo shows (catalog_get_product_images); none = the product as a whole.'),
                                'legends' => [
                                    'type' => 'array',
                                    'description' => sprintf('Alternative text by language, %d characters at most; none = the product name.', PhotoTargets::LEGEND_MAX_LENGTH),
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'language' => Schema::string('Language ISO code (e.g. "fr").'),
                                            'text' => Schema::string('Alternative text.'),
                                        ],
                                        'required' => ['language', 'text'],
                                        'additionalProperties' => false,
                                    ],
                                ],
                            ],
                            'required' => ['dropped_image_id', 'product_id'],
                            'additionalProperties' => false,
                        ],
                    ],
                    'dry_run' => Schema::boolean('true (default): show what would be done, nothing is written.', true),
                ],
                ['attachments'],
                Capability::PRODUCTS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->attachDroppedImages($args, $ctx),
                readOnly: false
            ),
            new ToolDefinition(
                'catalog_attach_dropped_folders',
                'Catalog: put dropped photos on products by their folders',
                'Put the photos dropped in the back office on their products in one go, without looking at them: the module reads the product in the folder or file name. '
                . 'One folder per product named with its reference or EAN-13 ("EGM030N/EGM030N-1.png"), a sub-folder per combination named with the combination reference or EAN-13; '
                . 'without such a folder, the file name ("MINI02_01.jpg" → MINI02). '
                . 'Photos go at the end of each product, in the order of their file names, on every shop of the product; a photo the product already shows is skipped. '
                . 'The alternative text is the product name (and the combination values). '
                . 'Use it first when the photos are sorted that way; for the photos it cannot place (listed in unmatched), use catalog_list_dropped_images and catalog_attach_dropped_images. '
                . 'Always run it first with dry_run true, tell the user how many photos go on how many products and which ones are unmatched, wait for their go, then run it with dry_run false. '
                . 'A sub-folder only names a combination of the product of its parent folder; the photos it cannot place that way stay on that product, listed in notes. '
                . 'A run, dry or not, stops after about 40 seconds: while remaining is above 0, call it again with the same arguments.',
                [
                    'folders' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Only the photos dropped in these folders (as in the file names); none = every photo waiting.'],
                    'cover_first' => Schema::boolean('Make the first photo of each product its cover (default false: a product without photos gets its first one as cover).'),
                    'dry_run' => Schema::boolean('true (default): show what would be done, nothing is written.', true),
                ],
                [],
                Capability::PRODUCTS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->attachDroppedFolders($args, $ctx),
                readOnly: false
            ),
            new ToolDefinition(
                'catalog_arrange_product_images',
                'Catalog: order the photos of a product and choose its cover',
                'Change the order of the photos of a product of this shop, its cover (main photo), or both. '
                . 'image_ids: every photo of the product on this shop (see catalog_get_product_images), in the new order; omit it to keep the order. '
                . 'cover_image_id: the new main photo. '
                . 'The order and the cover are shared by the shops that show these photos (each shop may have photos of its own, untouched): '
                . 'when other shops show them, the call is refused unless all_shops is true; tell the user which shops it touches first. '
                . 'Always run it first with dry_run true and show the user the new order, then run it with dry_run false. '
                . 'The result gives the previous order and cover, to put them back.',
                [
                    'product_id' => Schema::id('Product.'),
                    'image_ids' => Schema::idList('Every photo of the product on this shop, in the new order.'),
                    'cover_image_id' => Schema::id('The new main photo.'),
                    'all_shops' => Schema::boolean('Allow the change on a product other shops have.'),
                    'dry_run' => Schema::boolean('true (default): show what would be done, nothing is written.', true),
                ],
                ['product_id'],
                Capability::PRODUCTS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->arrangeProductImages($args, $ctx),
                readOnly: false
            ),
            new ToolDefinition(
                'catalog_delete_product_images',
                'Catalog: delete photos of a product',
                'Delete photos of a product of this shop (see catalog_get_product_images), for instance the old ones once the new ones are on it. '
                . 'A photo other shops show too is only taken off this shop, unless all_shops is true: then it is deleted everywhere. '
                . 'A photo no shop shows any more is deleted with its files, for good. When the cover goes, the first photo left becomes the cover. '
                . 'Always run it first with dry_run true: it lists the photos that would go (with previews true, it shows them, at a cost); '
                . 'tell the user and wait for their go, then run it with dry_run false. At most 20 photos per call.',
                [
                    'product_id' => Schema::id('Product.'),
                    'image_ids' => Schema::idList('Photos of the product on this shop to delete.'),
                    'all_shops' => Schema::boolean('Delete them from every shop that shows them, not only this one.'),
                    'dry_run' => Schema::boolean('true (default): show what would be deleted, nothing is written.', true),
                    'previews' => Schema::boolean('With dry_run: show the photos, small (default false).'),
                ],
                ['product_id', 'image_ids'],
                Capability::PRODUCTS_UPDATE,
                fn (Args $args, AuthContext $ctx): ToolOutput => $this->deleteProductImages($args, $ctx),
                readOnly: false,
                destructive: true,
                // As in the back office: deleting a product image needs the delete right on products.
                alsoRequires: [Capability::PRODUCTS_DELETE]
            ),
        ];
    }

    private function listDroppedImages(Args $args, AuthContext $ctx): ToolOutput
    {
        $page = max(1, (int) $args->int('page', 1));
        $includeAttached = (bool) $args->bool('include_attached', false);
        $previews = (bool) $args->bool('previews', false);
        $rows = $this->store->page($ctx->idShop, $includeAttached, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        $total = $this->store->count($ctx->idShop, $includeAttached);

        $images = [];
        $pictures = [];
        foreach ($rows as $row) {
            $image = [
                'dropped_image_id' => (int) $row['id_dropped_image'],
                'file_name' => (string) $row['original_name'],
                'size' => sprintf('%d × %d px, %d KB', $row['width'], $row['height'], round((int) $row['bytes'] / 1024)),
                'dropped_at' => (string) $row['date_add'],
            ];
            $attachments = array_map(
                static fn (array $a): array => ['product_id' => $a['product_id'], 'image_id' => $a['image_id']] + ($a['done'] ? [] : ['unfinished' => true]),
                DroppedImageStore::attachmentsOf($row)
            );
            if ([] !== $attachments) {
                $image['attached_to'] = $attachments;
            }
            $images[] = $image;
            if ($previews && is_file($this->store->previewPath($row))) {
                try {
                    $pictures[] = [
                        'label' => sprintf('Dropped photo %d: %s', $image['dropped_image_id'], $image['file_name']),
                        'jpeg' => $this->preparer->thumbnail($this->store->previewPath($row)),
                    ];
                } catch (\InvalidArgumentException|\RuntimeException $e) {
                    // A damaged preview: the photo is listed without it.
                    $this->logger->warning('Dropped photo preview cannot be read: ' . $e->getMessage(), [
                        'id_dropped_image' => $image['dropped_image_id'],
                        'id_shop' => $ctx->idShop,
                    ]);
                }
            }
        }

        $summary = [
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PAGE_SIZE)),
            'total' => $total,
            'images' => $images,
        ];
        if (0 === $total) {
            $summary['note'] = 'No photo waiting. The user drops them in the back office, ' . self::DROP_PAGE . '.';
        }

        return self::withPictures($summary, $pictures);
    }

    private function getProductImages(Args $args, AuthContext $ctx): ToolOutput
    {
        $ids = $args->intList('product_ids', 1000) ?? [];
        if ([] === $ids || count($ids) > self::MAX_PRODUCTS) {
            throw new InvalidArgumentsException(sprintf('Give 1 to %d product ids (see catalog_find_products).', self::MAX_PRODUCTS));
        }
        $previews = (bool) $args->bool('previews', false);
        $products = $this->products($ids, $ctx->idShop, $ctx->idLang);

        $result = [];
        $pictures = [];
        foreach ($products as $idProduct => $product) {
            $images = [];
            foreach ($this->attacher->images($idProduct, $ctx->idShop, $ctx->idLang, false) as $image) {
                $images[] = ['image_id' => $image['id'], 'position' => $image['position'], 'cover' => $image['cover'], 'legend' => $image['legend']];
                $preview = $previews ? $this->productImagePreview($image['id'], $ctx) : null;
                if (null !== $preview) {
                    $pictures[] = ['label' => sprintf('Product %d, image %d%s', $idProduct, $image['id'], $image['cover'] ? ' (cover)' : ''), 'jpeg' => $preview];
                }
            }
            $combinations = array_map(static fn (array $combination): array => [
                'combination_id' => $combination['id'],
                'name' => $combination['name'],
                'reference' => $combination['reference'],
                'ean13' => $combination['ean13'],
                'image_ids' => $combination['imageIds'],
            ], $this->attacher->combinations($idProduct, $ctx->idShop, $ctx->idLang));
            $result[] = ['product_id' => $idProduct] + $product + ['images' => $images]
                + ([] === $combinations ? [] : ['combinations' => $combinations]);
        }

        return self::withPictures([
            'products' => $result,
            'not_on_this_shop' => array_values(array_diff($ids, array_keys($products))),
        ], $pictures);
    }

    /**
     * @return array<string, mixed>
     */
    private function attachDroppedImages(Args $args, AuthContext $ctx): array
    {
        $deadline = $this->writeDeadline();
        $idShop = $ctx->idShop;
        // Every entry is checked before anything is written.
        $entries = PhotoAttachments::parse(
            $args->raw('attachments'),
            fn (string $iso): int => $this->languages->resolveIdLang($iso, $idShop, $ctx->idLang)
        );
        $dryRun = (bool) $args->bool('dry_run', true);

        $dropped = $this->store->getMany(array_column($entries, 'dropped_image_id'), $idShop);
        $missing = array_values(array_diff(array_unique(array_column($entries, 'dropped_image_id')), array_keys($dropped)));
        if ([] !== $missing) {
            throw new NotFoundException(sprintf('Unknown dropped photo(s) %s (see catalog_list_dropped_images).', implode(', ', $missing)));
        }
        $productIds = array_values(array_unique(array_column($entries, 'product_id')));
        $products = $this->products($productIds, $idShop, $ctx->idLang);
        $notOnShop = array_values(array_diff($productIds, array_keys($products)));
        if ([] !== $notOnShop) {
            throw new NotFoundException(sprintf('Not on this shop: product(s) %s (see catalog_find_products).', implode(', ', $notOnShop)));
        }
        // A photo goes on every shop of its product.
        $productShops = [];
        foreach ($productIds as $idProduct) {
            $productShops[$idProduct] = $this->attacher->shopsOfProduct($idProduct);
            ShopAuthority::assertManagesAll($productShops[$idProduct], $ctx->employee, 'product');
        }
        $languageIds = $this->languages->languageIds($idShop);
        foreach ($entries as $index => $entry) {
            if ([] === $entry['legends']) {
                $entries[$index]['legends'] = $this->defaultLegends($idShop, $entry['product_id'], $entry['combination_ids'], $languageIds);
            }
        }

        $plan = $this->plan($entries, $dropped, $products, $productShops, $ctx, $deadline, $dryRun);
        if (!$dryRun) {
            $plan = $this->write($plan, $dropped, $ctx, $deadline);
        }
        $counts = self::counts($plan);
        $result = ['dry_run' => $dryRun, 'skipped' => $counts['skip']]
            + ($dryRun ? ['would_add' => $counts['add'], 'would_link' => $counts['link']] : ['added' => $counts['add'], 'linked' => $counts['link']])
            + ['remaining' => $counts['remaining'], 'photos' => $this->presentPlan($plan, $idShop)];

        return $result + ($counts['remaining'] > 0 ? ['next' => self::NEXT_HINT] : []);
    }

    /**
     * @return array<string, mixed>
     */
    private function attachDroppedFolders(Args $args, AuthContext $ctx): array
    {
        $deadline = $this->writeDeadline();
        $idShop = $ctx->idShop;
        $folders = $args->raw('folders') ?? [];
        if (!is_array($folders)) {
            throw new InvalidArgumentsException('Argument "folders" must be a list of folder names.');
        }
        $coverFirst = (bool) $args->bool('cover_first', false);
        $dryRun = (bool) $args->bool('dry_run', true);
        $prefixes = array_values(array_filter(array_map(
            static fn (mixed $folder): string => is_string($folder) ? DroppedImageStore::relativeName($folder) : '',
            $folders
        )));

        $dropped = [];
        // Products already given photos of these folders by an earlier call: their cover is set.
        $started = [];
        foreach ($this->store->page($idShop, true, 0, $this->store->count($idShop, true)) as $row) {
            $name = (string) $row['original_name'];
            $inFolders = [] === $prefixes || [] !== array_filter($prefixes, static fn (string $prefix): bool => str_starts_with(mb_strtolower($name), mb_strtolower($prefix) . '/'));
            if (!$inFolders) {
                continue;
            }
            foreach (DroppedImageStore::attachmentsOf($row) as $attachment) {
                if ($attachment['done']) {
                    $started[$attachment['product_id']] = true;
                }
            }
            if (null === $row['date_attached'] && is_file($this->store->path($row))) {
                $dropped[(int) $row['id_dropped_image']] = $row;
            }
        }
        if ([] === $dropped) {
            return ['dry_run' => $dryRun, 'note' => 'No photo waiting' . ([] === $prefixes ? '' : ' in these folders') . '. The user drops them in the back office, ' . self::DROP_PAGE . '.'];
        }
        // Natural order of the names: "-2" before "-10".
        uasort($dropped, static fn (array $a, array $b): int => strnatcasecmp((string) $a['original_name'], (string) $b['original_name']));

        $names = array_map(static fn (array $row): string => (string) $row['original_name'], $dropped);
        $keys = [];
        foreach ($names as $name) {
            array_push($keys, ...PhotoFolders::candidates($name));
        }
        $resolved = PhotoFolders::resolve($names, $this->targets->find($idShop, $keys));

        $unmatched = [];
        $notes = [];
        $byProduct = [];
        foreach ($resolved as $idDropped => $target) {
            if (isset($target['error'])) {
                $unmatched[] = ['dropped_image_id' => $idDropped, 'file_name' => $names[$idDropped], 'reason' => $target['error']];
                continue;
            }
            if (isset($target['note'])) {
                $notes[] = ['dropped_image_id' => $idDropped, 'file_name' => $names[$idDropped], 'note' => $target['note']];
            }
            $byProduct[$target['product']][] = ['dropped_image_id' => $idDropped, 'combination' => $target['combination']];
        }
        $products = $this->products(array_keys($byProduct), $idShop, $ctx->idLang);
        $languageIds = $this->languages->languageIds($idShop);

        $entries = [];
        $legends = [];
        $productShops = [];
        foreach ($byProduct as $idProduct => $photos) {
            $reason = null;
            if (!isset($products[$idProduct])) {
                $reason = sprintf('product %d is not on this shop', $idProduct);
            } else {
                $productShops[$idProduct] = $this->attacher->shopsOfProduct($idProduct);
                $reason = $this->unmanagedShopsReason($idProduct, $productShops[$idProduct], $ctx);
            }
            if (null !== $reason) {
                foreach ($photos as $photo) {
                    $unmatched[] = ['dropped_image_id' => $photo['dropped_image_id'], 'file_name' => $names[$photo['dropped_image_id']], 'reason' => $reason];
                }
                unset($byProduct[$idProduct]);
                continue;
            }
            foreach ($photos as $index => $photo) {
                $combinationIds = $photo['combination'] > 0 ? [$photo['combination']] : [];
                $legends[$idProduct . '-' . $photo['combination']] ??= $this->defaultLegends($idShop, $idProduct, $combinationIds, $languageIds);
                $entries[] = [
                    'dropped_image_id' => $photo['dropped_image_id'],
                    'product_id' => $idProduct,
                    'cover' => $coverFirst && 0 === $index && !isset($started[$idProduct]),
                    'legends' => $legends[$idProduct . '-' . $photo['combination']],
                    'combination_ids' => $combinationIds,
                ];
            }
        }

        $plan = $this->plan($entries, $dropped, $products, $productShops, $ctx, $deadline, $dryRun);
        $planned = self::counts($plan);
        $result = [
            'dry_run' => $dryRun,
            'products' => count($byProduct),
            ($dryRun ? 'would_add' : 'to_add') => $planned['add'],
            ($dryRun ? 'would_link' : 'to_link') => $planned['link'],
            'skipped' => $planned['skip'],
        ];
        if (!$dryRun) {
            $plan = $this->write($plan, $dropped, $ctx, $deadline);
        }
        $remaining = self::counts($plan)['remaining'];
        if (!$dryRun || $remaining > 0) {
            $result['remaining'] = $remaining;
        }

        return $result + [
            'by_product' => self::summary($plan),
            'unmatched' => $unmatched,
        ] + ([] === $notes ? [] : ['notes' => $notes])
          + ($remaining > 0 ? ['next' => self::NEXT_HINT] : []);
    }

    /**
     * @return array<string, mixed>
     */
    private function arrangeProductImages(Args $args, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $productId = $args->requireInt('product_id', 1);
        $wanted = self::rawIdList($args, 'image_ids');
        $coverImageId = $args->int('cover_image_id', null, 1);
        $allShops = (bool) $args->bool('all_shops', false);
        $dryRun = (bool) $args->bool('dry_run', true);

        if ([] === $this->products([$productId], $idShop, $ctx->idLang)) {
            throw new NotFoundException(sprintf('Product %d is not on this shop (see catalog_find_products).', $productId));
        }
        $images = $this->attacher->images($productId, $idShop, $ctx->idLang, false);
        $shown = array_column($images, 'id');
        if ([] === $wanted && null === $coverImageId) {
            throw new InvalidArgumentsException('Give the new order (image_ids), the new cover (cover_image_id), or both.');
        }
        if ([] !== $wanted && !PhotoOrder::isFullOrder($shown, $wanted)) {
            throw new InvalidArgumentsException(sprintf('image_ids must list every photo of product %d on this shop once: %s (see catalog_get_product_images).', $productId, implode(', ', $shown)));
        }
        if (null !== $coverImageId && !in_array($coverImageId, $shown, true)) {
            throw new NotFoundException(sprintf('Image %d is not a photo of product %d on this shop: %s.', $coverImageId, $productId, implode(', ', $shown)));
        }

        $previous = $this->attacher->order($productId);
        $order = [] === $wanted ? $previous : PhotoOrder::reorder($previous, $shown, $wanted);
        $previousCover = null;
        foreach ($images as $image) {
            if ($image['cover']) {
                $previousCover = $image['id'];
            }
        }

        // Each shop shows its own photos in the shared order: only the shops that show
        // the photos moved, or the new cover, see a change.
        $touched = [];
        $moved = [] === $wanted || $order === $previous ? [] : $shown;
        foreach (null === $coverImageId ? $moved : array_merge($moved, [$coverImageId]) as $idImage) {
            $touched = array_merge($touched, $this->attacher->shopsOfImage($idImage));
        }
        $touched = array_values(array_unique($touched));
        sort($touched);
        $others = array_values(array_diff($touched, [$idShop]));
        if ([] !== $others && !$allShops) {
            throw new ConflictException(sprintf(
                'Product %d shows these photos on %s too: their order and the cover change there as well. Tell the user, then call again with all_shops true if they agree.',
                $productId,
                implode(', ', array_map($this->shopLabeler(), $others))
            ));
        }
        if ([] !== $others) {
            ShopAuthority::assertManagesAll($touched, $ctx->employee, 'product photo');
        }

        $result = [
            'dry_run' => $dryRun,
            'product_id' => $productId,
            'order' => array_values(array_filter($order, static fn (int $id): bool => in_array($id, $shown, true))),
            'cover' => $coverImageId ?? $previousCover,
            'previous_order' => $shown,
            'previous_cover' => $previousCover,
            'shops' => [] === $touched ? [$idShop] : $touched,
        ];
        if ($dryRun) {
            return $result;
        }

        $this->attacher->arrange($productId, $order, $coverImageId);
        $this->logger->info(sprintf(
            'catalog_arrange_product_images: product %d order %s (was %s), cover %s (was %s)',
            $productId,
            implode(' ', $result['order']),
            implode(' ', $shown),
            (string) $result['cover'],
            (string) $previousCover
        ), ['id_shop' => $idShop, 'id_employee' => (int) $ctx->employee->id, 'id_product' => $productId]);

        return $result;
    }

    private function deleteProductImages(Args $args, AuthContext $ctx): ToolOutput
    {
        $idShop = $ctx->idShop;
        $productId = $args->requireInt('product_id', 1);
        $allShops = (bool) $args->bool('all_shops', false);
        $dryRun = (bool) $args->bool('dry_run', true);
        $previews = (bool) $args->bool('previews', false);

        if ([] === $this->products([$productId], $idShop, $ctx->idLang)) {
            throw new NotFoundException(sprintf('Product %d is not on this shop (see catalog_find_products).', $productId));
        }
        $wanted = array_values(array_unique(self::rawIdList($args, 'image_ids')));
        if ([] === $wanted || count($wanted) > self::MAX_DELETIONS) {
            throw new InvalidArgumentsException(sprintf('Give between 1 and %d photos to delete.', self::MAX_DELETIONS));
        }
        $images = $this->attacher->images($productId, $idShop, $ctx->idLang, false);
        $shown = array_column($images, 'id');
        $unknown = array_diff($wanted, $shown);
        if ([] !== $unknown) {
            throw new NotFoundException(sprintf('Not photos of product %d on this shop: %s. Its photos: %s.', $productId, implode(', ', $unknown), implode(', ', $shown)));
        }

        $shopsOf = [];
        foreach ($wanted as $idImage) {
            $shopsOf[$idImage] = $this->attacher->shopsOfImage($idImage);
        }
        if ($allShops) {
            ShopAuthority::assertManagesAll(array_values(array_unique(array_merge(...array_values($shopsOf)))), $ctx->employee, 'product photo');
        }
        $shopName = $this->shopLabeler();
        $deletions = [];
        foreach ($wanted as $idImage) {
            $shops = $shopsOf[$idImage];
            $from = $allShops ? $shops : [$idShop];
            $kept = array_values(array_diff($shops, $from));
            $deletions[] = [
                'image_id' => $idImage,
                'removed_from' => array_map($shopName, $from),
                'kept_on' => array_map($shopName, $kept),
                'deleted_for_good' => [] === $kept,
            ];
        }
        $result = [
            'dry_run' => $dryRun,
            'product_id' => $productId,
            'deletions' => $deletions,
            'photos_left_on_this_shop' => array_values(array_diff($shown, $wanted)),
        ];

        if ($dryRun) {
            $pictures = [];
            foreach ($previews ? $wanted : [] as $idImage) {
                $preview = $this->productImagePreview($idImage, $ctx);
                if (null !== $preview) {
                    $pictures[] = ['label' => sprintf('Product %d, image %d (to delete)', $productId, $idImage), 'jpeg' => $preview];
                }
            }

            return self::withPictures($result, $pictures);
        }

        $done = [];
        foreach ($deletions as $index => $deletion) {
            $idImage = $deletion['image_id'];
            try {
                $this->attacher->remove($productId, $idImage, $allShops ? $this->attacher->shopsOfImage($idImage) : [$idShop]);
                $done[] = $idImage;
            } catch (\Throwable $e) {
                $reference = bin2hex(random_bytes(4));
                $result['deletions'][$index]['error'] = sprintf('not removed (reference %s: the details are in the shop logs)', $reference);
                $this->logger->error(sprintf('catalog_delete_product_images: image not removed [ref %s]: %s', $reference, $e->getMessage()), [
                    'id_shop' => $idShop,
                    'id_product' => $productId,
                    'id_image' => $idImage,
                    'file' => $e->getFile() . ':' . $e->getLine(),
                ], (int) $ctx->employee->id);
            }
        }
        if ([] !== $done) {
            $this->logger->info(sprintf(
                'catalog_delete_product_images: product %d images %s%s',
                $productId,
                implode(' ', $done),
                $allShops ? ' (all shops)' : ''
            ), ['id_shop' => $idShop, 'id_employee' => (int) $ctx->employee->id, 'id_product' => $productId]);
        }
        $result['deleted'] = $done;
        $result['cover'] = null;
        foreach ($this->attacher->images($productId, $idShop, $ctx->idLang, false) as $image) {
            if ($image['cover']) {
                $result['cover'] = $image['id'];
            }
        }

        return ToolOutput::data($result);
    }

    /**
     * What happens to each photo, checked against the photos the products already show on
     * any of their shops. Reading those photos the first time fingerprints each original,
     * which takes time: past the deadline, the products not read yet wait for the next call.
     *
     * @param list<array{dropped_image_id: int, product_id: int, cover: bool, legends: array<int, string>, combination_ids: list<int>}> $entries
     * @param array<int, array<string, mixed>> $dropped rows by id
     * @param array<int, array{name: string, reference: string}> $products
     * @param array<int, list<int>> $productShops shops of each product
     *
     * @return list<array<string, mixed>>
     */
    private function plan(array $entries, array $dropped, array $products, array $productShops, AuthContext $ctx, float $deadline, bool $dryRun): array
    {
        $idShop = $ctx->idShop;
        $combinations = [];
        foreach ($entries as $entry) {
            if ([] === $entry['combination_ids']) {
                continue;
            }
            $idProduct = $entry['product_id'];
            $combinations[$idProduct] ??= array_column($this->attacher->combinations($idProduct, $idShop, $ctx->idLang), null, 'id');
            $unknown = array_diff($entry['combination_ids'], array_keys($combinations[$idProduct]));
            if ([] !== $unknown) {
                throw new NotFoundException(sprintf('Product %d has no combination %s on this shop (see catalog_get_product_images).', $idProduct, implode(', ', $unknown)));
            }
        }

        // Images an earlier call left unfinished (journaled before they were built): they are
        // completed, and never taken for a photo the product already shows.
        $resume = [];
        $unfinished = [];
        foreach ($entries as $entry) {
            $idProduct = $entry['product_id'];
            $idImage = DroppedImageStore::unfinishedImage($dropped[$entry['dropped_image_id']], $idProduct);
            if (null === $idImage) {
                continue;
            }
            if ($this->attacher->exists($idProduct, $idImage)) {
                $resume[$entry['dropped_image_id'] . '-' . $idProduct] = $idImage;
                $unfinished[$idProduct][] = $idImage;
            } elseif (!$dryRun) {
                $this->store->forgetAttachment($entry['dropped_image_id'], $idProduct, $idImage);
            }
        }

        $plan = [];
        $existing = [];
        $covers = [];
        $planned = [];
        $plannedAt = [];
        foreach ($entries as $entry) {
            $idProduct = $entry['product_id'];
            $row = $dropped[$entry['dropped_image_id']];
            $details = [
                'file_name' => (string) $row['original_name'],
                'product' => $products[$idProduct]['name'],
                'reference' => $products[$idProduct]['reference'],
            ];
            if (!isset($existing[$idProduct])) {
                if (microtime(true) > $deadline) {
                    $plan[] = $entry + $details + ['action' => self::NEXT_CALL, 'same_as_image_id' => null];
                    continue;
                }
                $existing[$idProduct] = $this->attacher->imagesOfAllShops($idProduct, $unfinished[$idProduct] ?? []);
                $covers[$idProduct] = null;
                foreach ($this->attacher->images($idProduct, $idShop, $ctx->idLang, false) as $image) {
                    if ($image['cover']) {
                        $covers[$idProduct] = $image['id'];
                    }
                }
            }
            $fingerprint = ImageFingerprint::fromString((string) $row['fingerprint']);
            $resumed = $resume[$entry['dropped_image_id'] . '-' . $idProduct] ?? null;
            $same = null === $resumed ? $this->attacher->findSame($fingerprint, $existing[$idProduct]) : null;
            // Two dropped files of one picture, in the same call: the second is skipped too.
            $sameDropped = null === $same ? $this->attacher->findSame($fingerprint, $planned[$idProduct] ?? []) : null;
            $extra = ['same_as_image_id' => $same];

            if (null !== $same) {
                // Already on the product: only what it lacks, on the shops, combinations and cover asked.
                $missingShops = array_values(array_diff($productShops[$idProduct] ?? [], $this->attacher->shopsOfImage($same)));
                $toLink = array_values(array_filter(
                    $entry['combination_ids'],
                    static fn (int $id): bool => !in_array($same, $combinations[$idProduct][$id]['imageIds'], true)
                ));
                $makeCover = $entry['cover'] && $covers[$idProduct] !== $same;
                $changes = [];
                if ([] !== $missingShops) {
                    $changes[] = 'added to shop(s) ' . implode(', ', $missingShops);
                }
                if ([] !== $toLink) {
                    $changes[] = 'linked to combination(s) ' . implode(', ', $toLink);
                }
                if ($makeCover) {
                    $changes[] = 'made the cover';
                }
                $action = [] === $changes
                    ? 'skip: the product already shows this photo'
                    : sprintf('link: the product already shows this photo (image %d), %s', $same, implode(', ', $changes));
                $extra += ['add_to_shops' => $missingShops, 'make_cover' => $makeCover];
            } elseif (null !== $sameDropped) {
                $action = sprintf('skip: same picture as dropped photo %d, added in this call', $sameDropped);
                // Its combinations and its cover go with the copy that is added.
                $first = $plannedAt[$idProduct][$sameDropped];
                $plan[$first]['combination_ids'] = array_values(array_unique(array_merge($plan[$first]['combination_ids'], $entry['combination_ids'])));
                $plan[$first]['cover'] = $plan[$first]['cover'] || $entry['cover'];
                $extra['same_as_dropped_image_id'] = $sameDropped;
            } else {
                $action = 'add';
                $planned[$idProduct][] = ['id' => $entry['dropped_image_id'], 'fingerprint' => $fingerprint];
                $plannedAt[$idProduct][$entry['dropped_image_id']] = count($plan);
                if (null !== $resumed) {
                    $extra['resume_image_id'] = $resumed;
                }
            }
            $plan[] = $entry + $details + ['action' => $action] + $extra;
        }

        return $plan;
    }

    /**
     * @param list<array<string, mixed>> $plan
     *
     * @return array{add: int, link: int, skip: int, remaining: int}
     */
    private static function counts(array $plan): array
    {
        $count = ['add' => 0, 'link' => 0, 'skip' => 0, 'remaining' => 0];
        foreach ($plan as $item) {
            $action = (string) $item['action'];
            $key = match (true) {
                'add' === $action, 'added' === $action => 'add',
                'linked' === $action, str_starts_with($action, 'link:') => 'link',
                self::NEXT_CALL === $action => 'remaining',
                default => 'skip',
            };
            ++$count[$key];
        }

        return $count;
    }

    /**
     * Writes the plan, one photo at a time: a failure stops it and says what was written.
     * Past the deadline, the photos left wait for the next call. The photos the products
     * already show are recorded as attached too, so that they stop waiting.
     *
     * @param list<array<string, mixed>> $plan
     * @param array<int, array<string, mixed>> $dropped rows by id
     *
     * @return list<array<string, mixed>>
     */
    private function write(array $plan, array $dropped, AuthContext $ctx, float $deadline): array
    {
        $added = [];
        $imageOf = [];
        foreach ($plan as $index => $item) {
            $action = (string) $item['action'];
            $idDropped = (int) $item['dropped_image_id'];
            $idProduct = (int) $item['product_id'];
            if (self::NEXT_CALL === $action) {
                continue;
            }
            if (str_starts_with($action, 'skip:')) {
                if (null !== $item['same_as_image_id']) {
                    $this->store->recordAttachment($idDropped, $idProduct, (int) $item['same_as_image_id']);
                }
                continue;
            }
            if (microtime(true) > $deadline) {
                $plan[$index]['action'] = self::NEXT_CALL;
                continue;
            }
            $link = str_starts_with($action, 'link:');
            $row = $dropped[$idDropped];
            $journaled = $item['resume_image_id'] ?? null;
            try {
                if ($link) {
                    $idImage = (int) $item['same_as_image_id'];
                    $this->attacher->extend($idProduct, $idImage, $item['add_to_shops'], $item['combination_ids'], $item['make_cover']);
                } elseif (null !== $journaled) {
                    $idImage = (int) $journaled;
                    $this->attacher->finish($this->store->path($row), ImageFingerprint::fromString((string) $row['fingerprint']), $idProduct, $idImage, $item['cover'], $item['combination_ids']);
                } else {
                    $idImage = $this->attacher->attach(
                        $this->store->path($row),
                        ImageFingerprint::fromString((string) $row['fingerprint']),
                        $idProduct,
                        $item['cover'],
                        $item['legends'],
                        $item['combination_ids'],
                        function (int $newImage) use ($idDropped, $idProduct, &$journaled): void {
                            $journaled = $newImage;
                            $this->store->startAttachment($idDropped, $idProduct, $newImage);
                        }
                    );
                }
            } catch (\Throwable $e) {
                $this->logAdded($ctx, $added);
                if (null !== $journaled && !$this->attacher->exists($idProduct, (int) $journaled)) {
                    $this->store->forgetAttachment($idDropped, $idProduct, (int) $journaled);
                }
                if ($e instanceof ToolException) {
                    throw $e;
                }
                $reference = bin2hex(random_bytes(4));
                $this->logger->error(sprintf('Photo not put on its product [ref %s]: %s', $reference, $e->getMessage()), [
                    'id_shop' => $ctx->idShop,
                    'id_dropped_image' => $idDropped,
                    'id_product' => $idProduct,
                    'file' => $e->getFile() . ':' . $e->getLine(),
                ], (int) $ctx->employee->id);
                throw new ToolException(
                    sprintf(
                        'Dropped photo %d could not be put on product %d (reference %s: the details are in the shop logs). Already added: %s; not added: the others.',
                        $idDropped,
                        $idProduct,
                        $reference,
                        [] === $added ? 'none' : implode(', ', array_map(static fn (array $a): string => sprintf('photo %d on product %d', $a['dropped_image_id'], $a['product_id']), $added))
                    ),
                    'Once the cause is fixed, call again with the same arguments: the photos already added are skipped.'
                );
            }
            $this->store->recordAttachment($idDropped, $idProduct, $idImage);
            $imageOf[$idProduct][$idDropped] = $idImage;
            $plan[$index]['image_id'] = $idImage;
            $plan[$index]['action'] = $link ? 'linked' : 'added';
            $added[] = $plan[$index];
        }
        // A second file of a picture added in this call: attached to the image of the first.
        foreach ($plan as $item) {
            $first = $item['same_as_dropped_image_id'] ?? null;
            if (null !== $first && isset($imageOf[$item['product_id']][$first])) {
                $this->store->recordAttachment((int) $item['dropped_image_id'], (int) $item['product_id'], $imageOf[$item['product_id']][$first]);
            }
        }
        $this->logAdded($ctx, $added);

        return $plan;
    }

    /**
     * The plan by product, file names only: short enough for hundreds of photos.
     *
     * @param list<array<string, mixed>> $plan
     *
     * @return list<array<string, mixed>>
     */
    private static function summary(array $plan): array
    {
        $products = [];
        foreach ($plan as $item) {
            $id = $item['product_id'];
            $products[$id] ??= ['product_id' => $id, 'reference' => $item['reference'], 'name' => $item['product'], 'photos' => []];
            $file = basename((string) $item['file_name']);
            $products[$id]['photos'][] = $file
                . ([] === $item['combination_ids'] ? '' : ' (combination ' . implode(', ', $item['combination_ids']) . ')')
                . ($item['cover'] ? ' (cover)' : '')
                . ': ' . (str_starts_with($item['action'], 'link:') ? 'link' : $item['action']);
        }

        return array_values($products);
    }

    /**
     * The plan as the agent reads it: legends by language ISO code, internal keys left out.
     *
     * @param list<array<string, mixed>> $plan
     *
     * @return list<array<string, mixed>>
     */
    private function presentPlan(array $plan, int $idShop): array
    {
        return array_map(function (array $item) use ($idShop): array {
            $legends = [];
            foreach ($item['legends'] as $idLang => $legend) {
                $legends[$this->languages->isoCode((int) $idLang, $idShop)] = $legend;
            }
            $item['legends'] = $legends;
            unset($item['make_cover'], $item['resume_image_id'], $item['same_as_dropped_image_id']);
            if ([] === ($item['add_to_shops'] ?? [])) {
                unset($item['add_to_shops']);
            }

            return $item;
        }, $plan);
    }

    /**
     * @param list<int> $combinationIds
     * @param list<int> $languageIds
     *
     * @return array<int, string> by language id
     */
    private function defaultLegends(int $idShop, int $idProduct, array $combinationIds, array $languageIds): array
    {
        return $this->targets->legends($idShop, $idProduct, 1 === count($combinationIds) ? $combinationIds[0] : 0, $languageIds);
    }

    /**
     * Why the photos of this product cannot go on it, when the employee cannot manage all its shops.
     */
    /**
     * @param list<int> $shopIds shops of the product
     */
    private function unmanagedShopsReason(int $idProduct, array $shopIds, AuthContext $ctx): ?string
    {
        try {
            ShopAuthority::assertManagesAll($shopIds, $ctx->employee, 'product');
        } catch (ForbiddenException) {
            return sprintf('product %d is also on shops your employee account cannot manage', $idProduct);
        }

        return null;
    }

    /**
     * When writing stops: WRITE_SECONDS, or well within max_execution_time when it is shorter,
     * counted from the start of the request.
     */
    private function writeDeadline(): float
    {
        $start = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
        $limit = (int) ini_get('max_execution_time');
        $seconds = $limit > 0 ? min(self::WRITE_SECONDS, (int) floor($limit * 0.6)) : self::WRITE_SECONDS;

        return $start + $seconds;
    }

    /**
     * @param list<array<string, mixed>> $added
     */
    private function logAdded(AuthContext $ctx, array $added): void
    {
        if ([] === $added) {
            return;
        }
        $this->logger->info('catalog_attach_dropped_images: ' . implode(', ', array_map(
            static fn (array $a): string => sprintf('product %d image %d', $a['product_id'], $a['image_id'])
                . ([] === $a['combination_ids'] ? '' : ' combinations ' . implode(' ', $a['combination_ids'])),
            $added
        )), ['id_shop' => $ctx->idShop, 'id_employee' => (int) $ctx->employee->id]);
    }

    /**
     * Name and reference of the products that are on the shop.
     *
     * @param list<int> $ids
     *
     * @return array<int, array{name: string, reference: string}>
     */
    private function products(array $ids, int $idShop, int $idLang): array
    {
        $products = [];
        foreach ($this->finder->describe($idShop, $idLang, array_map('intval', $ids)) as $product) {
            $products[$product['id']] = ['name' => $product['name'], 'reference' => $product['reference']];
        }

        return $products;
    }

    /**
     * A product image as the agent sees it: the smallest generated JPEG that covers a
     * preview, made smaller still.
     */
    private function productImagePreview(int $idImage, AuthContext $ctx): ?string
    {
        $folder = _PS_PRODUCT_IMG_DIR_ . \Image::getImgFolderStatic($idImage);
        $candidates = [];
        foreach (\ImageType::getImagesTypes('products') ?: [] as $type) {
            $side = max((int) $type['width'], (int) $type['height']);
            if ($side >= ImagePreparer::AGENT_SIDE) {
                $candidates[$side] = $folder . $idImage . '-' . $type['name'] . '.jpg';
            }
        }
        ksort($candidates);
        $candidates[] = $folder . $idImage . '.jpg';
        foreach ($candidates as $file) {
            if (is_file($file)) {
                try {
                    return $this->preparer->thumbnail($file);
                } catch (\InvalidArgumentException|\RuntimeException $e) {
                    $this->logger->warning('Product image preview cannot be read: ' . $e->getMessage(), ['id_image' => $idImage, 'id_shop' => $ctx->idShop]);

                    return null;
                }
            }
        }

        return null;
    }

    /**
     * "Shop name (id)", for the messages that list shops.
     *
     * @return \Closure(int): string
     */
    private function shopLabeler(): \Closure
    {
        $names = [];
        foreach (\Shop::getShops(false) as $id => $shop) {
            $names[(int) $id] = (string) $shop['name'];
        }

        return static fn (int $shop): string => ($names[$shop] ?? '#' . $shop) . ' (' . $shop . ')';
    }

    /**
     * A list of ids as given, duplicates kept: the order of a product's photos must name each once.
     *
     * @return list<int>
     */
    private static function rawIdList(Args $args, string $key): array
    {
        $value = $args->raw($key) ?? [];
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" must be an array of integers.', $key));
        }
        $ids = [];
        foreach ($value as $item) {
            if (is_string($item) && ctype_digit($item)) {
                $item = (int) $item;
            }
            if (!is_int($item) || $item <= 0) {
                throw new InvalidArgumentsException(sprintf('Argument "%s" must only contain positive integers.', $key));
            }
            $ids[] = $item;
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<array{label: string, jpeg: string}> $pictures
     */
    private static function withPictures(array $data, array $pictures): ToolOutput
    {
        $output = ToolOutput::data($data);
        foreach ($pictures as $picture) {
            $output = $output->withImage($picture['label'], $picture['jpeg']);
        }

        return $output;
    }
}
