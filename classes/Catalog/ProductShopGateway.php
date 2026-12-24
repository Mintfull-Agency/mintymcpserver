<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Mintfull\MintyMcpServer\CatalogStructure\ShopContext;
use Mintfull\MintyMcpServer\Combination\CombinationGateway;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ProductLinks;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Stock\StockGateway;

/**
 * The core writes behind adding a product to a shop and taking it off a shop.
 *
 * In the back office (8.1 to 9.2), the shops of the product page go through SetProductShopsCommand:
 * ProductShopUpdater::copyToShop() for a shop added, ProductDeleter::deleteFromShops() for a shop removed.
 * The MCP endpoint is a legacy front controller, without the Symfony container of that command bus (as
 * for product_duplicate): the same steps are taken here, in the same order, with the ObjectModels and the
 * legacy helpers they end up calling. Where the core has a side effect on other shops, it is left out:
 * - adding: the categories the product has on the target shop but not on the source shop stay (the core
 *   takes them off the product, for every shop), and only the target shop gets a fallback main category;
 *   a stock line the target shop already sells from (its group shares its stock) keeps its quantity;
 * - removing: the combinations and images leave the shop by their shop rows, not through
 *   Combination::delete(), which deletes the specific prices of the combination on every shop.
 *
 * An add or a removal is recorded in the history as one change of the product's shops
 * (ProductLinks::SHOPS), undone by the opposite move: the ObjectModel writes it makes are not recorded
 * one by one (SELF_REPORTED). That includes the prices the catalog price rules write again for the
 * product on every shop: recorded as creations, an undo would delete those of the other shops.
 *
 * Both run in the context of the shop written, as on the MCP endpoint (the shop of the token), even
 * for an undo from the back office in another context: Product::delete() keeps the stock line of a group
 * that shares its stock while a shop of the context's group has the product, so from another context it
 * deletes a line other shops sell from, or keeps one no shop sells from any more.
 */
class ProductShopGateway
{
    /** Classes whose writes an add or a removal makes, recorded as one change of the product's shops. */
    public const SELF_REPORTED = ['Product', 'Combination', 'StockAvailable', 'Image', 'SpecificPrice'];

    /** Why a removal is refused (removalRefusal()), as removeFromShop() says it. */
    private const REFUSALS = [
        ProductShopPlan::SKIP_MULTISTORE_OFF => 'the multistore feature is off',
        ProductShopPlan::SKIP_DEFAULT_SHOP => 'it is its default shop',
        ProductShopPlan::SKIP_ADVANCED_STOCK => 'the advanced stock management handles its stock',
        ProductShopPlan::SKIP_LAST_SHOP => 'it is on no other shop',
    ];

    public function __construct(
        private readonly ProductShopRepository $repository,
        private readonly CombinationGateway $combinations,
        private readonly StockGateway $stock,
        private readonly ProductCarrierRepository $carriers,
        private readonly ProductSearchIndex $search,
    ) {
    }

    public static function create(ModuleLogger $logger): self
    {
        return new self(new ProductShopRepository(), new CombinationGateway(), new StockGateway($logger), new ProductCarrierRepository(), new ProductSearchIndex());
    }

    public function multistoreActive(): bool
    {
        return \Shop::isFeatureActive();
    }

    /**
     * Adds the product to $toShop with what it has on $fromShop: its shop values and texts, its main
     * category, combinations, stock, carriers and images, as ProductShopUpdater::copyToShop() does.
     *
     * @param bool $withQuantities false: the new stock lines stay at 0 (an undo of a removal, whose
     *                             stock was not kept)
     *
     * @throws ToolException when PrestaShop refuses a write; what was written before stays
     */
    public function addToShop(
        int $idProduct,
        int $fromShop,
        int $toShop,
        \Employee $employee,
        bool $withQuantities = true,
    ): void {
        $target = $this->repository->shop($toShop);
        if (null === $target) {
            throw new ToolException(sprintf('Shop #%d no longer exists.', $toShop));
        }
        $home = $target['id_category'];
        ShopContext::run(
            \Shop::CONTEXT_SHOP,
            $toShop,
            fn () => $this->copyToShop($idProduct, $fromShop, $toShop, $withQuantities ? $employee : null, $home)
        );
    }

    /**
     * Takes the product off the shop, as ProductDeleter::deleteFromShops() does: its images and
     * combinations there, then its shop row, texts and stock lines (Product::delete() for that shop only).
     *
     * @throws ConflictException when PrestaShop cannot take it off that shop
     * @throws ToolException when PrestaShop refuses a write; what was written before stays
     */
    public function removeFromShop(int $idProduct, int $idShop): void
    {
        $refusal = $this->removalRefusal($idProduct, $idShop);
        if (null !== $refusal) {
            throw new ConflictException(
                sprintf('Product #%d cannot be taken off shop #%d: %s.', $idProduct, $idShop, self::REFUSALS[$refusal]),
                'Nothing was changed for this product.'
            );
        }
        if (!in_array($idShop, $this->repository->shopsOf([$idProduct])[$idProduct] ?? [], true)) {
            return;
        }
        ShopContext::run(\Shop::CONTEXT_SHOP, $idShop, fn () => $this->deleteFromShop($idProduct, $idShop));
    }

    /**
     * Why PrestaShop cannot take the product off this shop (ProductShopPlan::SKIP_*), or null. Its last
     * shop comes after the other reasons: an undo adds the product back to its other shops first.
     */
    public function removalRefusal(int $idProduct, int $idShop): ?string
    {
        if (!$this->multistoreActive()) {
            // ObjectModel::hasMultishopEntries() answers false then: Product::delete() would delete the product.
            return ProductShopPlan::SKIP_MULTISTORE_OFF;
        }
        $shops = $this->repository->shopsOf([$idProduct])[$idProduct] ?? [];
        if (!in_array($idShop, $shops, true)) {
            return null;
        }
        if (($this->repository->defaultShops([$idProduct])[$idProduct] ?? 0) === $idShop) {
            return ProductShopPlan::SKIP_DEFAULT_SHOP;
        }
        if ([] !== $this->repository->advancedStockManaged($idShop, [$idProduct])) {
            return ProductShopPlan::SKIP_ADVANCED_STOCK;
        }
        if (count($shops) < 2) {
            return ProductShopPlan::SKIP_LAST_SHOP;
        }

        return null;
    }

    /**
     * @param \Employee|null $employee author of the quantities copied; null: none, the new stock lines stay at 0
     * @param int $home the home category of the target shop
     */
    private function copyToShop(int $idProduct, int $fromShop, int $toShop, ?\Employee $employee, int $home): void
    {
        $recording = ChangeCapture::active();
        $recording?->reportsItself(self::SELF_REPORTED);
        $recording?->productLinksWillChange($idProduct, ProductLinks::SHOPS);
        // Read before any write: copying a combination creates the stock lines it needs.
        $linesBefore = $this->stockLines($idProduct, $toShop);

        $product = $this->copyProductRow($idProduct, $fromShop, $toShop);
        $this->copyCategories($product, $fromShop, $toShop, $home);
        $combinations = $this->copyCombinations($idProduct, $fromShop, $toShop, (int) $product->id_shop_default);
        $this->copyStock($idProduct, $fromShop, $toShop, $combinations, $linesBefore, $employee);
        $this->copyCarriers($idProduct, $fromShop, $toShop);
        $this->copyImages($idProduct, $fromShop, $toShop);
        // The new row copied indexed = 1 from the source shop.
        $this->search->markToIndex($idProduct, [$toShop]);
        self::cleanCaches($idProduct);
    }

    private function deleteFromShop(int $idProduct, int $idShop): void
    {
        $recording = ChangeCapture::active();
        $recording?->reportsItself(self::SELF_REPORTED);
        $recording?->productLinksWillChange($idProduct, ProductLinks::SHOPS);

        $db = \Db::getInstance();
        $where = '`id_product` = ' . $idProduct . ' AND `id_shop` = ' . $idShop;
        if (!$db->delete('product_attribute_shop', $where) || !$db->delete('image_shop', $where)) {
            throw new ToolException(sprintf('PrestaShop could not take the combinations or images of product #%d off shop #%d (database error).', $idProduct, $idShop));
        }
        $product = new \Product($idProduct, false, null, $idShop);
        $product->id_shop_list = [$idShop];
        if (!$product->delete()) {
            throw new ToolException(
                sprintf('PrestaShop refused to take product #%d off shop #%d.', $idProduct, $idShop),
                'Its combinations and images were already taken off that shop: add the product to it again with catalog_add_products_to_shop, or check it in the back office.'
            );
        }
        // Left by the core: a product that comes back gets the carriers of its source shop anyway.
        $db->delete('product_carrier', $where);
        // Left by the core too: the prices the rules of that shop wrote for the product.
        \SpecificPriceRule::applyAllRules([$idProduct]);
        $this->search->forgetOnShop($idProduct, $idShop);
        self::cleanCaches($idProduct);
    }

    /**
     * The product loaded on the source shop, saved for the target shop only: ObjectModel::update() inserts
     * the missing product_shop row with every shop value read from the source shop, and the texts of
     * product_lang for the target shop. Only the texts are listed as fields to update: the shop columns of
     * the product table follow its default shop, and ObjectModel::getFields() would write them there too.
     */
    private function copyProductRow(int $idProduct, int $fromShop, int $toShop): \Product
    {
        $product = new \Product($idProduct, false, null, $fromShop);
        if (!\Validate::isLoadedObject($product)) {
            throw new ToolException(sprintf('Product #%d no longer exists.', $idProduct));
        }
        $languages = array_map('intval', \Language::getIDs(false));
        $fields = [];
        foreach (\Product::$definition['fields'] as $name => $definition) {
            if (!empty($definition['lang'])) {
                $fields[$name] = array_fill_keys($languages, true);
            }
        }
        $product->setFieldsToUpdate($fields);
        $product->id_shop_list = [$toShop];
        try {
            $saved = (bool) $product->update();
        } catch (\PrestaShopException $e) {
            throw new ToolException(
                sprintf('PrestaShop refused to add product #%d to shop #%d: %s', $idProduct, $toShop, $e->getMessage()),
                'Fix the product on its source shop in the back office (a value it holds is no longer valid), then try again.'
            );
        }
        if (!$saved) {
            throw new ToolException(sprintf('PrestaShop could not add product #%d to shop #%d (database error).', $idProduct, $toShop));
        }

        return $product;
    }

    /**
     * The main category on the target shop: that of the source shop when the target shop has it, else
     * the first category of the product the target shop has, else its home category, which the product
     * then joins (category_product is shared by every shop). Catalog price rules are applied again, as
     * the core does after a change of categories.
     */
    private function copyCategories(\Product $product, int $fromShop, int $toShop, int $home): void
    {
        $idProduct = (int) $product->id;
        $onTarget = $this->repository->categoriesOnShop($toShop, [$idProduct])[$idProduct] ?? [];
        $sourceMain = $this->repository->mainCategories($fromShop, [$idProduct])[$idProduct] ?? 0;
        $main = ProductShopPlan::mainCategoryOnShop($sourceMain, $onTarget, $home);
        if ([] === $onTarget) {
            ChangeCapture::active()?->productLinksWillChange($idProduct, ProductLinks::CATEGORIES);
            if (!$product->addToCategories([$main])) {
                throw new ToolException(sprintf('PrestaShop could not put product #%d in category #%d (database error).', $idProduct, $main));
            }
        }
        if ($main !== $sourceMain
            && !\Db::getInstance()->update('product_shop', ['id_category_default' => $main], '`id_product` = ' . $idProduct . ' AND `id_shop` = ' . $toShop)
        ) {
            throw new ToolException(sprintf('PrestaShop could not set the main category of product #%d on shop #%d (database error).', $idProduct, $toShop));
        }
        \SpecificPriceRule::applyAllRules([$idProduct]);
    }

    /**
     * The combinations of the source shop, each one copied with its values there (CombinationGateway::copyToShop()).
     * The shop gets the default combination of the source shop, as the core does, or the first one.
     *
     * @return list<int> the combinations of the product on the target shop now
     */
    private function copyCombinations(int $idProduct, int $fromShop, int $toShop, int $idShopDefault): array
    {
        $source = $this->combinationsOn($idProduct, $fromShop);
        if ([] === $source) {
            return [];
        }
        $already = array_keys($this->combinationsOn($idProduct, $toShop));
        foreach (array_keys($source) as $idCombination) {
            if (!in_array($idCombination, $already, true)) {
                $this->combinations->copyToShop($idProduct, $idCombination, $fromShop, $toShop);
            }
        }
        $onTarget = $this->combinationsOn($idProduct, $toShop);
        if (!in_array(true, $onTarget, true)) {
            $default = array_search(true, $source, true);
            $this->combinations->setDefault($idProduct, false === $default ? (int) min(array_keys($onTarget)) : (int) $default, $toShop, $idShopDefault);
        }

        return array_keys($onTarget);
    }

    /**
     * The stock of the source shop, on the lines the target shop did not sell from before: quantities (set
     * on each line as employee editions, with their stock movement, without moving the products of a pack),
     * locations and the out-of-stock behaviour. The total line of a product with combinations follows them.
     * A line the target shop shares with other shops of its group is left as it is.
     *
     * @param list<int> $combinations combinations of the product on the target shop
     * @param array<int, int> $linesBefore stock lines the target shop sold from before the copy
     * @param \Employee|null $employee author of the quantities copied; null: none, the lines stay at 0
     */
    private function copyStock(
        int $idProduct,
        int $fromShop,
        int $toShop,
        array $combinations,
        array $linesBefore,
        ?\Employee $employee,
    ): void {
        $source = $this->stockRows($idProduct, $fromShop);
        foreach ($source as $idCombination => $line) {
            if (isset($linesBefore[$idCombination]) || (0 !== $idCombination && !in_array($idCombination, $combinations, true))) {
                continue;
            }
            if (0 === (int) \StockAvailable::getStockAvailableIdByProductId($idProduct, $idCombination, $toShop)) {
                \StockAvailable::setQuantity($idProduct, $idCombination, 0, $toShop, false);
            }
            // The total line of a product with combinations is their sum: it moves with them.
            $isTotal = 0 === $idCombination && [] !== $combinations;
            if (null !== $employee && !$isTotal && 0 !== $line['quantity']) {
                $this->stock->setLineQuantity($idProduct, $idCombination, $line['quantity'], $toShop, $employee);
            }
            if ('' !== $line['location']) {
                \StockAvailable::setLocation($idProduct, $line['location'], $toShop, $idCombination);
            }
        }
        if (isset($source[0]) && !isset($linesBefore[0])) {
            // Every line of the product on the shop, as ProductShopUpdater sets it on its combinations too.
            \StockAvailable::setProductOutOfStock($idProduct, $source[0]['out_of_stock'], $toShop);
        }
    }

    /**
     * The carriers ticked on the source shop, those of deleted carriers left out (Product::getCarriers()).
     */
    private function copyCarriers(int $idProduct, int $fromShop, int $toShop): void
    {
        $references = $this->carriers->references($fromShop, [$idProduct])[$idProduct] ?? [];
        $db = \Db::getInstance();
        $ok = $db->delete('product_carrier', '`id_product` = ' . $idProduct . ' AND `id_shop` = ' . $toShop);
        if ($ok && [] !== $references) {
            $ok = $db->insert('product_carrier', array_map(
                static fn (int $reference): array => ['id_product' => $idProduct, 'id_carrier_reference' => $reference, 'id_shop' => $toShop],
                $references
            ));
        }
        if (!$ok) {
            throw new ToolException(sprintf('PrestaShop could not copy the carriers of product #%d to shop #%d (database error).', $idProduct, $toShop));
        }
    }

    /**
     * The images of the source shop, with its cover, those the target shop already has left as they are
     * (ProductImageRepository::associateImageToShop()). image_shop has one cover per product and shop.
     */
    private function copyImages(int $idProduct, int $fromShop, int $toShop): void
    {
        $db = \Db::getInstance();
        $read = static fn (int $idShop): array => array_column(self::rows($db->executeS(
            'SELECT `id_image`, `cover` FROM `' . _DB_PREFIX_ . 'image_shop` WHERE `id_product` = ' . $idProduct . ' AND `id_shop` = ' . $idShop . ' ORDER BY `id_image`'
        )), 'cover', 'id_image');
        $existing = $read($toShop);
        $hasCover = in_array('1', array_map('strval', $existing), true);
        foreach ($read($fromShop) as $idImage => $cover) {
            if (array_key_exists($idImage, $existing)) {
                continue;
            }
            $isCover = !$hasCover && 1 === (int) $cover;
            $hasCover = $hasCover || $isCover;
            if (!$db->insert('image_shop', ['id_product' => $idProduct, 'id_image' => (int) $idImage, 'id_shop' => $toShop, 'cover' => $isCover ? 1 : null], true)) {
                throw new ToolException(sprintf('PrestaShop could not add image #%d of product #%d to shop #%d (database error).', $idImage, $idProduct, $toShop));
            }
        }
    }

    /**
     * Combinations of the product on the shop.
     *
     * @return array<int, bool> whether each one is the default combination there, in id order
     */
    private function combinationsOn(int $idProduct, int $idShop): array
    {
        $combinations = [];
        foreach (self::rows(\Db::getInstance()->executeS(
            'SELECT `id_product_attribute`, `default_on` FROM `' . _DB_PREFIX_ . 'product_attribute_shop`'
            . ' WHERE `id_product` = ' . $idProduct . ' AND `id_shop` = ' . $idShop . ' ORDER BY `id_product_attribute`'
        )) as $row) {
            $combinations[(int) $row['id_product_attribute']] = 1 === (int) $row['default_on'];
        }

        return $combinations;
    }

    /**
     * Stock lines the shop sells the product from (its group's when the group shares its stock).
     *
     * @return array<int, int> id_stock_available by id_product_attribute
     */
    private function stockLines(int $idProduct, int $idShop): array
    {
        return array_map('intval', array_column($this->stockRows($idProduct, $idShop, true), 'id', 'id_product_attribute'));
    }

    /**
     * @return array<int, array{id: int, id_product_attribute: int, quantity: int, out_of_stock: int, location: string}> by id_product_attribute
     */
    private function stockRows(int $idProduct, int $idShop, bool $idsOnly = false): array
    {
        $lines = [];
        foreach (self::rows(\Db::getInstance()->executeS(
            'SELECT `id_stock_available`, `id_product_attribute`, `quantity`, `out_of_stock`, `location` FROM `' . _DB_PREFIX_ . 'stock_available`'
            . ' WHERE `id_product` = ' . $idProduct . \StockAvailable::addSqlShopRestriction(null, $idShop)
        )) as $row) {
            $idCombination = (int) $row['id_product_attribute'];
            $lines[$idCombination] = [
                'id' => (int) $row['id_stock_available'],
                'id_product_attribute' => $idCombination,
                'quantity' => (int) $row['quantity'],
                'out_of_stock' => (int) $row['out_of_stock'],
                'location' => $idsOnly ? '' : trim((string) $row['location']),
            ];
        }

        return $lines;
    }

    private static function cleanCaches(int $idProduct): void
    {
        \Cache::clean('objectmodel_Product_' . $idProduct . '_*');
        \Cache::clean('Product::getProductCategories_' . $idProduct);
        \Cache::clean('StockAvailable::getQuantityAvailableByProduct_' . $idProduct . '*');
    }

    /**
     * @param mixed $rows
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(mixed $rows): array
    {
        return is_array($rows) ? array_values($rows) : [];
    }
}
