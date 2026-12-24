<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\CatalogStructure\ShopLinks;
use Mintfull\MintyMcpServer\CatalogStructure\ShopScope;
use Mintfull\MintyMcpServer\Combination\CombinationGateway;
use Mintfull\MintyMcpServer\Combination\CombinationPlanner;
use Mintfull\MintyMcpServer\Combination\CombinationRepository;
use Mintfull\MintyMcpServer\Combination\GenerationFailed;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Pricing\GuardedCall;
use Mintfull\MintyMcpServer\Pricing\LimitBreach;
use Mintfull\MintyMcpServer\Pricing\PriceGuard;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\DryRun;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Support\Money;

/**
 * Combinations of a product (the variants made of attribute values: size, colour...), as the
 * Combinations tab of the product page: list, generate from attribute values, edit one or
 * several, delete.
 *
 * Multistore, as the back office in a single shop context: the values of a combination (impacts,
 * ecotax, minimal quantity, default...) are those of the shop of the token; its reference, barcodes,
 * images and supplier references are shared by every shop it is on (all_shops), and so is the
 * product type. combinations_set_shops adds combinations to the other shops of the product, or
 * takes them out of some of them.
 */
final class CombinationTools implements ToolProviderInterface
{
    /** Combinations a bulk edit or a delete takes at most (each one is a recorded object of the history). */
    public const MAX_BATCH = 200;

    /** Suppliers one combination_update call sets at most. */
    public const MAX_SUPPLIERS = 20;

    private const TYPE_COMBINATIONS = 'combinations';
    private const TYPE_STANDARD = 'standard';
    private const SAMPLE = 20;
    /** Specific prices a change of shops lists at most (their count is given in full). */
    private const SAMPLE_PRICES = 100;
    private const LABEL = 'combination';
    private const LIST_HINT = 'List the combinations of the product with combinations_list.';
    private const LIMIT_HELP = 'A new price impact or ecotax that moves the price of a combination (product price + impact, tax excluded, plus the '
        . 'ecotax when it is on) by more than the shop "Maximum price change (%)", up or down, is refused unless confirm_over_limit is true; '
        . 'ask the user before confirming.';

    /**
     * Arguments shared by every shop of a combination => [Combination property, max length].
     * The lengths are those of Combination::$definition on PrestaShop 8.1 to 9.2.
     */
    private const SHARED_FIELDS = [
        'reference' => ['reference', 64],
        'ean13' => ['ean13', 13],
        'upc' => ['upc', 12],
        'mpn' => ['mpn', 40],
        'isbn' => ['isbn', 32],
    ];

    /**
     * Arguments of the shop of the token => [Combination property, type, min, max].
     */
    private const SHOP_FIELDS = [
        'price_impact_tax_excl' => ['price', 'float', -1e9, 1e9],
        'ecotax_tax_excl' => ['ecotax', 'float', 0, 1e9],
        'weight_impact' => ['weight', 'float', -1e6, 1e6],
        'wholesale_price' => ['wholesale_price', 'float', 0, 1e9],
        'unit_price_impact' => ['unit_price_impact', 'float', -1e9, 1e9],
        'minimal_quantity' => ['minimal_quantity', 'int', 1, 1000000],
        'low_stock_threshold' => ['low_stock_threshold', 'int', 0, 1000000],
        'low_stock_alert' => ['low_stock_alert', 'bool', 0, 0],
        'available_date' => ['available_date', 'date', 0, 0],
    ];

    public function __construct(
        private readonly CombinationRepository $combinations,
        private readonly CombinationGateway $gateway,
        private readonly ShopScope $scope,
        private readonly LanguageResolver $languages,
        private readonly ModuleLogger $logger,
        private readonly PriceGuard $guard,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(
            new CombinationRepository($db),
            new CombinationGateway(),
            new ShopScope(new ShopLinks($db)),
            new LanguageResolver(),
            $logger,
            PriceGuard::create($db, $logger)
        );
    }

    public function getTools(): array
    {
        $productId = Schema::id('Product id (see products_search).');
        $dryRun = Schema::boolean(DryRun::SCHEMA_DEFAULT_TRUE, true);

        return [
            new ToolDefinition(
                'combinations_list',
                'Combinations: list',
                'Combinations of a product on this shop, as the Combinations tab of the product page: attribute values, reference, '
                . 'EAN-13, UPC, MPN, ISBN, impacts on the price (tax excluded), weight and unit price, ecotax, cost price, minimal quantity, '
                . 'low stock level and alert, availability date, default combination, available quantity, the ids of the images each one shows '
                . '(product_image_ids lists the images of the product that can be linked), the reference, price and currency each supplier of the '
                . 'product gives it, and the shops it is on (shop_ids; product_shops lists the shops of the product).',
                [
                    'product_id' => $productId,
                    'combination_ids' => Schema::idList('Only these combinations.'),
                    'language' => Schema::language(),
                ] + Schema::pagination(50, self::MAX_BATCH),
                ['product_id'],
                Capability::PRODUCTS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listCombinations($args, $ctx)
            ),
            new ToolDefinition(
                'combinations_generate',
                'Combinations: generate',
                'Generate the combinations of a product from attribute values, as the back-office generator: one combination per mix of one value of each '
                . 'group given (3 sizes and 2 colours make 6), the combinations the product already has are skipped. A standard product becomes a '
                . 'product with combinations; packs and virtual products are refused, and so is a standard product that still holds stock (set it to 0 '
                . 'with stock_set_quantity first: the stock then goes per combination). New combinations start with no impact and no stock, on this shop; '
                . 'the first one becomes the default when the product has none. ' . sprintf('At most %d new combinations per call. ', CombinationPlanner::MAX_NEW)
                . 'Always run it first with dry_run true (the default), show the user the combinations it will create, and wait for their go. '
                . 'change_revert deletes them again and puts the product type back.',
                [
                    'product_id' => $productId,
                    'attribute_value_ids' => Schema::idList('Attribute values to combine, of one or several groups (see attribute_groups_list and attribute_group_get).'),
                    'dry_run' => $dryRun,
                    'language' => Schema::language(),
                ],
                ['product_id', 'attribute_value_ids'],
                Capability::PRODUCTS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->generate($args, $ctx),
                readOnly: false
            ),
            new ToolDefinition(
                'combination_update',
                'Combinations: edit one',
                'Edit one combination: reference and barcodes, impacts on the price (tax excluded), weight and unit price, ecotax, cost price, minimal '
                . 'quantity, low stock level and alert, availability date, default combination, images, and the reference, price and currency each '
                . 'supplier of the product gives it. Only the fields given change. The impacts, ecotax and quantities are those of this shop; the '
                . 'reference, barcodes, images and supplier references are shared by every shop the combination is on: a change of them on a '
                . 'combination other shops also have is refused unless all_shops is true (tell the user which shops first). Stock is set with '
                . 'stock_set_quantity. ' . self::LIMIT_HELP . ' change_revert puts the former values back.',
                [
                    'combination_id' => Schema::id('Combination id (see combinations_list).'),
                    'reference' => Schema::string('Reference (SKU), 64 characters at most. "" clears it.'),
                    'ean13' => Schema::string('EAN-13 barcode, 13 digits at most. "" clears it.'),
                    'upc' => Schema::string('UPC barcode, 12 digits at most. "" clears it.'),
                    'mpn' => Schema::string('Manufacturer part number, 40 characters at most. "" clears it.'),
                    'isbn' => Schema::string('ISBN, 32 characters at most. "" clears it.'),
                ] + $this->shopFieldProperties() + [
                    'default' => Schema::boolean('true: make it the default combination of the product on this shop (the one shown first).'),
                    'image_ids' => Schema::idList('Images of the product this combination shows (see combinations_list product_image_ids). Replaces the list; [] shows the images of the product again.'),
                    'suppliers' => [
                        'type' => 'array',
                        'description' => 'What suppliers of the product give this combination, e.g. [{"supplier_id": 3, "reference": "PULL-S-RED", "price_tax_excl": 12.4, "currency": "EUR"}]. '
                            . 'Only the suppliers listed and the values given change. The supplier must already be a supplier of the product (product page, Options > Suppliers). '
                            . 'The reference given by the default supplier of the product is also the supplier reference of the combination.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'supplier_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Supplier id (see combinations_list suppliers, or suppliers_list).'],
                                'reference' => ['type' => 'string', 'description' => 'Reference this supplier gives the combination, 64 characters at most. "" clears it.'],
                                'price_tax_excl' => ['type' => 'number', 'minimum' => 0, 'description' => 'Purchase price from this supplier, tax excluded.'],
                                'currency' => ['type' => 'string', 'description' => 'ISO code of the currency of that price (EUR, USD...), a currency of the shop.'],
                            ],
                            'required' => ['supplier_id'],
                        ],
                        'maxItems' => self::MAX_SUPPLIERS,
                    ],
                    'all_shops' => Schema::boolean('Allow the change of the reference, barcodes, images or supplier references of a combination other shops also have.'),
                    PriceGuard::CONFIRM_ARGUMENT => PriceGuard::schema(),
                ],
                ['combination_id'],
                Capability::PRODUCTS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->updateOne($args, $ctx),
                readOnly: false
            ),
            new ToolDefinition(
                'combinations_bulk_update',
                'Combinations: edit several',
                'Set the same values on several combinations of a product on this shop: the combinations given, or those holding every attribute value '
                . 'given (all "Red" combinations), or all of them. Same fields as combination_update except the reference, barcodes, default, images and supplier references. '
                . sprintf('At most %d combinations per call. ', self::MAX_BATCH)
                . 'Always run it first with dry_run true (the default), show the user the current and new values, and wait for their go. '
                . self::LIMIT_HELP . ' The call is refused as a whole when one combination is above the limit: the dry run marks each one '
                . '(over_limit). change_revert puts the former values back.',
                [
                    'product_id' => $productId,
                    'combination_ids' => Schema::idList('These combinations.'),
                    'attribute_value_ids' => Schema::idList('The combinations holding every one of these attribute values.'),
                ] + $this->shopFieldProperties() + ['dry_run' => $dryRun, 'language' => Schema::language(), PriceGuard::CONFIRM_ARGUMENT => PriceGuard::schema()],
                ['product_id'],
                Capability::PRODUCTS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->updateSeveral($args, $ctx),
                readOnly: false
            ),
            new ToolDefinition(
                'combinations_set_shops',
                'Combinations: shops',
                'Add combinations of a product to other shops of the product, or take them out of some shops without deleting them elsewhere: the ones '
                . 'given, or all the combinations of the product on this shop. A combination added to a shop gets the values it has on this shop '
                . '(impacts, ecotax, minimal quantity...), never as the default one unless the shop had none, and a stock of 0 there unless the shop '
                . 'shares its stock with this one. A combination taken out of a shop loses its stock and its cart lines there, and PrestaShop deletes '
                . 'its specific prices on every shop (counted in specific_prices_deleted_count, the first ones listed); a combination must stay on at '
                . 'least one shop (else use '
                . 'combinations_delete). The product must already be on the shops given. Always run it first with dry_run true (the default), tell '
                . 'the user what changes and wait for their go. Cannot be undone.',
                [
                    'product_id' => $productId,
                    'combination_ids' => Schema::idList('These combinations (they must be on this shop).'),
                    'all' => Schema::boolean('Every combination of the product on this shop.'),
                    'add_shop_ids' => Schema::idList('Shops of the product to add the combinations to (see product_shops in combinations_list).'),
                    'remove_shop_ids' => Schema::idList('Shops to take the combinations out of; may include this shop.'),
                    'dry_run' => $dryRun,
                    'language' => Schema::language(),
                ],
                ['product_id'],
                Capability::PRODUCTS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->setShops($args, $ctx),
                readOnly: false,
                destructive: true
            ),
            new ToolDefinition(
                'combinations_delete',
                'Combinations: delete',
                'Delete combinations of a product: the ones given, or all of them. Their stock, specific prices and supplier references go with them, '
                . 'carts lose them and packs holding them lose them. When the default combination goes, the first one left becomes the default; '
                . 'when none is left in any shop, the product becomes a standard product. Always run it first with dry_run true (the default), tell the '
                . 'user what goes (stock, packs) and wait for their go. Cannot be undone. A combination other shops also have is deleted there too: '
                . 'refused unless all_shops is true.',
                [
                    'product_id' => $productId,
                    'combination_ids' => Schema::idList('Combinations to delete.'),
                    'all' => Schema::boolean('Delete every combination of the product on this shop.'),
                    'all_shops' => Schema::boolean('Allow the deletion of combinations other shops also have (they are deleted there too).'),
                    'dry_run' => $dryRun,
                    'language' => Schema::language(),
                ],
                ['product_id'],
                Capability::PRODUCTS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->delete($args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listCombinations(Args $args, AuthContext $ctx): array
    {
        $idLang = $this->idLang($args, $ctx);
        $product = $this->loadProduct($args->requireInt('product_id', 1), $ctx, $idLang);
        $only = $args->intList('combination_ids', self::MAX_BATCH);
        $limit = $args->limit(50, self::MAX_BATCH);
        $offset = $args->offset();
        $rows = $this->combinations->combinations($product['id_product'], $ctx->idShop, $idLang, $limit, $offset, $only);

        return [
            'product' => $this->describeProduct($product),
            'combinations' => array_map(fn (array $row): array => $this->present($row, $product), $rows),
            'total' => null === $only ? $this->combinations->countOnShop($product['id_product'], $ctx->idShop) : count($rows),
            'limit' => $limit,
            'offset' => $offset,
            'product_image_ids' => $this->combinations->productImages($product['id_product'], $ctx->idShop),
            'product_shops' => $this->scope->describe($this->combinations->productShops($product['id_product'])),
            'language' => $this->languages->isoCode($idLang, $ctx->idShop),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function generate(Args $args, AuthContext $ctx): array
    {
        $idLang = $this->idLang($args, $ctx);
        $dryRun = (bool) $args->bool('dry_run', true);
        $valueIds = (array) $args->intList('attribute_value_ids', CombinationPlanner::MAX_NEW);
        if ([] === $valueIds) {
            throw new InvalidArgumentsException('Argument "attribute_value_ids" is required: give at least one attribute value.', 'Find the values with attribute_group_get.');
        }
        $product = $this->loadProduct($args->requireInt('product_id', 1), $ctx, $idLang);
        $idProduct = $product['id_product'];
        $this->assertCanHaveCombinations($product);

        $values = $this->combinations->attributeValues($valueIds, $ctx->idShop, $idLang);
        $unknown = array_values(array_diff($valueIds, array_keys($values)));
        if ([] !== $unknown) {
            throw new InvalidArgumentsException(sprintf('No attribute value %s.', self::ids($unknown)), 'Find the values with attribute_group_get. Nothing was created.');
        }
        $offShop = array_keys(array_filter($values, static fn (array $value): bool => !$value['on_shop']));
        if ([] !== $offShop) {
            throw new InvalidArgumentsException(
                sprintf('The attribute value %s (or its group) is not on this shop.', self::ids($offShop)),
                'Use values of this shop (attribute_groups_list), or add them to this shop in the back office. Nothing was created.'
            );
        }

        $groups = CombinationPlanner::byGroup($values);
        $existing = $this->combinations->existingCombinations($idProduct);
        $plan = CombinationPlanner::plan($groups, $existing, $ctx->idShop);
        // A product typed otherwise that already has combinations (data written outside the back
        // office) gets its type fixed; its stock is then already the sum of its combinations.
        $typeChange = self::TYPE_COMBINATIONS !== $product['product_type'];
        if ($typeChange && [] !== $plan['create']) {
            // The type is global: as for the other shared fields of a product, every shop of it must be managed.
            ShopAuthority::assertManagesAll($this->combinations->productShops($idProduct), $ctx->employee, 'product');
            $stock = [] === $existing ? $this->combinations->productLevelStock($idProduct) : [];
            if ([] !== $stock) {
                throw new ConflictException(
                    sprintf('Product #%d still holds %d in stock: once it has combinations, its stock is the sum of theirs.', $idProduct, array_sum(array_column($stock, 'quantity'))),
                    'Ask the user, then set its stock to 0 with stock_set_quantity (product_id only), generate the combinations, and give them their stock with stock_set_quantity and combination_id. Nothing was created.'
                );
            }
        }
        $defaultBefore = $this->combinations->defaultCombination($idProduct, $ctx->idShop);

        $report = [
            'product' => $this->describeProduct($product),
            'product_type_after' => [] === $plan['create'] ? $product['product_type'] : self::TYPE_COMBINATIONS,
            'groups' => $this->describeGroups($groups, $values),
            'to_create_count' => count($plan['create']),
            'to_create' => array_map(fn (array $ids): array => [
                'attribute_value_ids' => $ids,
                'name' => $this->nameOf($ids, $values),
            ], $plan['create']),
            'already_there_count' => count($plan['existing']),
            'already_there_ids' => array_slice($plan['existing'], 0, self::SAMPLE),
            'dry_run' => $dryRun,
        ];
        $warning = $this->groupsWarning($idProduct, $existing, $groups);
        if (null !== $warning) {
            $report['warning'] = $warning;
        }
        if ([] !== $plan['other_shops_only']) {
            $report['on_other_shops_only_ids'] = array_slice($plan['other_shops_only'], 0, self::SAMPLE);
            $report['note'] = 'Some of these combinations exist on other shops only: they are not created again nor added to this shop. Add them to this shop with combinations_set_shops, called with the token of a shop they are on.';
        }
        if ($dryRun || [] === $plan['create']) {
            return $report + ($dryRun ? [] : ['created' => []]);
        }

        if ($typeChange) {
            $this->gateway->setProductType($idProduct, $ctx->idShop, self::TYPE_COMBINATIONS);
        }
        try {
            $created = $this->gateway->generate($idProduct, $plan['create'], [$ctx->idShop]);
        } catch (\Throwable $e) {
            $partial = $e instanceof GenerationFailed ? $e->created : [];
            if (0 === $defaultBefore && [] !== $partial) {
                // The combinations created before the error get a default, as after a full run.
                $this->gateway->setDefault($idProduct, $partial[0], $ctx->idShop, $product['id_shop_default']);
            }
            if ($typeChange && [] === $this->combinations->existingCombinations($idProduct)) {
                // Nothing was created: the product keeps its type.
                $this->gateway->setProductType($idProduct, $ctx->idShop, $product['product_type'] ?: self::TYPE_STANDARD);
            }
            throw $e;
        }
        if (0 === $defaultBefore && [] !== $created) {
            $this->gateway->setDefault($idProduct, $created[0], $ctx->idShop, $product['id_shop_default']);
        }
        $this->log(sprintf('%d combinations generated for product %d', count($created), $idProduct), $ctx, $idProduct);

        $names = array_column($report['to_create'], 'name');

        return $report + [
            'created' => array_map(static fn (int $id, int $i): array => ['combination_id' => $id, 'name' => $names[$i] ?? ''], $created, array_keys($created)),
            'default_combination_id' => $this->combinations->defaultCombination($idProduct, $ctx->idShop),
            'next' => 'Set their prices, references and stock with combination_update, combinations_bulk_update and stock_set_quantity.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function updateOne(Args $args, AuthContext $ctx): array
    {
        $idCombination = $args->requireInt('combination_id', 1);
        [$shared, $sharedNames] = $this->sharedFields($args);
        [$fields, $names] = $this->shopFields($args);
        $makeDefault = $args->bool('default');
        if (false === $makeDefault) {
            throw new InvalidArgumentsException(
                'Argument "default" only takes true: a product with combinations always has a default one.',
                'Make another combination the default one instead.'
            );
        }
        $images = $args->intList('image_ids', 100);
        if (null !== $images) {
            $images = array_values(array_unique($images));
            sort($images);
        }
        $suppliers = $this->supplierChanges($args, $ctx);
        if ([] === $shared && [] === $fields && null === $makeDefault && null === $images && [] === $suppliers) {
            throw new InvalidArgumentsException('Nothing to change: give at least one field of the combination.');
        }

        $idProduct = $this->combinations->productOf($idCombination);
        if (0 === $idProduct) {
            throw new NotFoundException(sprintf('No combination #%d.', $idCombination), self::LIST_HINT);
        }
        $product = $this->loadProduct($idProduct, $ctx, $ctx->idLang);
        $before = $this->loadCombinations($idProduct, [$idCombination], $ctx)[0];
        if ([] !== $suppliers) {
            $ofProduct = $this->combinations->productSuppliers($idProduct, $ctx->idShop);
            $unknown = array_values(array_diff(array_keys($suppliers), array_keys($ofProduct)));
            if ([] !== $unknown) {
                throw new InvalidArgumentsException(
                    sprintf('Supplier %s is not a supplier of product #%d on this shop.', self::ids($unknown), $idProduct),
                    'Use the suppliers listed by combinations_list. To add a supplier to the product, use the product page in the back office (Options > Suppliers). Nothing was changed.',
                    ['suppliers' => 'not a supplier of the product']
                );
            }
            // The default supplier's reference is also the supplier reference of the combination (global).
            $defaultReference = $suppliers[$product['id_supplier']]['reference'] ?? null;
            if (null !== $defaultReference) {
                $shared['supplier_reference'] = $defaultReference;
                $sharedNames['supplier_reference'] = 'suppliers';
            }
        }
        $imagesBefore = array_map('intval', (array) $before['image_ids']);
        sort($imagesBefore);
        $imagesChange = null !== $images && $images !== $imagesBefore;
        if (null !== $images) {
            $unknown = array_values(array_diff($images, $this->combinations->productImages($idProduct, $ctx->idShop)));
            if ([] !== $unknown) {
                throw new InvalidArgumentsException(
                    sprintf('Image %s is not an image of product #%d on this shop.', self::ids($unknown), $idProduct),
                    'Use the ids of product_image_ids in combinations_list. Nothing was changed.'
                );
            }
        }
        $others = [];
        if ([] !== $shared || $imagesChange || [] !== $suppliers) {
            $others = $this->scope->guardShared(
                'product_attribute',
                $idCombination,
                $ctx,
                (bool) $args->bool('all_shops', false),
                self::LABEL,
                'changing its reference, barcodes, images or supplier references'
            );
        }

        $this->gateway->assertValid($idCombination, $ctx->idShop, $shared + $fields, $sharedNames + $names);
        // Every supplier row too, before the first write: one the core refuses changes nothing.
        foreach ($suppliers as $idSupplier => $supplier) {
            $this->gateway->assertSupplierValid($idProduct, $idCombination, $idSupplier, $supplier['reference'], $supplier['price'], $supplier['id_currency'], 'suppliers');
        }
        $call = GuardedCall::of('combination_update', $args, $ctx);
        $breach = $this->priceBreach($product, $before, $fields, $ctx);
        $this->guard->enforce(null === $breach ? [] : [$breach], $call);
        if (true === $makeDefault) {
            // First, so that the history holds the former default before this one: an undo goes
            // in reverse order and must clear this one before it gives the former one its flag back
            // (one default per product in the tables).
            $this->gateway->setDefault($idProduct, $idCombination, $ctx->idShop, $product['id_shop_default']);
        }
        $this->gateway->update($idCombination, $ctx->idShop, $shared + $fields, $sharedNames + $names);
        if (null !== $images && $imagesChange) {
            $this->gateway->setImages($idProduct, $idCombination, $images);
        }
        foreach ($suppliers as $idSupplier => $supplier) {
            $this->gateway->setSupplier($idProduct, $idCombination, $idSupplier, $supplier['reference'], $supplier['price'], $supplier['id_currency'], 'suppliers');
        }
        $this->log(sprintf('Combination %d of product %d updated', $idCombination, $idProduct), $ctx, $idProduct);

        $result = [
            'updated' => true,
            'previous' => $this->present($before, $product),
            'combination' => $this->present($this->loadCombinations($idProduct, [$idCombination], $ctx)[0], $product),
            'other_shops' => $this->scope->describe($others),
        ] + PriceGuard::report(null === $breach ? [] : [$breach], true);
        $note = $this->ecotaxNote($fields, $ctx);

        return null === $note ? $result : $result + ['note' => $note];
    }

    /**
     * The suppliers argument of combination_update, by supplier id.
     *
     * @return array<int, array{reference: ?string, price: ?float, id_currency: ?int}>
     */
    private function supplierChanges(Args $args, AuthContext $ctx): array
    {
        $raw = $args->raw('suppliers');
        if (null === $raw) {
            return [];
        }
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > self::MAX_SUPPLIERS) {
            throw new InvalidArgumentsException(
                sprintf('Argument "suppliers" must be a list of at most %d objects.', self::MAX_SUPPLIERS),
                'Pass [{"supplier_id": 3, "reference": "PULL-S-RED"}].',
                ['suppliers' => 'invalid']
            );
        }
        $changes = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentsException('Each supplier must be an object with a supplier_id.', 'Pass [{"supplier_id": 3, "reference": "PULL-S-RED"}].', ['suppliers' => 'invalid']);
            }
            $entry = new Args($item);
            $unknown = array_diff(array_keys($item), ['supplier_id', 'reference', 'price_tax_excl', 'currency']);
            if ([] !== $unknown) {
                throw new InvalidArgumentsException(
                    sprintf('Unknown key(s) in suppliers: %s. Accepted: supplier_id, reference, price_tax_excl, currency.', implode(', ', $unknown)),
                    'Nothing was changed.',
                    ['suppliers' => 'invalid']
                );
            }
            $idSupplier = $entry->requireInt('supplier_id', 1);
            if (isset($changes[$idSupplier])) {
                throw new InvalidArgumentsException(sprintf('Supplier #%d is given twice in suppliers.', $idSupplier), 'Give each supplier once. Nothing was changed.', ['suppliers' => 'duplicate']);
            }
            $idCurrency = null;
            if ($entry->has('currency')) {
                $iso = (string) $entry->trimmedString('currency', null, 3);
                $idCurrency = $this->combinations->currencyId($iso, $ctx->idShop);
                if (0 === $idCurrency) {
                    throw new InvalidArgumentsException(
                        sprintf('No currency "%s" on this shop.', $iso),
                        'Give the ISO code of a currency of the shop (EUR, USD...). Nothing was changed.',
                        ['suppliers' => 'unknown currency']
                    );
                }
            }
            $change = [
                'reference' => $entry->has('reference') ? (string) $entry->trimmedString('reference', null, 64) : null,
                'price' => $entry->has('price_tax_excl') ? (float) $entry->float('price_tax_excl', null, 0.0, 1e9) : null,
                'id_currency' => $idCurrency,
            ];
            if (null === $change['reference'] && null === $change['price'] && null === $change['id_currency']) {
                throw new InvalidArgumentsException(
                    sprintf('Nothing to change for supplier #%d: give its reference, price_tax_excl or currency.', $idSupplier),
                    'Nothing was changed.',
                    ['suppliers' => 'empty']
                );
            }
            $changes[$idSupplier] = $change;
        }

        return $changes;
    }

    /**
     * Told when an ecotax is set on a shop where the ecotax is off.
     *
     * @param array<string, mixed> $fields Combination property => value
     */
    private function ecotaxNote(array $fields, AuthContext $ctx): ?string
    {
        if (!isset($fields['ecotax']) || $this->combinations->ecotaxEnabled($ctx->idShop)) {
            return null;
        }

        return 'The ecotax is saved but not applied: it is disabled on this shop (International > Taxes, "Use ecotax").';
    }

    /**
     * @return array<string, mixed>
     */
    private function updateSeveral(Args $args, AuthContext $ctx): array
    {
        $idLang = $this->idLang($args, $ctx);
        $dryRun = (bool) $args->bool('dry_run', true);
        [$fields, $names] = $this->shopFields($args);
        if ([] === $fields) {
            throw new InvalidArgumentsException('Nothing to change: give at least one value to set (price_impact_tax_excl, weight_impact...).');
        }
        $product = $this->loadProduct($args->requireInt('product_id', 1), $ctx, $idLang);
        $ids = $this->targets($args, $product['id_product'], $ctx);

        $rows = $this->combinations->combinations($product['id_product'], $ctx->idShop, $idLang, self::MAX_BATCH, 0, $ids);
        $changes = [];
        $breaches = [];
        foreach ($rows as $row) {
            $current = $this->present($row, $product);
            $diff = [];
            foreach ($fields as $property => $value) {
                $argument = $names[$property];
                $now = $current[$argument] ?? null;
                $new = self::presentValue($argument, $value);
                if ($now !== $new) {
                    $diff[$argument] = ['now' => $now, 'new' => $new];
                }
            }
            if ([] !== $diff) {
                $change = ['combination_id' => $row['id_product_attribute'], 'name' => $current['name'], 'changes' => $diff, 'fields' => $fields];
                $breach = $this->priceBreach($product, $row, $fields, $ctx);
                if (null !== $breach) {
                    $change['over_limit'] = $breach->toArray();
                    $breaches[] = $breach;
                }
                $changes[] = $change;
            }
        }

        if ([] !== $rows) {
            // The core rules, on the dry run too: a value it refuses is reported before the go.
            $this->gateway->assertValid($rows[0]['id_product_attribute'], $ctx->idShop, $fields, $names);
        }
        $report = [
            'product' => $this->describeProduct($product),
            'matched' => count($rows),
            'to_change' => count($changes),
            'combinations' => array_map(static fn (array $change): array => array_diff_key($change, ['fields' => true]), $changes),
            'dry_run' => $dryRun,
        ];
        // Only when something is saved: an ecotax already at that value is not written again.
        $note = [] === $changes ? null : $this->ecotaxNote($fields, $ctx);
        if (null !== $note) {
            $report['note'] = $note;
        }
        $call = GuardedCall::of('combinations_bulk_update', $args, $ctx);
        if ([] !== $breaches) {
            // The same values on every combination, validated at once: one above the limit holds back the whole call.
            $report['limit_warning'] = PriceGuard::report($breaches, $call->confirmed)['limit_warning'] ?? null;
        }
        if ($dryRun) {
            return $report + ([] !== $breaches && !$call->confirmed ? ['would_be_refused' => true] : []);
        }
        $this->guard->enforce($breaches, $call);
        foreach ($changes as $change) {
            $this->gateway->update($change['combination_id'], $ctx->idShop, $fields, $names);
        }
        $this->log(sprintf('%d combinations of product %d updated', count($changes), $product['id_product']), $ctx, $product['id_product']);

        return $report + ['updated' => count($changes)];
    }

    /**
     * @return array<string, mixed>
     */
    private function delete(Args $args, AuthContext $ctx): array
    {
        $idLang = $this->idLang($args, $ctx);
        $dryRun = (bool) $args->bool('dry_run', true);
        $allShops = (bool) $args->bool('all_shops', false);
        $product = $this->loadProduct($args->requireInt('product_id', 1), $ctx, $idLang);
        $idProduct = $product['id_product'];
        $rows = $this->loadCombinations($idProduct, $this->selection($args, $idProduct, $ctx, 'deleted'), $ctx, $idLang);

        $shopsOf = [];
        $others = [];
        foreach ($rows as $row) {
            $id = $row['id_product_attribute'];
            $shopsOf[$id] = $this->combinations->combinationShops($id);
            $others = array_merge($others, array_diff($shopsOf[$id], [$ctx->idShop]));
        }
        $others = array_values(array_unique($others));
        sort($others);
        ShopAuthority::assertManagesAll(array_merge([$ctx->idShop], $others), $ctx->employee, self::LABEL);
        if ([] !== $others && !$allShops) {
            throw new ConflictException(
                sprintf('Some of these combinations are also on %s: deleting them deletes them there too. Tell the user, then call again with all_shops true if they agree.', $this->shopNames($others)),
                'Name the shops to the user and wait for their go before calling again with all_shops true.'
            );
        }

        $existing = $this->combinations->existingCombinations($idProduct);
        $left = array_diff_key($existing, array_flip(array_column($rows, 'id_product_attribute')));
        $leftOnShop = array_filter($left, static fn (array $combination): bool => in_array($ctx->idShop, $combination['shops'], true));
        $toStandard = [] === $left && self::TYPE_COMBINATIONS === $product['product_type'];
        if ($toStandard) {
            // The type is global: as for generate, every shop of the product must be managed.
            ShopAuthority::assertManagesAll($this->combinations->productShops($idProduct), $ctx->employee, 'product');
        }
        // Shops the combinations go from, and their default combination before.
        $touched = [$ctx->idShop];
        foreach ($rows as $row) {
            $touched = array_merge($touched, $allShops ? $shopsOf[$row['id_product_attribute']] : []);
        }
        $touched = array_values(array_unique($touched));
        sort($touched);

        $report = [
            'product' => $this->describeProduct($product),
            'to_delete_count' => count($rows),
            'to_delete' => array_map(fn (array $row): array => [
                'combination_id' => $row['id_product_attribute'],
                'name' => $this->present($row, $product)['name'],
                'reference' => $row['reference'],
                'quantity' => $row['quantity'],
                'default' => $row['default'],
            ], $rows),
            'stock_lost' => array_sum(array_column($rows, 'quantity')),
            'packs_losing_them' => $this->combinations->packsHolding($idProduct, array_column($rows, 'id_product_attribute')),
            'other_shops' => $this->scope->describe($others),
            'combinations_left_on_this_shop' => count($leftOnShop),
            'product_type_after' => $toStandard ? self::TYPE_STANDARD : $product['product_type'],
            'undoable' => false,
            'dry_run' => $dryRun,
        ];
        if ($dryRun) {
            return $report + ['note' => 'Nothing was deleted. ' . DryRun::IRREVERSIBLE];
        }

        $defaultsBefore = [];
        foreach ($touched as $idShop) {
            $defaultsBefore[$idShop] = $this->combinations->defaultCombination($idProduct, $idShop);
        }
        $deleted = array_column($rows, 'id_product_attribute');
        foreach ($rows as $row) {
            $id = $row['id_product_attribute'];
            $this->gateway->delete($id, $allShops ? $shopsOf[$id] : [$ctx->idShop], $shopsOf[$id], $ctx->idShop);
        }
        foreach ($touched as $idShop) {
            $leftThere = array_keys(array_filter($left, static fn (array $combination): bool => in_array($idShop, $combination['shops'], true)));
            if (in_array($defaultsBefore[$idShop], $deleted, true) && [] !== $leftThere && 0 === $this->combinations->defaultCombination($idProduct, $idShop)) {
                // As the core CombinationDeleter: the first combination left becomes the default one.
                $this->gateway->setDefault($idProduct, (int) min($leftThere), $idShop, $product['id_shop_default']);
            }
        }
        // Also when no default changed: the cache of a shop may still point to a deleted combination.
        $this->gateway->syncDefaultCache($idProduct, $product['id_shop_default']);
        if ($toStandard && [] === $this->combinations->existingCombinations($idProduct)) {
            $this->gateway->setProductType($idProduct, $ctx->idShop, self::TYPE_STANDARD);
        }
        $this->log(sprintf('%d combinations of product %d deleted', count($rows), $idProduct), $ctx, $idProduct);

        return $report + [
            'deleted' => count($rows),
            'default_combination_id' => $this->combinations->defaultCombination($idProduct, $ctx->idShop),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function setShops(Args $args, AuthContext $ctx): array
    {
        $idLang = $this->idLang($args, $ctx);
        $dryRun = (bool) $args->bool('dry_run', true);
        $add = self::sortedIds($args->intList('add_shop_ids', 100) ?? []);
        $remove = self::sortedIds($args->intList('remove_shop_ids', 100) ?? []);
        if ([] === $add && [] === $remove) {
            throw new InvalidArgumentsException('Give add_shop_ids, remove_shop_ids or both.', 'Nothing was changed.');
        }
        $both = array_values(array_intersect($add, $remove));
        if ([] !== $both) {
            throw new InvalidArgumentsException(sprintf('Shop %s is both in add_shop_ids and remove_shop_ids.', self::ids($both)), 'Nothing was changed.');
        }
        if ([] !== $remove && !$this->gateway->canLeaveSomeShops()) {
            throw new ConflictException(
                'On this PrestaShop version (before 8.1), taking a combination out of some shops also deletes its supplier references and cart lines on every shop, and the stock of the wrong shop.',
                'Only add_shop_ids is offered here. To take a combination out of a shop, delete it with combinations_delete and generate it again where it belongs, or update PrestaShop. Nothing was changed.'
            );
        }
        if ([] !== $remove && !$this->gateway->multistoreActive()) {
            throw new ConflictException(
                'The multistore feature is off: PrestaShop then treats a combination as on no other shop, and taking it out of one shop would delete it with its attributes, supplier references and pack lines.',
                'Turn the multistore feature on first (Shop Parameters > General), or delete the combination with combinations_delete. Nothing was changed.'
            );
        }
        if (in_array($ctx->idShop, $add, true)) {
            throw new InvalidArgumentsException('add_shop_ids holds this shop: the combinations given are already on it.', 'Nothing was changed.');
        }
        $product = $this->loadProduct($args->requireInt('product_id', 1), $ctx, $idLang);
        $idProduct = $product['id_product'];
        $productShops = $this->combinations->productShops($idProduct);
        $notOnProduct = array_values(array_diff(array_merge($add, $remove), $productShops));
        if ([] !== $notOnProduct) {
            throw new InvalidArgumentsException(
                sprintf('Product #%d is not on shop %s.', $idProduct, self::ids($notOnProduct)),
                'Use the shops of product_shops in combinations_list; a product is added to a shop with catalog_add_products_to_shop. Nothing was changed.'
            );
        }
        ShopAuthority::assertManagesAll(array_values(array_unique(array_merge([$ctx->idShop], $add, $remove))), $ctx->employee, self::LABEL);
        $rows = $this->loadCombinations($idProduct, $this->selection($args, $idProduct, $ctx, 'changed'), $ctx, $idLang);

        $plan = [];
        $orphans = [];
        foreach ($rows as $row) {
            $id = $row['id_product_attribute'];
            $on = self::sortedIds(is_array($row['shop_ids']) ? $row['shop_ids'] : []);
            $toAdd = array_values(array_diff($add, $on));
            $toRemove = array_values(array_intersect($remove, $on));
            $after = self::sortedIds(array_diff(array_merge($on, $toAdd), $toRemove));
            if ([] === $after) {
                $orphans[] = $id;
            }
            $plan[$id] = ['on' => $on, 'add' => $toAdd, 'remove' => $toRemove, 'after' => $after];
        }
        if ([] !== $orphans) {
            throw new InvalidArgumentsException(
                sprintf('Combination %s would be on no shop any more.', self::ids($orphans)),
                'A combination stays on at least one shop: delete it with combinations_delete instead. Nothing was changed.'
            );
        }
        $changing = array_filter($plan, static fn (array $step): bool => [] !== $step['add'] || [] !== $step['remove']);
        $removedIds = array_keys(array_filter($changing, static fn (array $step): bool => [] !== $step['remove']));
        $this->assertAttributesOnShops($rows, $changing, $idLang);
        // Combination::delete() deletes the specific prices of every shop: the employee must manage those shops too.
        $priceShops = [] === $removedIds ? [] : $this->combinations->specificPriceShopsOf($idProduct, $removedIds);
        if (in_array(0, $priceShops, true)) {
            $this->scope->creationShops($ctx, true, self::LABEL . ' (a specific price of every shop it has)');
        } elseif ([] !== $priceShops) {
            ShopAuthority::assertManagesAll($priceShops, $ctx->employee, self::LABEL . ' (its specific prices)');
        }

        // Per shop: what is left there once the combinations go, to give it a default again.
        $existing = $this->combinations->existingCombinations($idProduct);
        $notes = [];
        $emptied = [];
        foreach ($remove as $idShop) {
            if ([] === array_filter($changing, static fn (array $step): bool => in_array($idShop, $step['remove'], true))) {
                // None of these combinations is on that shop: nothing changes there.
                continue;
            }
            $left = array_filter(
                array_keys($existing),
                static fn (int $id): bool => in_array($idShop, $existing[$id]['shops'], true) && !in_array($idShop, $changing[$id]['remove'] ?? [], true)
            );
            if ([] === $left) {
                $emptied[] = $idShop;
            }
        }
        if ([] !== $emptied) {
            $notes[] = sprintf('Product #%d keeps no combination on %s: it shows there without any, until combinations are added again.', $idProduct, $this->shopNames($emptied));
        }
        if ([] !== array_filter($changing, static fn (array $step): bool => [] !== $step['add'])) {
            $notes[] = 'On the shops added, the combinations start with a stock of 0 unless the shop shares its stock with a shop that has it: set it with stock_set_quantity, called with the token of that shop.';
        }
        $specificPrices = [] === $removedIds ? [] : $this->combinations->specificPricesOf($idProduct, $removedIds, self::SAMPLE_PRICES);
        $specificPriceCount = [] === $specificPrices ? 0 : $this->combinations->countSpecificPricesOf($idProduct, $removedIds);
        if ([] !== $specificPrices) {
            $notes[] = 'PrestaShop deletes every specific price of a combination taken out of a shop, on every shop (as the back office): re-create the ones of '
                . 'the other shops after, with specific_price_create, except those of a catalog price rule (id_specific_price_rule above 0), which the rule '
                . 'writes again. Prices attached to a cart are kept.';
        }

        $report = [
            'product' => $this->describeProduct($product),
            'combinations' => array_map(fn (array $row): array => [
                'combination_id' => $row['id_product_attribute'],
                'name' => $this->present($row, $product)['name'],
                'shop_ids_before' => $plan[$row['id_product_attribute']]['on'],
                'added_to' => $plan[$row['id_product_attribute']]['add'],
                'removed_from' => $plan[$row['id_product_attribute']]['remove'],
                'shop_ids_after' => $plan[$row['id_product_attribute']]['after'],
            ], $rows),
            'to_change_count' => count($changing),
            'shops' => $this->scope->describe(self::sortedIds(array_merge($add, $remove))),
            'specific_prices_deleted_count' => $specificPriceCount,
            'specific_prices_deleted' => $specificPrices,
            'undoable' => false,
            'dry_run' => $dryRun,
        ];
        if ([] !== $notes) {
            $report['notes'] = $notes;
        }
        if ($dryRun && [] !== $changing) {
            return $report + ['note' => 'Nothing was changed. ' . DryRun::IRREVERSIBLE];
        }
        if ($dryRun || [] === $changing) {
            return $report + ($dryRun ? [] : ['changed' => 0]);
        }

        $defaultsBefore = [];
        foreach (array_merge($add, $remove) as $idShop) {
            $defaultsBefore[$idShop] = $this->combinations->defaultCombination($idProduct, $idShop);
        }
        // What was really done, so that an error half way leaves every shop touched with a default.
        $done = [];
        try {
            foreach ($changing as $id => $step) {
                foreach ($step['add'] as $idShop) {
                    $this->gateway->copyToShop($idProduct, $id, $ctx->idShop, $idShop);
                    $done[$id]['add'][] = $idShop;
                }
            }
            foreach ($changing as $id => $step) {
                if ([] !== $step['remove']) {
                    // Its shops now: the ones it was on and the ones it was just added to.
                    $this->gateway->delete($id, $step['remove'], self::sortedIds(array_merge($step['on'], $step['add'])), $ctx->idShop);
                    $done[$id]['remove'] = $step['remove'];
                }
            }
        } catch (\Throwable $e) {
            if ([] === $done) {
                // Nothing written: McpServer handles it as for any tool.
                throw $e;
            }
            $cause = $e instanceof ToolException ? $e->getMessage() : $this->unexpected($e, $idProduct, $ctx);
            try {
                $this->settleDefaults($product, $done, $existing, $defaultsBefore);
            } catch (\Throwable $settling) {
                // The first error and what was done still go back to the caller.
                $cause .= ' Giving the shops a default combination failed too: ' . $this->unexpected($settling, $idProduct, $ctx);
            }
            $this->log(sprintf('Shops of %d combinations of product %d changed, then stopped by an error', count($done), $idProduct), $ctx, $idProduct);

            throw new ToolException(
                $cause . ' Already done before it: ' . self::describeDone($done) . '.',
                'These changes stay (they cannot be undone with change_revert). Check the combinations with combinations_list, then call again for the rest.'
            );
        }
        $this->settleDefaults($product, $done, $existing, $defaultsBefore);
        $this->log(sprintf('Shops of %d combinations of product %d changed', count($changing), $idProduct), $ctx, $idProduct);

        return $report + ['changed' => count($changing)];
    }

    /**
     * Gives a default combination back to the shops a change of shops touched, as the core does,
     * then syncs the cached defaults.
     *
     * @param array<string, mixed> $product
     * @param array<int, array{add?: list<int>, remove?: list<int>}> $done what was done, by combination
     * @param array<int, array{attribute_ids: list<int>, shops: list<int>}> $existing combinations before the change
     * @param array<int, int> $defaultsBefore default combination of each shop given, before the change
     */
    private function settleDefaults(array $product, array $done, array $existing, array $defaultsBefore): void
    {
        $idProduct = (int) $product['id_product'];
        $added = [];
        $removed = [];
        foreach ($done as $id => $step) {
            foreach ($step['add'] ?? [] as $idShop) {
                $added[$idShop][] = $id;
            }
            foreach ($step['remove'] ?? [] as $idShop) {
                $removed[$idShop][] = $id;
            }
        }
        foreach ($added as $idShop => $ids) {
            if (0 === ($defaultsBefore[$idShop] ?? 0)) {
                // As the core ProductShopUpdater: a shop that had no combination gets its first one as the default.
                $this->gateway->setDefault($idProduct, (int) min($ids), $idShop, (int) $product['id_shop_default']);
            }
        }
        foreach ($removed as $idShop => $ids) {
            $leftThere = array_keys(array_filter(
                $existing,
                static fn (array $combination, int $id): bool => in_array($idShop, $combination['shops'], true) && !in_array($id, $ids, true),
                ARRAY_FILTER_USE_BOTH
            ));
            if (in_array($defaultsBefore[$idShop] ?? 0, $ids, true) && [] !== $leftThere && 0 === $this->combinations->defaultCombination($idProduct, $idShop)) {
                // As combinations_delete: the first combination left there becomes the default one.
                $this->gateway->setDefault($idProduct, (int) min($leftThere), $idShop, (int) $product['id_shop_default']);
            }
        }
        $this->gateway->syncDefaultCache($idProduct, (int) $product['id_shop_default']);
    }

    /**
     * Logs an error that is not a ToolException (a module hooked on the combination, a TypeError, a
     * SQL error in debug mode) with its file and line, and gives the caller a message without them.
     */
    private function unexpected(\Throwable $e, int $idProduct, AuthContext $ctx): string
    {
        if ($e instanceof ToolException) {
            return $e->getMessage();
        }
        $reference = bin2hex(random_bytes(4));
        $this->logger->error(
            sprintf('combinations_set_shops on product %d stopped [ref %s]: %s', $idProduct, $reference, $e->getMessage()),
            ['id_shop' => $ctx->idShop, 'file' => $e->getFile() . ':' . $e->getLine()],
            (int) $ctx->employee->id
        );

        return sprintf('PrestaShop stopped with an unexpected error (reference %s, details in Advanced Parameters > Logs).', $reference);
    }

    /**
     * @param array<int, array{add?: list<int>, remove?: list<int>}> $done
     */
    private static function describeDone(array $done): string
    {
        $parts = [];
        foreach ($done as $id => $step) {
            if ([] !== ($step['add'] ?? [])) {
                $parts[] = sprintf('combination #%d added to shop %s', $id, self::ids($step['add']));
            }
            if ([] !== ($step['remove'] ?? [])) {
                $parts[] = sprintf('combination #%d taken out of shop %s', $id, self::ids($step['remove']));
            }
        }

        return implode(', ', $parts);
    }

    /**
     * A combination added to a shop must find its attribute values (and their groups) there: the
     * core reads them for that shop only, it would show without them and could not be picked.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<int, array{on: list<int>, add: list<int>, remove: list<int>, after: list<int>}> $changing
     */
    private function assertAttributesOnShops(array $rows, array $changing, int $idLang): void
    {
        $byShop = [];
        foreach ($rows as $row) {
            foreach ($changing[$row['id_product_attribute']]['add'] ?? [] as $idShop) {
                foreach ((array) $row['attributes'] as $attribute) {
                    $byShop[$idShop][] = (int) $attribute['id_attribute'];
                }
            }
        }
        foreach ($byShop as $idShop => $ids) {
            $ids = self::sortedIds($ids);
            $offShop = array_keys(array_filter(
                $this->combinations->attributeValues($ids, $idShop, $idLang),
                static fn (array $value): bool => !$value['on_shop']
            ));
            if ([] !== $offShop) {
                throw new InvalidArgumentsException(
                    sprintf('The attribute value %s (or its group) is not on shop #%d: the combinations would show there without it.', self::ids($offShop), $idShop),
                    'Add the attribute values to that shop in the back office (Catalog > Attributes & Features) first. Nothing was changed.'
                );
            }
        }
    }

    /**
     * Combinations a delete or a change of shops takes: given, or all of them on this shop.
     *
     * @return list<int>
     */
    private function selection(Args $args, int $idProduct, AuthContext $ctx, string $verb): array
    {
        $ids = $args->intList('combination_ids', self::MAX_BATCH);
        $all = (bool) $args->bool('all', false);
        if ((null === $ids || [] === $ids) === !$all) {
            throw new InvalidArgumentsException('Give either combination_ids or all true.', sprintf('Nothing was %s.', $verb));
        }
        if (!$all) {
            return (array) $ids;
        }
        $ids = $this->combinations->combinationIdsOnShop($idProduct, $ctx->idShop);
        if (count($ids) > self::MAX_BATCH) {
            throw new InvalidArgumentsException(
                sprintf('Product #%d has %d combinations on this shop: at most %d are taken in one call.', $idProduct, count($ids), self::MAX_BATCH),
                sprintf('Give them in several calls with combination_ids. Nothing was %s.', $verb)
            );
        }

        return $ids;
    }

    /**
     * @param array<int|string, int> $ids
     *
     * @return list<int>
     */
    private static function sortedIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    private function shopFieldProperties(): array
    {
        return [
            'price_impact_tax_excl' => Schema::number('Impact on the price, tax excluded (negative lowers it).', -1e9, 1e9),
            'ecotax_tax_excl' => Schema::number('Ecotax of the combination, tax excluded; 0 = the ecotax of the product applies.', 0, 1e9),
            'weight_impact' => Schema::number('Impact on the weight, in the shop weight unit.', -1e6, 1e6),
            'wholesale_price' => Schema::number('Cost price, tax excluded (0 = the one of the product).', 0, 1e9),
            'unit_price_impact' => Schema::number('Impact on the unit price (price per kg, per litre...), tax excluded.', -1e9, 1e9),
            'minimal_quantity' => Schema::integer('Minimum quantity per order.', 1, 1000000),
            'low_stock_threshold' => Schema::integer('Low stock level.', 0, 1000000),
            'low_stock_alert' => Schema::boolean('Send the low stock e-mail alert when the level is reached.'),
            'available_date' => Schema::string('Availability date when out of stock, YYYY-MM-DD; "" clears it.'),
        ];
    }

    /**
     * Reference and barcodes given.
     *
     * @return array{array<string, string>, array<string, string>} Combination property => value, property => argument
     */
    private function sharedFields(Args $args): array
    {
        $fields = [];
        $names = [];
        foreach (self::SHARED_FIELDS as $argument => [$property, $maxLength]) {
            if ($args->has($argument)) {
                $fields[$property] = (string) $args->trimmedString($argument, null, $maxLength);
                $names[$property] = $argument;
            }
        }

        return [$fields, $names];
    }

    /**
     * Values of the shop given.
     *
     * @return array{array<string, mixed>, array<string, string>} Combination property => value, property => argument
     */
    private function shopFields(Args $args): array
    {
        $fields = [];
        $names = [];
        foreach (self::SHOP_FIELDS as $argument => [$property, $type, $min, $max]) {
            if (!$args->has($argument)) {
                continue;
            }
            $fields[$property] = match ($type) {
                'float' => (float) $args->float($argument, null, (float) $min, (float) $max),
                'int' => (int) $args->int($argument, null, (int) $min, (int) $max),
                'bool' => (bool) $args->bool($argument),
                default => self::availableDate($args, $argument),
            };
            $names[$property] = $argument;
        }

        return [$fields, $names];
    }

    private static function availableDate(Args $args, string $argument): string
    {
        $value = trim((string) $args->string($argument, null, 10));

        return '' === $value ? '0000-00-00' : (string) $args->date($argument);
    }

    /**
     * Combinations a bulk edit takes: given, holding values, or all of them on this shop.
     *
     * @return list<int>
     */
    private function targets(Args $args, int $idProduct, AuthContext $ctx): array
    {
        $ids = $args->intList('combination_ids', self::MAX_BATCH);
        $values = $args->intList('attribute_value_ids', 20);
        if (null !== $ids && null !== $values) {
            throw new InvalidArgumentsException('Give combination_ids or attribute_value_ids, not both.');
        }
        if (null !== $ids) {
            return array_column($this->loadCombinations($idProduct, $ids, $ctx), 'id_product_attribute');
        }
        $targets = null === $values
            ? $this->combinations->combinationIdsOnShop($idProduct, $ctx->idShop)
            : $this->combinations->combinationsWithValues($idProduct, $ctx->idShop, $values);
        if ([] === $targets) {
            throw new NotFoundException(
                null === $values ? sprintf('Product #%d has no combination on this shop.', $idProduct) : sprintf('No combination of product #%d holds all of the values %s.', $idProduct, self::ids($values)),
                self::LIST_HINT
            );
        }
        if (count($targets) > self::MAX_BATCH) {
            throw new InvalidArgumentsException(
                sprintf('%d combinations match: at most %d are changed in one call.', count($targets), self::MAX_BATCH),
                'Narrow the selection with attribute_value_ids or combination_ids. Nothing was changed.'
            );
        }

        return $targets;
    }

    /**
     * The combinations, each one checked to belong to the product and to be on the shop.
     *
     * @param list<int> $ids
     *
     * @return list<array<string, mixed>>
     */
    private function loadCombinations(int $idProduct, array $ids, AuthContext $ctx, ?int $idLang = null): array
    {
        if ([] === $ids) {
            return [];
        }
        $rows = $this->combinations->combinations($idProduct, $ctx->idShop, $idLang ?? $ctx->idLang, self::MAX_BATCH, 0, $ids);
        $missing = array_values(array_diff($ids, array_column($rows, 'id_product_attribute')));
        if ([] !== $missing) {
            throw new NotFoundException(sprintf('No combination %s of product #%d on this shop.', self::ids($missing), $idProduct), self::LIST_HINT);
        }

        return $rows;
    }

    /**
     * The price of a combination (product price + impact, tax excluded, plus its ecotax when the ecotax
     * is on: the combination's, or the product's when it has none) moved by a new impact or a new
     * ecotax, measured against "Maximum price change (%)" of the shop of the call. null when neither
     * changes the price.
     *
     * @param array{id_product: int, price: float, ecotax: float} $product
     * @param array<string, mixed> $row a combination as loadCombinations() gives it
     * @param array<string, mixed> $fields Combination property => new value
     */
    private function priceBreach(array $product, array $row, array $fields, AuthContext $ctx): ?LimitBreach
    {
        if (!array_key_exists('price', $fields) && !array_key_exists('ecotax', $fields)) {
            return null;
        }
        $withEcotax = $this->combinations->ecotaxEnabled($ctx->idShop);
        $price = static function (float $impact, float $ecotax) use ($product, $withEcotax): float {
            return $product['price'] + $impact + ($withEcotax ? ($ecotax > 0 ? $ecotax : $product['ecotax']) : 0.0);
        };
        $before = $price((float) $row['price_impact'], (float) ($row['ecotax'] ?? 0.0));
        $after = $price((float) ($fields['price'] ?? $row['price_impact']), (float) ($fields['ecotax'] ?? $row['ecotax'] ?? 0.0));
        if (abs($after - $before) < 0.000001) {
            return null;
        }

        return $this->guard->priceChange(
            $ctx->idShop,
            sprintf('combination #%d of product #%d', (int) $row['id_product_attribute'], $product['id_product']),
            $before,
            $after
        );
    }

    /**
     * @return array{id_product: int, product_type: string, is_virtual: bool, cache_is_pack: bool, id_shop_default: int, id_supplier: int, price: float, ecotax: float, name: string}
     */
    private function loadProduct(int $idProduct, AuthContext $ctx, int $idLang): array
    {
        return $this->combinations->product($idProduct, $ctx->idShop, $idLang)
            ?? throw new NotFoundException(sprintf('Product #%d does not exist in this shop.', $idProduct), 'Find the product with products_search.');
    }

    /**
     * @param array{id_product: int, product_type: string, is_virtual: bool, cache_is_pack: bool} $product
     */
    private function assertCanHaveCombinations(array $product): void
    {
        $type = match (true) {
            'pack' === $product['product_type'] || $product['cache_is_pack'] || $this->combinations->isPack($product['id_product']) => 'pack',
            'virtual' === $product['product_type'] || $product['is_virtual'] => 'virtual',
            default => null,
        };
        if (null !== $type) {
            throw new InvalidArgumentsException(
                sprintf('Product #%d is a %s product: it cannot have combinations.', $product['id_product'], $type),
                'Only standard products and products with combinations take combinations. Change its type in the back office first if the user wants to. Nothing was created.'
            );
        }
    }

    /**
     * @param array{id_product: int, product_type: string, price: float, name: string} $product
     *
     * @return array<string, mixed>
     */
    private function describeProduct(array $product): array
    {
        return [
            'id_product' => $product['id_product'],
            'name' => $product['name'],
            'product_type' => '' === $product['product_type'] ? self::TYPE_STANDARD : $product['product_type'],
            'price_tax_excl' => Money::round($product['price']),
        ];
    }

    /**
     * As the back office, values of some groups only make combinations of those groups: told
     * when they differ from the groups the combinations of the product already use.
     *
     * @param array<int, array{attribute_ids: list<int>, shops: list<int>}> $existing
     * @param array<int, list<int>> $groups
     */
    private function groupsWarning(int $idProduct, array $existing, array $groups): ?string
    {
        if ([] === $existing) {
            return null;
        }
        $used = $this->combinations->combinationGroups($idProduct);
        $chosen = array_map('intval', array_keys($groups));
        sort($chosen);
        if ($used === $chosen) {
            return null;
        }

        return sprintf(
            'The combinations of this product use the attribute groups %s, these values the groups %s: the new combinations will not have '
            . 'the same attributes as the others (one value of each group given only). Add a value of each missing group if that is not intended.',
            self::ids($used),
            self::ids($chosen)
        );
    }

    /**
     * @param array<string, mixed> $row as CombinationRepository::combinations() gives it
     * @param array{price: float} $product
     *
     * @return array<string, mixed>
     */
    private function present(array $row, array $product): array
    {
        $attributes = is_array($row['attributes'] ?? null) ? $row['attributes'] : [];

        return [
            'combination_id' => $row['id_product_attribute'],
            'name' => implode(', ', array_map(static fn (array $value): string => $value['group'] . ': ' . $value['value'], $attributes)),
            'attributes' => array_map(static fn (array $value): array => [
                'attribute_group_id' => $value['id_attribute_group'],
                'group' => $value['group'],
                'attribute_value_id' => $value['id_attribute'],
                'value' => $value['value'],
            ], $attributes),
            'reference' => $row['reference'],
            'ean13' => $row['ean13'],
            'upc' => $row['upc'],
            'mpn' => $row['mpn'],
            'isbn' => $row['isbn'],
            'price_impact_tax_excl' => Money::round($row['price_impact']),
            'price_tax_excl' => Money::round($product['price'] + (float) $row['price_impact']),
            'ecotax_tax_excl' => Money::round($row['ecotax'] ?? 0.0),
            'weight_impact' => (float) $row['weight_impact'],
            'wholesale_price' => Money::round($row['wholesale_price']),
            'unit_price_impact' => Money::round($row['unit_price_impact']),
            'minimal_quantity' => $row['minimal_quantity'],
            'low_stock_threshold' => $row['low_stock_threshold'],
            'low_stock_alert' => $row['low_stock_alert'],
            'available_date' => $row['available_date'],
            'default' => $row['default'],
            'quantity' => $row['quantity'],
            'image_ids' => $row['image_ids'],
            'supplier_reference' => (string) ($row['supplier_reference'] ?? ''),
            'suppliers' => array_map(static fn (array $supplier): array => [
                'supplier_id' => $supplier['id_supplier'],
                'name' => $supplier['name'],
                'reference' => $supplier['reference'],
                'price_tax_excl' => Money::round($supplier['price_tax_excl']),
                'currency' => $supplier['currency'],
            ], is_array($row['suppliers'] ?? null) ? $row['suppliers'] : []),
            'shop_ids' => is_array($row['shop_ids'] ?? null) ? $row['shop_ids'] : [],
        ];
    }

    /**
     * A value to set, as present() shows it, to compare with the current one.
     */
    private static function presentValue(string $argument, mixed $value): mixed
    {
        return match ($argument) {
            'available_date' => '0000-00-00' === $value ? null : $value,
            'weight_impact' => (float) $value,
            'price_impact_tax_excl', 'ecotax_tax_excl', 'wholesale_price', 'unit_price_impact' => Money::round($value),
            default => $value,
        };
    }

    /**
     * @param array<int, list<int>> $groups
     * @param array<int, array{name: string, group_name: string}> $values
     *
     * @return list<array{attribute_group_id: int, group: string, values: list<string>}>
     */
    private function describeGroups(array $groups, array $values): array
    {
        $described = [];
        foreach ($groups as $idGroup => $ids) {
            $first = $values[$ids[0]] ?? ['group_name' => ''];
            $described[] = [
                'attribute_group_id' => (int) $idGroup,
                'group' => $first['group_name'],
                'values' => array_map(static fn (int $id): string => $values[$id]['name'] ?? '#' . $id, $ids),
            ];
        }

        return $described;
    }

    /**
     * @param list<int> $ids
     * @param array<int, array{name: string, group_name: string}> $values
     */
    private function nameOf(array $ids, array $values): string
    {
        return implode(', ', array_map(static fn (int $id): string => ($values[$id]['group_name'] ?? '') . ': ' . ($values[$id]['name'] ?? '#' . $id), $ids));
    }

    /**
     * @param list<int> $shopIds
     */
    private function shopNames(array $shopIds): string
    {
        return implode(', ', array_map(static fn (array $shop): string => ('' === $shop['name'] ? '#' . $shop['id_shop'] : $shop['name']) . ' (' . $shop['id_shop'] . ')', $this->scope->describe($shopIds)));
    }

    /**
     * @param list<int> $ids
     */
    private static function ids(array $ids): string
    {
        return implode(', ', array_map(static fn (int $id): string => '#' . $id, $ids));
    }

    private function idLang(Args $args, AuthContext $ctx): int
    {
        return $this->languages->resolveIdLang($args->string('language', null, 8), $ctx->idShop, $ctx->idLang);
    }

    private function log(string $message, AuthContext $ctx, int $idProduct): void
    {
        $this->logger->info($message, ['id_shop' => $ctx->idShop, 'id_employee' => (int) $ctx->employee->id, 'id_product' => $idProduct]);
    }
}
