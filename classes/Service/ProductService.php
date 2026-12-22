<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Service;

use Mintfull\MintyMcpServer\Catalog\OutOfStock;
use Mintfull\MintyMcpServer\Catalog\ProductCarrierPlan;
use Mintfull\MintyMcpServer\Catalog\ProductCarrierRepository;
use Mintfull\MintyMcpServer\Catalog\ProductFieldsToUpdate;
use Mintfull\MintyMcpServer\Catalog\ProductRedirect;
use Mintfull\MintyMcpServer\Catalog\ProductRemover;
use Mintfull\MintyMcpServer\Catalog\ProductTypeSwitch;
use Mintfull\MintyMcpServer\Catalog\SupplierReferences;
use Mintfull\MintyMcpServer\Catalog\TaxIncludedPrice;
use Mintfull\MintyMcpServer\Dto\ProductChanges;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ProductLinks;
use Mintfull\MintyMcpServer\Pricing\GuardedCall;
use Mintfull\MintyMcpServer\Pricing\PriceGuard;
use Mintfull\MintyMcpServer\Repository\CatalogRepository;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\Stock\StockService;
use Mintfull\MintyMcpServer\Stock\StockWriter;
use Mintfull\MintyMcpServer\Support\DryRun;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Support\Money;
use Mintfull\MintyMcpServer\Support\ObjectValidator;

/**
 * Product operations through PrestaShop's ObjectModel, so that core validation
 * and every actionObjectProduct* hook run exactly as in the back office.
 */
class ProductService
{
    private const MAX_COMBINATIONS = 100;
    private const MAX_SUPPLIER_ROWS = 500;

    public function __construct(
        private readonly CatalogRepository $catalog,
        private readonly LanguageResolver $languages,
        private readonly TaxRateResolver $taxRates,
        private readonly ProductTypeSwitch $typeSwitch,
        private readonly StockWriter $stockWriter,
        private readonly StockService $stockReader,
        private readonly PriceGuard $priceGuard,
        private readonly ProductRemover $remover,
        private readonly ProductCarrierRepository $carriers = new ProductCarrierRepository(),
    ) {
    }

    /**
     * @param array{query?: ?string, id_category?: ?int, active?: ?bool, max_quantity?: ?int, id_manufacturer?: ?int} $filters
     *
     * @return array<string, mixed>
     */
    public function search(array $filters, int $idShop, int $idLang, int $limit, int $offset, string $sort): array
    {
        $result = $this->catalog->searchProducts($filters, $idShop, $idLang, $limit, $offset, $sort);

        return [
            'total' => $result['total'],
            'limit' => $limit,
            'offset' => $offset,
            'language' => $this->languages->isoCode($idLang, $idShop),
            'products' => array_map(static fn (array $row): array => [
                'id_product' => (int) $row['id_product'],
                'name' => (string) $row['name'],
                'reference' => (string) $row['reference'],
                'ean13' => (string) $row['ean13'],
                'active' => (bool) $row['active'],
                'visibility' => (string) $row['visibility'],
                'price_tax_excl' => Money::round($row['price']),
                'quantity' => (int) $row['quantity'],
                'has_combinations' => (int) $row['cache_default_attribute'] > 0,
                'id_category_default' => (int) $row['id_category_default'],
                'category_default' => (string) $row['category_name'],
                'date_upd' => (string) $row['date_upd'],
            ], $result['rows']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $idProduct, int $idShop, int $idLang): array
    {
        $product = $this->load($idProduct, $idShop);
        $context = \Context::getContext();

        $tags = \Tag::getProductTags($idProduct);
        $tags = is_array($tags) ? $tags : [];

        $translations = [];
        foreach ($this->languages->languages($idShop) as $language) {
            $id = $language['id_lang'];
            $translations[$language['iso_code']] = [
                'name' => (string) ($product->name[$id] ?? ''),
                'description_short' => (string) ($product->description_short[$id] ?? ''),
                'description' => (string) ($product->description[$id] ?? ''),
                'link_rewrite' => (string) ($product->link_rewrite[$id] ?? ''),
                'meta_title' => (string) ($product->meta_title[$id] ?? ''),
                'meta_description' => (string) ($product->meta_description[$id] ?? ''),
                'available_now' => (string) ($product->available_now[$id] ?? ''),
                'available_later' => (string) ($product->available_later[$id] ?? ''),
                // In PrestaShop's order, which is the one themes read (e.g. a badge from the first tag).
                'tags' => array_values(array_map('strval', $tags[$id] ?? [])),
            ];
        }

        $taxRate = $this->taxRates->rateForGroup((int) $product->id_tax_rules_group, $idShop);
        $pricing = $this->pricing($product, (int) $product->id_tax_rules_group, (float) $product->ecotax, $idShop);
        $redirectType = (string) $product->redirect_type;
        $redirectTarget = (int) $product->id_type_redirected;
        $availableDate = (string) $product->available_date;
        $linkRewrite = (string) ($product->link_rewrite[$idLang] ?? '');

        $images = [];
        foreach (\Image::getImages($idLang, $idProduct, null, $idShop) as $image) {
            $images[] = [
                'id_image' => (int) $image['id_image'],
                'cover' => (bool) $image['cover'],
                'legend' => (string) ($image['legend'] ?? ''),
                'url' => $context->link->getImageLink($linkRewrite, $idProduct . '-' . (int) $image['id_image'], 'large_default'),
            ];
        }

        $hasCombinations = $product->hasCombinations();
        $combinations = $hasCombinations
            ? array_map(static fn (array $row): array => [
                'id_product_attribute' => (int) $row['id_product_attribute'],
                'attributes' => (string) $row['attributes'],
                'reference' => (string) $row['reference'],
                'ean13' => (string) $row['ean13'],
                'mpn' => (string) ($row['mpn'] ?? ''),
                'price_impact_tax_excl' => Money::round($row['price_impact']),
                'quantity' => (int) $row['quantity'],
                'default' => (bool) $row['default_on'],
            ], $this->catalog->combinations($idProduct, $idShop, $idLang, self::MAX_COMBINATIONS))
            : [];
        // Supplier references only for the combinations listed above, so that every one points at a listed combination.
        $suppliers = SupplierReferences::limited(
            $this->catalog->productSuppliers(
                $idProduct,
                $idShop,
                (int) $product->id_supplier,
                array_column($combinations, 'id_product_attribute'),
                self::MAX_SUPPLIER_ROWS + 1
            ),
            (int) $product->id_supplier,
            self::MAX_SUPPLIER_ROWS
        );
        $carriers = $this->carriers->ticked($idShop, [$idProduct])[$idProduct] ?? [];

        return [
            'id_product' => (int) $product->id,
            'reference' => (string) $product->reference,
            'ean13' => (string) $product->ean13,
            'mpn' => (string) $product->mpn,
            'upc' => (string) $product->upc,
            'isbn' => (string) $product->isbn,
            'product_type' => $product->getProductType(),
            'is_virtual' => (bool) $product->is_virtual,
            'active' => (bool) $product->active,
            'visibility' => (string) $product->visibility,
            'condition' => (string) $product->condition,
            'available_for_order' => (bool) $product->available_for_order,
            'show_price' => (bool) $product->show_price,
            'online_only' => (bool) $product->online_only,
            'price_tax_excl' => Money::round($product->price),
            // The rate of the tax rules group, as before; the two fields below are what price_tax_incl is made of:
            // price_tax_excl * (1 + tax_rate_applied / 100) + ecotax_tax_incl.
            'tax_rate' => $taxRate,
            'tax_rate_applied' => $pricing['tax_rate'],
            'ecotax_tax_incl' => Money::round($pricing['ecotax_tax_incl']),
            // As the back office shows it: the ecotax included when it is enabled, no tax when taxes are disabled.
            'price_tax_incl' => Money::round(TaxIncludedPrice::taxIncluded((float) $product->price, $pricing['tax_rate'], $pricing['ecotax_tax_incl'])),
            'ecotax_tax_excl' => Money::round($product->ecotax),
            'ecotax_enabled' => $pricing['ecotax_enabled'],
            'on_sale' => (bool) $product->on_sale,
            'unit_price_tax_excl' => Money::round($product->unit_price),
            'unity' => (string) $product->unity,
            'wholesale_price' => Money::round($product->wholesale_price),
            'id_tax_rules_group' => (int) $product->id_tax_rules_group,
            'quantity' => (int) \StockAvailable::getQuantityAvailableByProduct($idProduct, 0, $idShop),
            'out_of_stock' => OutOfStock::name((int) \StockAvailable::outOfStock($idProduct, $idShop)),
            'available_date' => self::isNullDate($availableDate) ? '' : $availableDate,
            'low_stock_threshold' => null === $product->low_stock_threshold || '' === $product->low_stock_threshold ? null : (int) $product->low_stock_threshold,
            'low_stock_alert' => (bool) $product->low_stock_alert,
            'minimal_quantity' => (int) $product->minimal_quantity,
            'weight' => (float) $product->weight,
            'width' => (float) $product->width,
            'height' => (float) $product->height,
            'depth' => (float) $product->depth,
            'id_manufacturer' => (int) $product->id_manufacturer,
            'manufacturer' => $product->id_manufacturer ? (string) \Manufacturer::getNameById((int) $product->id_manufacturer) : null,
            'id_supplier_default' => (int) $product->id_supplier,
            'suppliers' => $suppliers['suppliers'],
            'suppliers_truncated' => $suppliers['truncated'],
            'id_category_default' => (int) $product->id_category_default,
            'categories' => $this->catalog->productCategories($idProduct, $idShop, $idLang),
            'accessories' => $this->catalog->productAccessories($idProduct, $idShop, $idLang),
            // Ticked on this shop; none of them enabled (none ticked, or only disabled ones): the product accepts every carrier of the shop.
            'carriers' => $carriers,
            'all_carriers' => ProductCarrierPlan::acceptsEveryCarrier($carriers),
            'translations' => $translations,
            'images' => $images,
            'has_combinations' => $hasCombinations,
            'combinations' => $combinations,
            'url' => $context->link->getProductLink($product, null, null, null, $idLang, $idShop),
            'redirect_type' => '' === $redirectType ? ProductRedirect::DEFAULT : $redirectType,
            'redirect_target_id' => ProductRedirect::hasTarget($redirectType) ? $redirectTarget : null,
            'when_disabled' => ProductRedirect::describe($redirectType, $redirectTarget, $this->shopRedirectDefault($idShop)),
            'date_add' => (string) $product->date_add,
            'date_upd' => (string) $product->date_upd,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function create(ProductChanges $changes, int $idShop, int $idLang, \Employee $employee, bool $allShops = false): array
    {
        if (null !== $changes->quantity || null !== $changes->outOfStock) {
            // Checked before anything is created: a refused stock must not leave a product behind.
            $this->assertSharedStockAllowed($idShop, $allShops, $employee);
        }

        $names = $changes->langFields['name'] ?? [];
        $defaultIdLang = (int) \Configuration::get('PS_LANG_DEFAULT', null, null, $idShop);
        if (!isset($names[$defaultIdLang]) || '' === trim($names[$defaultIdLang])) {
            throw new InvalidArgumentsException('Argument "name" is required, at least in the shop default language.');
        }

        $product = new \Product(null, false, null, $idShop);
        $product->id_shop_default = $idShop;
        $product->active = false;
        $product->id_category_default = (int) \Configuration::get('PS_HOME_CATEGORY', null, null, $idShop);
        $product->id_tax_rules_group = (int) \Product::getIdTaxRulesGroupMostUsed();
        $product->price = 0.0;

        $conversion = $this->apply($product, $changes, $idShop, true);

        // Every active language needs a name and a friendly URL.
        $product->name = $this->fillMissingLanguages($product->name, $idShop, $defaultIdLang);
        $linkRewrite = is_array($product->link_rewrite) ? $product->link_rewrite : [];
        foreach ($this->languages->languageIds($idShop) as $id) {
            if (!isset($linkRewrite[$id]) || '' === $linkRewrite[$id]) {
                $linkRewrite[$id] = \Tools::str2url((string) $product->name[$id]);
            }
        }
        $product->link_rewrite = $linkRewrite;

        $this->validate($product);

        if (!$product->add()) {
            throw new ToolException('PrestaShop could not save the new product (database error).', 'Nothing was created. Retry in a moment; if it fails again, the administrator will find the error in Advanced Parameters > Logs.');
        }

        $categories = $changes->categoryIds ?? [];
        $categories[] = (int) $product->id_category_default;
        $product->addToCategories(array_values(array_unique($categories)));

        if (null !== $changes->outOfStock) {
            // A new product: the line Product::add() created, nothing for the history to put back.
            \StockAvailable::setProductOutOfStock((int) $product->id, $changes->outOfStock, $idShop);
        }
        $stock = null === $changes->quantity
            ? null
            : $this->setQuantity((int) $product->id, $changes->quantity, $allShops, $employee, $idShop, $idLang);

        $this->applyRelations((int) $product->id, $changes, $idShop, true);

        \Search::indexation(false, (int) $product->id);

        return $this->answer($this->get((int) $product->id, $idShop, $idLang), $changes, $conversion, $stock, $idShop);
    }

    /**
     * @return array<string, mixed>
     */
    public function update(int $idProduct, ProductChanges $changes, int $idShop, int $idLang, \Employee $employee, bool $allShops = false, ?GuardedCall $call = null): array
    {
        if ($changes->isEmpty()) {
            throw new InvalidArgumentsException('Nothing to update: pass at least one field to change.');
        }

        $product = $this->load($idProduct, $idShop);
        $this->assertManageable($idProduct, $employee);
        $ecotaxBefore = (float) $product->ecotax;
        $priceBefore = (float) $product->price;
        $conversion = $this->apply($product, $changes, $idShop, false);
        $fields = ProductFieldsToUpdate::of($changes, $ecotaxBefore !== (float) $product->ecotax);
        $this->validate($product, $fields);

        // "Maximum price change (%)": refused before anything is written (stock included); the price is
        // written for this shop only, so its limit is the one read.
        $breaches = [];
        if (abs((float) $product->price - $priceBefore) >= 0.000001) {
            $breach = $this->priceGuard->priceChange($idShop, sprintf('product #%d', $idProduct), $priceBefore, (float) $product->price);
            $breaches = null === $breach ? [] : [$breach];
        }
        if ([] !== $breaches && (null === $call || !$call->confirmed)) {
            throw PriceGuard::refusal($breaches);
        }

        if (null !== $changes->quantity) {
            if ($product->hasCombinations()) {
                throw new InvalidArgumentsException(
                    'This product has combinations: its stock is managed per combination, which this tool does not change.',
                    'Use stock_set_quantity with the combination_id. Nothing was changed.'
                );
            }
            // A dry run before anything is written: packs that take their stock from their products,
            // shared stock without all_shops and missing shop rights are refused here.
            $preview = $this->stockWriter->setQuantity($idProduct, null, $changes->quantity, null, $allShops, true, $employee, $idShop, $idLang);
            if (true === ($preview['all_shops_required'] ?? false)) {
                $this->assertSharedStockAllowed($idShop, $allShops, $employee);
            }
        }
        if (null !== $changes->outOfStock) {
            // The behaviour lives on the stock line: shared by the shops of a group that shares its stock.
            $this->assertSharedStockAllowed($idShop, $allShops, $employee);
        }
        if ([] !== $breaches && null !== $call) {
            // The override is recorded once every check has passed: a call refused later leaves no trace of it.
            $this->priceGuard->enforce($breaches, $call);
        }

        // A partial update on this shop only, as the core's product repository does: a full update
        // would copy this shop's price, status, visibility... into the product table and re-validate
        // every language. The product hooks still run.
        $product->setFieldsToUpdate($fields);
        $product->id_shop_list = [$idShop];
        if (!$product->update()) {
            throw new ToolException('PrestaShop could not save the product changes (database error).', 'The product was not changed. Retry in a moment; if it fails again, the administrator will find the error in Advanced Parameters > Logs.');
        }

        if (null !== $changes->categoryIds || null !== $changes->idCategoryDefault) {
            // Category membership is written by SQL in the core helpers: the history reads it first.
            ChangeCapture::active()?->productLinksWillChange($idProduct, ProductLinks::CATEGORIES);
        }
        if (null !== $changes->categoryIds) {
            $categories = $changes->categoryIds;
            $categories[] = (int) $product->id_category_default;
            $product->updateCategories(array_values(array_unique($categories)));
        } elseif (null !== $changes->idCategoryDefault) {
            $product->addToCategories([(int) $product->id_category_default]);
        }

        if (null !== $changes->outOfStock) {
            $this->setOutOfStock($idProduct, $changes->outOfStock, $idShop);
        }
        $stock = null === $changes->quantity
            ? null
            : $this->setQuantity($idProduct, $changes->quantity, $allShops, $employee, $idShop, $idLang);

        $this->applyRelations($idProduct, $changes, $idShop, false);

        \Search::indexation(false, $idProduct);

        return $this->answer($this->get($idProduct, $idShop, $idLang), $changes, $conversion, $stock, $idShop) + PriceGuard::report($breaches, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(int $idProduct, int $idShop, int $idLang, bool $dryRun = false): array
    {
        $product = $this->load($idProduct, $idShop);
        $name = (string) ($product->name[$idLang] ?? '');
        $reference = (string) $product->reference;

        if ($dryRun) {
            return [
                'dry_run' => true,
                'id_product' => $idProduct,
                'name' => $name,
                'reference' => $reference,
                'active' => (bool) $product->active,
                'note' => (\Shop::isFeatureActive()
                    ? 'The product would be removed from this shop, and fully deleted once no shop uses it anymore.'
                    : 'The product would be deleted with its images and combinations.')
                    . ' Nothing was deleted. ' . DryRun::IRREVERSIBLE,
            ];
        }

        if (!$this->remover->remove($product, $idShop)) {
            throw new ToolException('PrestaShop refused to delete the product.', 'A module may prevent the deletion. Disable the product instead (product_update with active=false) or delete it from the back office to see the reason.');
        }

        return [
            'deleted' => true,
            'id_product' => $idProduct,
            'name' => $name,
            'reference' => $reference,
            'note' => \Shop::isFeatureActive()
                ? 'In multistore mode the product is removed from this shop; it is fully deleted once no shop uses it anymore.'
                : 'The product and its images were deleted.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function listCategories(int $idShop, int $idLang, ?string $query, int $limit): array
    {
        return [
            'language' => $this->languages->isoCode($idLang, $idShop),
            'id_home_category' => (int) \Configuration::get('PS_HOME_CATEGORY', null, null, $idShop),
            'categories' => array_map(static fn (array $row): array => [
                'id_category' => (int) $row['id_category'],
                'name' => (string) $row['name'],
                'id_parent' => (int) $row['id_parent'],
                'depth' => (int) $row['level_depth'],
                'active' => (bool) $row['active'],
                'products_count' => (int) $row['products_count'],
            ], $this->catalog->categories($idShop, $idLang, $query, $limit)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function listTaxRulesGroups(int $idShop): array
    {
        $country = new \Country((int) \Configuration::get('PS_COUNTRY_DEFAULT', null, null, $idShop));

        return [
            'rates_for_country' => (string) $country->iso_code,
            'default_for_new_products' => (int) \Product::getIdTaxRulesGroupMostUsed(),
            'tax_rules_groups' => array_map(fn (array $row): array => [
                'id_tax_rules_group' => (int) $row['id_tax_rules_group'],
                'name' => (string) $row['name'],
                'active' => (bool) $row['active'],
                'rate' => $this->taxRates->rateForGroup((int) $row['id_tax_rules_group'], $idShop),
            ], $this->catalog->taxRulesGroups($idShop)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function listManufacturers(int $idShop, ?string $query, int $limit): array
    {
        return [
            'manufacturers' => array_map(static fn (array $row): array => [
                'id_manufacturer' => (int) $row['id_manufacturer'],
                'name' => (string) $row['name'],
                'active' => (bool) $row['active'],
            ], $this->catalog->manufacturers($idShop, $query, $limit)),
        ];
    }

    /**
     * Some product fields (reference, barcodes, weight, brand, categories...) are shared by every shop:
     * in multistore, changing them requires authority on every shop the product belongs to.
     */
    /**
     * Some product fields (reference, barcodes, weight, brand, categories...) are shared by every shop.
     */
    private function assertManageable(int $idProduct, \Employee $employee): void
    {
        ShopAuthority::assertManagesAll($this->catalog->productShopIds($idProduct), $employee, 'product');
    }

    private function load(int $idProduct, int $idShop): \Product
    {
        if (!$this->catalog->productExistsInShop($idProduct, $idShop)) {
            throw new NotFoundException(sprintf('Product #%d does not exist in this shop.', $idProduct));
        }

        $product = new \Product($idProduct, false, null, $idShop);
        if (!\Validate::isLoadedObject($product)) {
            throw new NotFoundException(sprintf('Product #%d does not exist.', $idProduct));
        }

        return $product;
    }

    /**
     * @return array<string, mixed>|null how price_tax_incl was converted, null when it was not passed
     */
    private function apply(\Product $product, ProductChanges $changes, int $idShop, bool $isCreation): ?array
    {
        if (null !== $changes->idTaxRulesGroup && 0 !== $changes->idTaxRulesGroup
            && !$this->catalog->taxRulesGroupExists($changes->idTaxRulesGroup, $idShop)
        ) {
            throw new InvalidArgumentsException(sprintf('Tax rules group #%d does not exist in this shop.', $changes->idTaxRulesGroup));
        }
        if (null !== $changes->idManufacturer && 0 !== $changes->idManufacturer
            && !$this->catalog->manufacturerExists($changes->idManufacturer, $idShop)
        ) {
            throw new InvalidArgumentsException(sprintf('Manufacturer #%d does not exist in this shop.', $changes->idManufacturer));
        }

        $categoryIds = $changes->categoryIds ?? [];
        if (null !== $changes->idCategoryDefault) {
            $categoryIds[] = $changes->idCategoryDefault;
        }
        $missing = $this->catalog->missingCategories(array_values(array_unique($categoryIds)), $idShop);
        if ([] !== $missing) {
            throw new InvalidArgumentsException(sprintf('Unknown categories in this shop: %s.', implode(', ', $missing)));
        }

        if (null !== $changes->accessoryIds) {
            if (!$isCreation && in_array((int) $product->id, $changes->accessoryIds, true)) {
                throw new InvalidArgumentsException(
                    sprintf('Product #%d cannot be its own accessory.', (int) $product->id),
                    'Remove its own id from accessory_ids. Nothing was changed.'
                );
            }
            $missing = $this->catalog->missingProducts($changes->accessoryIds, $idShop);
            if ([] !== $missing) {
                throw new InvalidArgumentsException(
                    sprintf('Unknown products in this shop for accessory_ids: %s.', implode(', ', $missing)),
                    'Find the right ids with products_search. Nothing was changed.'
                );
            }
        }

        if (null !== $changes->redirect) {
            $redirect = $changes->redirect;
            $redirect->assertTarget(
                $isCreation ? 0 : (int) $product->id,
                0 === $redirect->targetId ? null : $this->catalog->redirectTarget($redirect->isProduct(), $redirect->targetId, $idShop)
            );
        }

        // Before the scalar fields: an explicit price wins over the ecotax folded by a switch to virtual.
        if (null !== $changes->productType) {
            $this->typeSwitch->apply($product, $changes->productType, $idShop, $isCreation);
        }

        foreach ($changes->scalarFields as $property => $value) {
            $product->{$property} = $value;
        }
        if (null !== $changes->idCategoryDefault) {
            $product->id_category_default = $changes->idCategoryDefault;
        } elseif ($isCreation && null !== $changes->categoryIds && [] !== $changes->categoryIds) {
            $product->id_category_default = $changes->categoryIds[0];
        }

        foreach ($changes->langFields as $property => $values) {
            $current = is_array($product->{$property}) ? $product->{$property} : [];
            foreach ($values as $id => $value) {
                $current[$id] = $value;
            }
            $product->{$property} = $current;
        }

        if (isset($changes->scalarFields['ecotax']) && (float) $changes->scalarFields['ecotax'] > 0 && $product->is_virtual) {
            throw new InvalidArgumentsException(
                'A virtual product cannot have an ecotax: PrestaShop folds it into the price.',
                'Leave ecotax_tax_excl out (or 0) for a virtual product. Nothing was changed.',
                ['ecotax_tax_excl' => 'virtual product']
            );
        }
        if (null !== $changes->redirect) {
            // After id_category_default: the main category given in the same call is the one visitors reach.
            $idMainCategory = (int) $product->id_category_default;
            if ($changes->redirect->goesToMainCategory()) {
                $changes->redirect->assertMainCategory($idMainCategory, $this->catalog->redirectTarget(false, $idMainCategory, $idShop));
            }
            $product->redirect_type = $changes->redirect->type;
            $product->id_type_redirected = $changes->redirect->targetId;
        }
        if (null === $changes->priceTaxIncl) {
            return null;
        }

        // Last: the tax rules group and the ecotax passed in the same call are the ones that count.
        $pricing = $this->pricing($product, (int) $product->id_tax_rules_group, (float) $product->ecotax, $idShop);
        $product->price = TaxIncludedPrice::taxExcluded($changes->priceTaxIncl, $pricing['tax_rate'], $pricing['ecotax_tax_incl']);

        return [
            'price_tax_incl_given' => $changes->priceTaxIncl,
            'tax_rate' => $pricing['tax_rate'],
            'ecotax_tax_incl' => Money::round($pricing['ecotax_tax_incl']),
            'price_tax_excl_saved' => (float) $product->price,
            'price_tax_incl' => Money::round(TaxIncludedPrice::taxIncluded((float) $product->price, $pricing['tax_rate'], $pricing['ecotax_tax_incl'])),
            'rates_for_country' => $pricing['country'],
        ];
    }

    /**
     * The rates the back office uses to show a price tax included: the product's tax rules group
     * for the shop default country (none when taxes are disabled), plus the ecotax with the rate of
     * its own group when the ecotax is enabled.
     *
     * @return array{tax_rate: float, ecotax_tax_incl: float, ecotax_enabled: bool, country: string}
     */
    private function pricing(\Product $product, int $idTaxRulesGroup, float $ecotax, int $idShop): array
    {
        $taxEnabled = (bool) \Configuration::get('PS_TAX', null, null, $idShop);
        $ecotaxEnabled = (bool) \Configuration::get('PS_USE_ECOTAX', null, null, $idShop);
        $taxRate = $taxEnabled ? $this->taxRates->rateForGroup($idTaxRulesGroup, $idShop) : 0.0;
        $ecotaxRate = $taxEnabled ? $this->taxRates->rateForGroup((int) \Configuration::get('PS_ECOTAX_TAX_RULES_GROUP_ID', null, null, $idShop), $idShop) : 0.0;

        return [
            'tax_rate' => $taxRate,
            'ecotax_tax_incl' => $ecotaxEnabled && !$product->is_virtual ? TaxIncludedPrice::ecotaxTaxIncluded($ecotax, $ecotaxRate) : 0.0,
            'ecotax_enabled' => $ecotaxEnabled,
            'country' => (string) \Country::getIsoById((int) \Configuration::get('PS_COUNTRY_DEFAULT', null, null, $idShop)),
        ];
    }

    /**
     * The product as product_get shows it, with what the call needs to tell on top: the price
     * conversion, the stock change, and notes on the ecotax and on the page of a disabled product.
     *
     * @param array<string, mixed> $product product_get
     * @param array<string, mixed>|null $conversion
     * @param array<string, mixed>|null $stock
     *
     * @return array<string, mixed>
     */
    private function answer(array $product, ProductChanges $changes, ?array $conversion, ?array $stock, int $idShop): array
    {
        $notes = [];
        if (isset($changes->scalarFields['ecotax']) && !$product['ecotax_enabled']) {
            $notes[] = 'The ecotax is saved but not applied: it is disabled on this shop (International > Taxes, "Use ecotax").';
        }
        if (null !== $conversion && abs((float) $conversion['price_tax_incl'] - (float) $conversion['price_tax_incl_given']) >= 0.005) {
            $notes[] = sprintf(
                'The price tax included comes out at %s, not %s, once rounded to the cents: tell the user.',
                number_format((float) $conversion['price_tax_incl'], 2, '.', ''),
                number_format((float) $conversion['price_tax_incl_given'], 2, '.', '')
            );
        }
        $disabledNow = false === ($changes->scalarFields['active'] ?? null);
        if ($disabledNow || null !== $changes->redirect) {
            if (!$product['active']) {
                $notes[] = 'While the product is disabled, visitors of its page get: ' . $product['when_disabled'] . '.';
                if ($disabledNow && null === $changes->redirect
                    && in_array(ProductRedirect::effective((string) $product['redirect_type'], $this->shopRedirectDefault($idShop)), ProductRedirect::ERROR_TYPES, true)
                ) {
                    $notes[] = 'Its URL now answers an error: to keep what it earned in search engines, offer the user redirect_type 301-category '
                        . '(its main category) or 301-product (a replacement product).';
                }
            } else {
                $notes[] = 'The product is enabled: redirect_type only applies once it is disabled.';
                if ('none' === $product['visibility']) {
                    // The front office only redirects a disabled product (or one missing from the shop):
                    // visibility "none" hides it from listings and search, its page still answers.
                    $notes[] = 'Its visibility is "none": it is hidden from listings and search, but its page still answers normally and '
                        . 'no redirect happens. To send visitors elsewhere, disable it (active false).';
                }
            }
        }
        $note = $this->mainCategoryRedirectNote($product, $changes, $idShop);
        if (null !== $note) {
            $notes[] = $note;
        }

        return $product
            + (null === $conversion ? [] : ['price_conversion' => $conversion])
            + (null === $stock ? [] : ['stock_change' => $stock])
            + ([] === $notes ? [] : ['notes' => $notes]);
    }


    /**
     * A product that already redirects to its main category (its own redirect, or the shop's for
     * "default") and whose main category changes in a call without redirect_type: apply() only checks
     * the main category when a redirect is given, so tell when the new one cannot be reached.
     *
     * @param array<string, mixed> $product product_get
     */
    private function mainCategoryRedirectNote(array $product, ProductChanges $changes, int $idShop): ?string
    {
        if (null !== $changes->redirect || (null === $changes->idCategoryDefault && null === $changes->categoryIds)) {
            return null;
        }
        $type = ProductRedirect::effective((string) $product['redirect_type'], $this->shopRedirectDefault($idShop));
        $idCategory = (int) $product['id_category_default'];

        return ProductRedirect::mainCategoryNote(
            $type,
            (int) ($product['redirect_target_id'] ?? 0),
            $idCategory,
            in_array($type, ProductRedirect::CATEGORY_TYPES, true) ? $this->catalog->redirectTarget(false, $idCategory, $idShop) : null
        );
    }

    /**
     * The behaviour of disabled products the shop applies to "default" (Shop Parameters > Product settings).
     */
    private function shopRedirectDefault(int $idShop): string
    {
        return (string) \Configuration::get('PS_PRODUCT_REDIRECTION_DEFAULT', null, null, $idShop);
    }

    private static function isNullDate(string $date): bool
    {
        return '' === $date || str_starts_with($date, '0000-00-00');
    }

    /**
     * As the core helper writes it: on every stock line of the product for this shop (or its group
     * when the group shares its stock), by SQL. The history reads the behaviour first.
     */
    private function setOutOfStock(int $idProduct, int $outOfStock, int $idShop): void
    {
        ChangeCapture::active()?->productLinksWillChange($idProduct, ProductLinks::OUT_OF_STOCK);
        \StockAvailable::setProductOutOfStock($idProduct, $outOfStock, $idShop);
    }

    /**
     * Accessories and tags live in their own tables: written once the product is saved, as the back office does.
     */
    private function applyRelations(int $idProduct, ProductChanges $changes, int $idShop, bool $isCreation): void
    {
        $saved = $isCreation
            ? sprintf('Product #%d was created', $idProduct)
            : sprintf('Product #%d was saved', $idProduct);

        if (null !== $changes->accessoryIds
            && !$this->catalog->replaceAccessories($idProduct, $changes->accessoryIds, $idShop)
        ) {
            throw new ToolException(
                $saved . ' but PrestaShop could not save its accessories (database error).',
                'Call product_update again with the same accessory_ids; the other fields are already saved.'
            );
        }

        if (null !== $changes->tags) {
            // Tag::deleteProductTagsInLang() and Tag::addTags() write by SQL: the history reads the tags first.
            ChangeCapture::active()?->productLinksWillChange($idProduct, ProductLinks::TAGS);
        }
        foreach ($changes->tags ?? [] as $idLang => $tags) {
            \Tag::deleteProductTagsInLang($idProduct, (int) $idLang);
            if ([] !== $tags && !\Tag::addTags((int) $idLang, $idProduct, $tags)) {
                throw new ToolException(
                    $saved . ' but PrestaShop could not save its tags (database error).',
                    'Call product_update again with the same tags; the other fields are already saved.'
                );
            }
        }
    }

    /**
     * The quantity goes through the same writer as stock_set_quantity: a stock movement is saved,
     * the physical quantity follows, and pack and shared stock rules apply.
     *
     * @return array<string, mixed>
     */
    private function setQuantity(int $idProduct, int $quantity, bool $allShops, \Employee $employee, int $idShop, int $idLang): array
    {
        $result = $this->stockWriter->setQuantity($idProduct, null, $quantity, null, $allShops, false, $employee, $idShop, $idLang);

        return array_intersect_key($result, array_flip(['previous_quantity', 'delta', 'quantity', 'movement_saved', 'stock_shared_with_shops', 'note', 'warning']));
    }

    /**
     * Stock shared by a shop group is one quantity for every shop of the group: as with
     * stock_set_quantity, writing it needs all_shops and rights on each of those shops.
     */
    private function assertSharedStockAllowed(int $idShop, bool $allShops, \Employee $employee): void
    {
        $others = $this->stockReader->otherShops($idShop);
        if ([] === $others) {
            return;
        }
        if (!$allShops) {
            throw new ConflictException(
                sprintf(
                    'The stock of this shop is shared with %s: its quantity and out-of-stock behaviour set here change there too.',
                    implode(', ', array_map(static fn (array $shop): string => sprintf('%s (%d)', $shop['name'], $shop['id']), $others))
                ),
                'Tell the user which shops share this stock, then call again with all_shops true once they agree. Nothing was changed.'
            );
        }
        ShopAuthority::assertManagesAll(array_merge([$idShop], array_column($others, 'id')), $employee, 'stock');
    }

    /**
     * @param array<string, true|array<int, true>>|null $only the fields written, null for all
     */
    private function validate(\Product $product, ?array $only = null): void
    {
        ObjectValidator::assertValid($product, [
            'price' => 'price_tax_excl',
            'id_category_default' => 'id_category_default',
            'ecotax' => 'ecotax_tax_excl',
            'unit_price' => 'unit_price_tax_excl',
            'id_type_redirected' => 'redirect_target_id',
        ], null, $only);
    }

    /**
     * @param mixed $values
     *
     * @return array<int, string>
     */
    private function fillMissingLanguages(mixed $values, int $idShop, int $defaultIdLang): array
    {
        $values = is_array($values) ? $values : [];
        foreach ($this->languages->languageIds($idShop) as $id) {
            if (!isset($values[$id]) || '' === trim((string) $values[$id])) {
                $values[$id] = (string) ($values[$defaultIdLang] ?? '');
            }
        }

        return $values;
    }
}
