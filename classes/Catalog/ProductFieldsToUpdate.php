<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Mintfull\MintyMcpServer\Dto\ProductChanges;

/**
 * The columns a product update writes, in the format of ObjectModel::setFieldsToUpdate():
 * property => true, or property => [id_lang => true] for a translated field.
 */
final class ProductFieldsToUpdate
{
    /**
     * @param bool $ecotaxFolded the product type switch moved the ecotax into the price
     *
     * @return array<string, true|array<int, true>>
     */
    public static function of(ProductChanges $changes, bool $ecotaxFolded): array
    {
        $fields = array_fill_keys(array_keys($changes->scalarFields), true);
        if (null !== $changes->idCategoryDefault) {
            $fields['id_category_default'] = true;
        }
        if (null !== $changes->priceTaxIncl) {
            $fields['price'] = true;
        }
        if (null !== $changes->redirect) {
            $fields += ['redirect_type' => true, 'id_type_redirected' => true];
        }
        if (null !== $changes->productType) {
            $fields += ['product_type' => true, 'is_virtual' => true, 'cache_is_pack' => true];
            if ($ecotaxFolded) {
                $fields += ['price' => true, 'ecotax' => true];
            }
        }
        foreach ($changes->langFields as $property => $values) {
            foreach (array_keys($values) as $idLang) {
                $fields[$property][(int) $idLang] = true;
            }
        }
        // ObjectModel::update() only bumps date_upd when some field is written: a change of the
        // categories, tags, accessories or quantity alone must still mark the product as updated,
        // as the back office does (feeds and ERP syncs read it). It is a shop field: the write
        // stays on the context shop.
        $fields['date_upd'] = true;

        return $fields;
    }
}
