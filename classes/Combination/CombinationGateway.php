<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Combination;

use Mintfull\MintyMcpServer\CatalogStructure\AllShopsContext;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ProductLinks;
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
     * @throws ToolException when one cannot be saved (the ones before it stay, and are named)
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
            throw new ToolException(
                sprintf('PrestaShop could not save combination %d of %d (%s).', count($created) + 1, count($combinations), $e->getMessage()),
                [] === $created
                    ? 'Nothing was created. Retry in a moment; if it fails again, the administrator will find the error in Advanced Parameters > Logs.'
                    : sprintf('Combinations %s were created before the error: list them with combinations_list, then retry (they are skipped).', implode(', ', $created))
            );
        } finally {
            \SpecificPriceRule::enableAnyApplication();
        }
        \SpecificPriceRule::applyAllRules([$idProduct]);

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
        \Cache::clean('objectmodel_Combination_*');
        \Hook::exec('actionUpdateDefaultCombinationAfter', ['id_product' => $idProduct, 'id_product_attribute' => $idCombination, 'id_shop' => $idShop]);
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
