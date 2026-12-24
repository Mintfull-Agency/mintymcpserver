<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Mintfull\MintyMcpServer\CatalogStructure\ShopContext;

/**
 * The search index of a product, on every shop it is on.
 *
 * Search::indexation(false, $id) of the core (8.1 to 9.2) first deletes the search_index rows of the
 * product, which have no id_shop, so on every shop; then it marks to index and indexes only one
 * product_shop row: that of the context shop, or of the product's default shop in the "all shops"
 * context. The other shops of the product lose it from their search. And a product added to a shop
 * copies indexed = 1 from the shop it comes from, so nothing ever indexes it there.
 *
 * Here every product_shop row of the product is marked to index, its rows are deleted (the core only
 * deletes them when the default shop shows the product in search, and adds the weights of a second
 * indexation to those left), then the core indexes them all at once in the "all shops" context.
 */
class ProductSearchIndex
{
    /**
     * Whether PrestaShop indexes a product as soon as it is saved (Shop Parameters > Search). Off, the
     * merchant indexes the missing products from that page.
     */
    public function isAutomatic(): bool
    {
        return (bool) \Configuration::get('PS_SEARCH_INDEXATION');
    }

    /**
     * Marks the product to index on these shops only: what the "add missing products" action of the
     * Search page picks up when the automatic indexation is off.
     *
     * @param list<int> $shopIds
     */
    public function markToIndex(int $idProduct, array $shopIds): void
    {
        if ([] === $shopIds) {
            return;
        }
        \Db::getInstance()->update(
            'product_shop',
            ['indexed' => 0],
            '`id_product` = ' . $idProduct . ' AND `id_shop` IN (' . implode(',', array_map('intval', $shopIds)) . ')'
        );
    }

    /**
     * Indexes the product again on every shop it is on, when the automatic indexation is on. Off, it is
     * only marked to index on all of them, as Product::update() of the core does, unless $evenIfManual
     * (an undo indexes as product_update does, always). The shop context it is called in is restored
     * afterwards: an undo from the back office goes on writing the shops it chose.
     *
     * @return bool false when nothing was indexed (automatic indexation off)
     */
    public function refresh(int $idProduct, bool $evenIfManual = false): bool
    {
        $db = \Db::getInstance();
        $db->update('product_shop', ['indexed' => 0], '`id_product` = ' . $idProduct);
        $db->update('product', ['indexed' => 0], '`id_product` = ' . $idProduct);
        if (!$evenIfManual && !$this->isAutomatic()) {
            return false;
        }
        $db->delete('search_index', '`id_product` = ' . $idProduct);
        ShopContext::run(\Shop::CONTEXT_ALL, null, static fn (): bool => (bool) \Search::indexation(false, $idProduct));

        return true;
    }

    /**
     * Deletes what the search of this shop knows of the product, once it has left the shop. The rows of the
     * other shops stay: each search_word belongs to one shop.
     */
    public function forgetOnShop(int $idProduct, int $idShop): void
    {
        \Db::getInstance()->execute(
            'DELETE si FROM `' . _DB_PREFIX_ . 'search_index` si'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'search_word` sw ON (sw.`id_word` = si.`id_word`)'
            . ' WHERE si.`id_product` = ' . $idProduct . ' AND sw.`id_shop` = ' . $idShop
        );
    }
}
