<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Combination;

use Mintfull\MintyMcpServer\CatalogStructure\AllShopsContext;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ProductLinks;
use Mintfull\MintyMcpServer\Support\CoreFeatures;
use Mintfull\MintyMcpServer\Support\ObjectValidator;

/**
 * Writes of combinations, through PrestaShop's Combination and Product ObjectModels so that the
 * core validation and the actionObject* hooks run (and the history sees each write). What the
 * core writes by SQL (default combination, combination images) is reported to the history first.
 *
 * Same calls on PrestaShop 8.1 to 9.2: Combination::add(), setAttributes(), setImages(),
 * delete(), Product::updateDefaultAttribute() and SpecificPriceRule::disableAnyApplication() did
 * not change between those versions.
 */
class CombinationGateway
{
    private const COMBINATION_CLASS = 'Combination';

    /**
     * Creates the combinations on the shops, as the back-office generator does: catalog price
     * rules are applied once at the end, not after each combination.
     *
     * @param list<list<int>> $combinations attribute value ids of each combination
     * @param list<int> $shops
     *
     * @return list<int> ids of the combinations created, in order
     *
     * @throws GenerationFailed when one cannot be saved (the ones before it stay, and are named)
     */
    public function generate(int $idProduct, array $combinations, array $shops): array
    {
        $created = [];
        \SpecificPriceRule::disableAnyApplication();
        try {
            foreach ($combinations as $attributeIds) {
                $combination = new \Combination();
                $combination->id_product = $idProduct;
                $combination->default_on = false;
                $combination->id_shop_list = $shops;
                if (!$combination->add()) {
                    throw new \RuntimeException('database error');
                }
                // Also runs actionAttributeCombinationSave, as the back office.
                if (!$combination->setAttributes($attributeIds)) {
                    $combination->delete();
                    throw new \RuntimeException('its attribute values could not be saved');
                }
                $created[] = (int) $combination->id;
            }
        } catch (\Throwable $e) {
            throw new GenerationFailed(
                sprintf('PrestaShop could not save combination %d of %d (%s).', count($created) + 1, count($combinations), $e->getMessage()),
                [] === $created
                    ? 'Nothing was created. Retry in a moment; if it fails again, the administrator will find the error in Advanced Parameters > Logs.'
                    : sprintf('Combinations %s were created before the error: list them with combinations_list, then retry (they are skipped).', implode(', ', $created)),
                $created
            );
        } finally {
            \SpecificPriceRule::enableAnyApplication();
            // Also after an error: the combinations created before it get the catalog price rules.
            if ([] !== $created) {
                \SpecificPriceRule::applyAllRules([$idProduct]);
            }
        }

        return $created;
    }

    /**
     * Sets the product type (global), as ProductTypeUpdater does, through the Product object so
     * that the history keeps the former type.
     */
    public function setProductType(int $idProduct, int $idShop, string $type): void
    {
        $product = new \Product($idProduct, false, null, $idShop);
        if (!\Validate::isLoadedObject($product)) {
            throw new ToolException(sprintf('Product #%d could not be loaded.', $idProduct));
        }
        $product->product_type = $type;
        $product->is_virtual = false;
        $product->cache_is_pack = false;
        $fields = ['product_type' => true, 'is_virtual' => true, 'cache_is_pack' => true];
        if ('combinations' !== $type) {
            $product->cache_default_attribute = 0;
            $fields['cache_default_attribute'] = true;
        }
        $product->setFieldsToUpdate($fields);
        $product->id_shop_list = [$idShop];
        if (!$product->update()) {
            throw new ToolException('PrestaShop could not save the product type (database error).', 'Retry in a moment; if it fails again, the administrator will find the error in Advanced Parameters > Logs.');
        }
    }

    /**
     * Partial update of one combination on one shop: global fields (reference, barcodes) and the
     * values of this shop. Validated with the core rules first.
     *
     * @param array<string, mixed> $fields Combination property => value
     * @param array<string, string> $argumentNames Combination property => tool argument, for the errors
     */
    public function update(int $idCombination, int $idShop, array $fields, array $argumentNames): void
    {
        if ([] === $fields) {
            return;
        }
        $combination = $this->filled($idCombination, $idShop, $fields, $argumentNames);
        $combination->setFieldsToUpdate(array_fill_keys(array_keys($fields), true));
        $combination->id_shop_list = [$idShop];
        if (!$combination->update()) {
            throw new ToolException(sprintf('PrestaShop could not save combination #%d (database error).', $idCombination), 'Retry in a moment; if it fails again, the administrator will find the error in Advanced Parameters > Logs.');
        }
    }

    /**
     * Checks the values with the core rules, writes nothing.
     *
     * @param array<string, mixed> $fields Combination property => value
     * @param array<string, string> $argumentNames Combination property => tool argument, for the errors
     */
    public function assertValid(int $idCombination, int $idShop, array $fields, array $argumentNames): void
    {
        if ([] !== $fields) {
            $this->filled($idCombination, $idShop, $fields, $argumentNames);
        }
    }

    /**
     * Makes this combination the default one of the product on the shop, as the core
     * DefaultCombinationUpdater does: the shop table always, the common table only for the
     * default shop of the product. Written by SQL: both combinations are reported to the history first.
     */
    public function setDefault(int $idProduct, int $idCombination, int $idShop, int $idShopDefault): void
    {
        $db = \Db::getInstance();
        $current = (int) $db->getValue(
            'SELECT `id_product_attribute` FROM `' . _DB_PREFIX_ . 'product_attribute_shop`'
            . ' WHERE `id_product` = ' . $idProduct . ' AND `id_shop` = ' . $idShop . ' AND `default_on` = 1',
            false
        );
        if ($current === $idCombination) {
            return;
        }
        $recording = ChangeCapture::active();
        if ($current > 0) {
            $recording?->objectIdWillChange(self::COMBINATION_CLASS, $current);
        }
        $recording?->objectIdWillChange(self::COMBINATION_CLASS, $idCombination);

        $ok = $db->update('product_attribute_shop', ['default_on' => null], '`id_product` = ' . $idProduct . ' AND `id_shop` = ' . $idShop, 0, true)
            && $db->update('product_attribute_shop', ['default_on' => 1], '`id_product_attribute` = ' . $idCombination . ' AND `id_shop` = ' . $idShop);
        if ($ok && $idShopDefault === $idShop) {
            $ok = $db->update('product_attribute', ['default_on' => null], '`id_product` = ' . $idProduct, 0, true)
                && $db->update('product_attribute', ['default_on' => 1], '`id_product_attribute` = ' . $idCombination);
        }
        if (!$ok) {
            throw new ToolException(sprintf('PrestaShop could not make combination #%d the default one (database error).', $idCombination));
        }
        \Product::updateDefaultAttribute($idProduct);
        // The core writes the default of the context shop into the cache of other shops too.
        $this->syncDefaultCache($idProduct, $idShopDefault);
        \Cache::clean('objectmodel_Combination_*');
        \Hook::exec('actionUpdateDefaultCombinationAfter', ['id_product' => $idProduct, 'id_product_attribute' => $idCombination, 'id_shop' => $idShop]);
    }

    /**
     * Puts the cached default combination of the product (product_shop on each of its shops, and
     * product for its default shop) on the default combination of that shop, 0 when it has none:
     * Product::updateDefaultAttribute() writes the default of the context shop only, sometimes into
     * other shops too, so their cache could point to a combination they do not have, or a deleted one.
     */
    public function syncDefaultCache(int $idProduct, int $idShopDefault): void
    {
        $db = \Db::getInstance();
        $rows = $db->executeS('SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'product_shop` WHERE `id_product` = ' . $idProduct);
        $shops = array_map(static fn (array $row): int => (int) $row['id_shop'], is_array($rows) ? array_values($rows) : []);
        ChangeCapture::active()?->objectIdWillChange('Product', $idProduct);
        $defaults = [];
        foreach (array_values(array_unique(array_merge($shops, [$idShopDefault]))) as $idShop) {
            $defaults[$idShop] = (int) $db->getValue(
                'SELECT `id_product_attribute` FROM `' . _DB_PREFIX_ . 'product_attribute_shop`'
                . ' WHERE `id_product` = ' . $idProduct . ' AND `id_shop` = ' . (int) $idShop . ' AND `default_on` = 1',
                false
            );
        }
        $ok = true;
        foreach ($shops as $idShop) {
            $ok = $db->update('product_shop', ['cache_default_attribute' => $defaults[$idShop]], '`id_product` = ' . $idProduct . ' AND `id_shop` = ' . (int) $idShop) && $ok;
        }
        // The common table follows the default shop; else the first shop given that still has one.
        $global = $defaults[$idShopDefault] ?: (int) (array_values(array_filter(array_map(static fn (int $id): int => $defaults[$id], $shops)))[0] ?? 0);
        $ok = $db->update('product', ['cache_default_attribute' => $global], '`id_product` = ' . $idProduct) && $ok;
        if (!$ok) {
            throw new ToolException('PrestaShop could not refresh the default combination of the product (database error).', 'The combinations were deleted. Open the product in the back office and save its default combination.');
        }
        \Cache::clean('objectmodel_Product_' . $idProduct . '_*');
    }

    /**
     * Replaces the images of a combination (product_attribute_image, global). Written by SQL:
     * reported to the history first as a product link.
     *
     * @param list<int> $idImages
     */
    public function setImages(int $idProduct, int $idCombination, array $idImages): void
    {
        ChangeCapture::active()?->productLinksWillChange($idProduct, ProductLinks::COMBINATION_IMAGES);
        $combination = new \Combination($idCombination);
        if (!\Validate::isLoadedObject($combination) || !$combination->setImages($idImages)) {
            throw new ToolException(sprintf('PrestaShop could not save the images of combination #%d.', $idCombination));
        }
    }

    /**
     * Deletes a combination from these shops; from every shop when they are all of its shops
     * (in the "all shops" context, as the back office, so that its rows, images and supplier
     * references go too).
     *
     * @param list<int> $shops
     * @param list<int> $allShops every shop the combination is on
     */
    public function delete(int $idCombination, array $shops, array $allShops, int $idShop): void
    {
        $combination = $this->load($idCombination, $idShop);
        $combination->id_shop_list = $shops;
        $deleted = [] === array_diff($allShops, $shops)
            ? (bool) AllShopsContext::run($idShop, static fn (): bool => (bool) $combination->delete())
            : (bool) $combination->delete();
        if (!$deleted) {
            throw new ToolException(sprintf('PrestaShop refused to delete combination #%d.', $idCombination), 'A module may prevent the deletion: try it in the back office to see the reason.');
        }
    }

    /**
     * Adds the combination to another shop of its product with the values it has on the source
     * shop, as the core CombinationRepository::copyToShop() does when a product joins a shop: an
     * update for the target shop inserts its product_attribute_shop row. It never comes as the
     * default one (the tool picks one when the shop has none). A stock line at 0 is created when
     * the shop (or its group) has none, with the out-of-stock behaviour of the product there.
     */
    public function copyToShop(int $idProduct, int $idCombination, int $fromShop, int $toShop): void
    {
        $combination = $this->load($idCombination, $fromShop);
        // NULL, not 0: product_attribute_shop has a unique key on (id_product, id_shop, default_on).
        $combination->default_on = null;
        // Two core facts this relies on (checked on 8.1 to 9.2):
        // - ObjectModel::update() inserts the missing _shop row of a shop of id_shop_list with every
        //   shop value of the object (here those read from the source shop, and default_on NULL, as
        //   Combination::update() sets it), whatever the fields to update. Before 8.1 (1.7.8 build) it
        //   does so in shop context only, not for a forced id_shop_list: it works because
        //   McpServerFactory runs every call in the shop context of the token.
        // - ObjectModel::getFields() also writes the shop fields to update to the main table ("for retro
        //   compatibility"), and product_attribute has its own default_on: listing it here would clear
        //   the default flag of the product there. Only id_product, which does not change, so the
        //   UPDATE of the main table is never empty and changes nothing.
        $combination->setFieldsToUpdate(['id_product' => true]);
        $combination->id_shop_list = [$toShop];
        if (!$combination->update(true)) {
            throw new ToolException(sprintf('PrestaShop could not add combination #%d to shop #%d (database error).', $idCombination, $toShop), 'Retry in a moment; if it fails again, the administrator will find the error in Advanced Parameters > Logs.');
        }
        if (0 === (int) \StockAvailable::getStockAvailableIdByProductId($idProduct, $idCombination, $toShop)) {
            \StockAvailable::setQuantity($idProduct, $idCombination, 0, $toShop, false);
        }
        \Cache::clean('objectmodel_Combination_' . $idCombination . '_*');
    }

    /**
     * Whether a combination can be taken out of some of its shops only, leaving its other shops as
     * they are (see CoreFeatures::combinationLeavesShopsAlone()).
     */
    public function canLeaveSomeShops(): bool
    {
        return CoreFeatures::combinationLeavesShopsAlone();
    }

    /**
     * Whether the multistore feature is on. Off, PrestaShop treats a combination as on no other shop
     * (ObjectModel::hasMultishopEntries() answers false before counting its _shop rows): taking it out
     * of one shop would delete it with its attributes, supplier references and pack lines.
     */
    public function multistoreActive(): bool
    {
        return (bool) \Shop::isFeatureActive();
    }

    /**
     * Checks the values setSupplier() would write with the core rules, writes nothing.
     */
    public function assertSupplierValid(int $idProduct, int $idCombination, int $idSupplier, ?string $reference, ?float $price, ?int $idCurrency, string $argument): void
    {
        $this->supplierRow($idProduct, $idCombination, $idSupplier, $reference, $price, $idCurrency, $argument);
    }

    /**
     * Sets what a supplier gives one combination (product_supplier, global): its reference, price
     * and currency, only the values given. Creates the row when the combination has none yet for
     * this supplier of the product, as the core updateMissingProductSuppliers() would. Through the
     * ProductSupplier ObjectModel, so the core validation runs and the history sees the write.
     */
    public function setSupplier(int $idProduct, int $idCombination, int $idSupplier, ?string $reference, ?float $price, ?int $idCurrency, string $argument): void
    {
        $productSupplier = $this->supplierRow($idProduct, $idCombination, $idSupplier, $reference, $price, $idCurrency, $argument);
        $saved = $productSupplier->id ? $productSupplier->update() : $productSupplier->add();
        if (!$saved) {
            throw new ToolException(sprintf('PrestaShop could not save the supplier #%d of combination #%d (database error).', $idSupplier, $idCombination), 'Retry in a moment; if it fails again, the administrator will find the error in Advanced Parameters > Logs.');
        }
    }

    /**
     * The product_supplier row of the combination with the new values, validated; a new one when it has none.
     */
    private function supplierRow(int $idProduct, int $idCombination, int $idSupplier, ?string $reference, ?float $price, ?int $idCurrency, string $argument): \ProductSupplier
    {
        $id = (int) \ProductSupplier::getIdByProductAndSupplier($idProduct, $idCombination, $idSupplier);
        $productSupplier = new \ProductSupplier($id > 0 ? $id : null);
        if (0 === $id) {
            $productSupplier->id_product = $idProduct;
            $productSupplier->id_product_attribute = $idCombination;
            $productSupplier->id_supplier = $idSupplier;
            $productSupplier->product_supplier_reference = '';
            $productSupplier->product_supplier_price_te = 0.0;
            $productSupplier->id_currency = (int) \Configuration::get('PS_CURRENCY_DEFAULT');
        }
        $fields = [];
        if (null !== $reference) {
            $productSupplier->product_supplier_reference = $reference;
            $fields['product_supplier_reference'] = $argument . '.reference';
        }
        if (null !== $price) {
            $productSupplier->product_supplier_price_te = $price;
            $fields['product_supplier_price_te'] = $argument . '.price_tax_excl';
        }
        if (null !== $idCurrency) {
            $productSupplier->id_currency = $idCurrency;
            $fields['id_currency'] = $argument . '.currency';
        }
        ObjectValidator::assertValid($productSupplier, $fields, 'Nothing was changed on this combination.', array_fill_keys(array_keys($fields), true));

        return $productSupplier;
    }

    /**
     * The combination with the new values, validated.
     *
     * @param array<string, mixed> $fields
     * @param array<string, string> $argumentNames
     */
    private function filled(int $idCombination, int $idShop, array $fields, array $argumentNames): \Combination
    {
        $combination = $this->load($idCombination, $idShop);
        foreach ($fields as $property => $value) {
            $combination->{$property} = $value;
        }
        ObjectValidator::assertValid($combination, $argumentNames, 'Nothing was changed on this combination.', array_fill_keys(array_keys($fields), true));

        return $combination;
    }

    private function load(int $idCombination, int $idShop): \Combination
    {
        // The object cache may hold a state read before a write of the same call.
        \Cache::clean('objectmodel_Combination_' . $idCombination . '_*');
        $combination = new \Combination($idCombination, null, $idShop);
        if (!\Validate::isLoadedObject($combination)) {
            throw new ToolException(sprintf('Combination #%d could not be loaded.', $idCombination));
        }

        return $combination;
    }
}
