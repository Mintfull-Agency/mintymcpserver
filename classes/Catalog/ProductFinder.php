<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Db;
use DbQuery;
use StockAvailable;

/**
 * Products of one shop matching a ProductFilter.
 */
class ProductFinder
{
    public function __construct(private readonly ProductCarrierRepository $carriers = new ProductCarrierRepository())
    {
    }

    /**
     * @return list<int> product ids, in id order
     */
    public function ids(int $idShop, int $idLang, ProductFilter $filter): array
    {
        $query = $this->query($idShop, $idLang, $filter)->select('DISTINCT p.id_product')->orderBy('p.id_product ASC');
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($query);

        return array_map(static fn (array $row): int => (int) $row['id_product'], is_array($rows) ? array_values($rows) : []);
    }

    /**
     * Number of matching products, without loading their ids.
     */
    public function count(int $idShop, int $idLang, ProductFilter $filter): int
    {
        $query = $this->query($idShop, $idLang, $filter)->select('COUNT(DISTINCT p.id_product)');

        return (int) Db::getInstance(_PS_USE_SQL_SLAVE_)->getValue($query, false);
    }

    /**
     * One page of the matching product ids, in id order.
     *
     * @return list<int>
     */
    public function page(int $idShop, int $idLang, ProductFilter $filter, int $limit, int $offset = 0): array
    {
        $query = $this->query($idShop, $idLang, $filter)->select('DISTINCT p.id_product')->orderBy('p.id_product ASC')->limit($limit, $offset);
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($query);

        return array_map(static fn (array $row): int => (int) $row['id_product'], is_array($rows) ? array_values($rows) : []);
    }

    /**
     * Carriers are those ticked on the product for this shop; all_carriers is true when none of them is
     * enabled (none ticked, or only disabled ones): the product then accepts every carrier of the shop.
     *
     * @param list<int> $productIds
     *
     * @return list<array{id: int, name: string, reference: string, mpn: string, supplier_reference: string, brand: string, default_category: string, price_tax_excl: float, quantity: int, active: bool, carriers: list<array{id: int, name: string, active: bool, on_shop: bool}>, all_carriers: bool}>
     */
    public function describe(int $idShop, int $idLang, array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }
        $query = (new DbQuery())
            ->select('p.id_product, p.reference, p.mpn, psu.product_supplier_reference, pl.name, m.name AS brand, cl.name AS category, ps.price, ps.active, sa.quantity')
            ->from('product', 'p')
            ->innerJoin('product_shop', 'ps', 'ps.id_product = p.id_product AND ps.id_shop = ' . $idShop)
            ->leftJoin('product_lang', 'pl', 'pl.id_product = p.id_product AND pl.id_shop = ' . $idShop . ' AND pl.id_lang = ' . $idLang)
            ->leftJoin('manufacturer', 'm', 'm.id_manufacturer = p.id_manufacturer')
            // The reference the default supplier gives the product itself (not one of its combinations), when that supplier is in this shop.
            ->leftJoin('supplier_shop', 'ss', 'ss.id_supplier = p.id_supplier AND ss.id_shop = ' . $idShop)
            ->leftJoin('product_supplier', 'psu', 'psu.id_product = p.id_product AND psu.id_supplier = ss.id_supplier AND psu.id_product_attribute = 0')
            ->leftJoin('category_lang', 'cl', 'cl.id_category = ps.id_category_default AND cl.id_shop = ' . $idShop . ' AND cl.id_lang = ' . $idLang)
            ->leftJoin('stock_available', 'sa', 'sa.id_product = p.id_product AND sa.id_product_attribute = 0' . StockAvailable::addSqlShopRestriction(null, $idShop, 'sa'))
            ->where('p.id_product IN (' . implode(',', $productIds) . ')')
            ->orderBy('p.id_product ASC');
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($query);
        $carriers = $this->carriers->ticked($idShop, $productIds);

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id_product'],
            'name' => (string) $row['name'],
            'reference' => (string) $row['reference'],
            'mpn' => (string) $row['mpn'],
            'supplier_reference' => trim((string) $row['product_supplier_reference']),
            'brand' => (string) $row['brand'],
            'default_category' => (string) $row['category'],
            'price_tax_excl' => round((float) $row['price'], 2),
            'quantity' => (int) $row['quantity'],
            'active' => (bool) $row['active'],
            'carriers' => $carriers[(int) $row['id_product']] ?? [],
            'all_carriers' => ProductCarrierPlan::acceptsEveryCarrier($carriers[(int) $row['id_product']] ?? []),
        ], is_array($rows) ? array_values($rows) : []);
    }

    private function query(int $idShop, int $idLang, ProductFilter $filter): DbQuery
    {
        $query = (new DbQuery())
            ->from('product', 'p')
            ->innerJoin('product_shop', 'ps', 'ps.id_product = p.id_product AND ps.id_shop = ' . $idShop);

        if ([] !== $filter->productIds) {
            $query->where('p.id_product IN (' . implode(',', $filter->productIds) . ')');
        }
        // A reference or an EAN also finds the product of the combination that carries it.
        foreach (['reference' => $filter->references, 'ean13' => $filter->eans] as $column => $values) {
            if ([] === $values) {
                continue;
            }
            $in = '("' . implode('","', array_map(static fn (string $value): string => pSQL($value), $values)) . '")';
            $query->where('(p.`' . $column . '` IN ' . $in . ' OR EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'product_attribute` pa'
                . ' WHERE pa.id_product = p.id_product AND pa.`' . $column . '` IN ' . $in . '))');
        }
        if ([] !== $filter->manufacturerIds) {
            $query->where('p.id_manufacturer IN (' . implode(',', $filter->manufacturerIds) . ')');
        }
        if ([] !== $filter->supplierIds) {
            $query->where('EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'product_supplier` psu WHERE psu.id_product = p.id_product AND psu.id_supplier IN (' . implode(',', $filter->supplierIds) . '))');
        }
        if ([] !== $filter->categoryIds) {
            $query->where('EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'category_product` cp WHERE cp.id_product = p.id_product AND cp.id_category IN (' . implode(',', $filter->categoryIds) . '))');
        }
        if ('' !== $filter->nameContains || '' !== $filter->descriptionContains) {
            $query->innerJoin('product_lang', 'pl', 'pl.id_product = p.id_product AND pl.id_shop = ' . $idShop . ' AND pl.id_lang = ' . $idLang);
            if ('' !== $filter->nameContains) {
                $query->where('pl.name LIKE "%' . $this->like($filter->nameContains) . '%"');
            }
            if ('' !== $filter->descriptionContains) {
                $like = $this->like($filter->descriptionContains);
                $query->where('(pl.description LIKE "%' . $like . '%" OR pl.description_short LIKE "%' . $like . '%")');
            }
        }
        foreach ($filter->features as $feature) {
            $query->where('EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'feature_product` fp'
                . ' INNER JOIN `' . _DB_PREFIX_ . 'feature_lang` fl ON fl.id_feature = fp.id_feature AND fl.id_lang = ' . $idLang
                . ' INNER JOIN `' . _DB_PREFIX_ . 'feature_value_lang` fvl ON fvl.id_feature_value = fp.id_feature_value AND fvl.id_lang = ' . $idLang
                . ' WHERE fp.id_product = p.id_product AND fl.name = "' . pSQL($feature['feature']) . '" AND fvl.value = "' . pSQL($feature['value']) . '")');
        }
        if (null !== $filter->priceMin) {
            $query->where('ps.price >= ' . (float) $filter->priceMin);
        }
        if (null !== $filter->priceMax) {
            $query->where('ps.price <= ' . (float) $filter->priceMax);
        }
        if (null !== $filter->inStock) {
            $quantity = '(SELECT COALESCE(SUM(sa.quantity), 0) FROM `' . _DB_PREFIX_ . 'stock_available` sa WHERE sa.id_product = p.id_product AND sa.id_product_attribute = 0'
                . StockAvailable::addSqlShopRestriction(null, $idShop, 'sa') . ')';
            $query->where($quantity . ($filter->inStock ? ' > 0' : ' <= 0'));
        }
        if (null !== $filter->active) {
            $query->where('ps.active = ' . ($filter->active ? 1 : 0));
        }
        // Carriers ticked on the product for this shop, through their reference (an edited carrier keeps it):
        // the rows of carriers deleted since are ignored, as the core does.
        $ticked = static fn (string $live): string => 'SELECT 1 FROM `' . _DB_PREFIX_ . 'product_carrier` pc'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'carrier` live ON (live.id_reference = pc.id_carrier_reference AND live.deleted = 0' . $live . ')'
            . ' WHERE pc.id_product = p.id_product AND pc.id_shop = ' . $idShop;
        if ([] !== $filter->carrierIds) {
            $query->where('EXISTS (' . $ticked('') . ' AND pc.id_carrier_reference IN (SELECT c.id_reference FROM `' . _DB_PREFIX_ . 'carrier` c'
                . ' WHERE c.id_carrier IN (' . implode(',', $filter->carrierIds) . ')))');
        }
        if (null !== $filter->hasCarriers) {
            // As the core reads the list: its disabled carriers are left out, and a product with none left accepts every carrier.
            $query->where(($filter->hasCarriers ? '' : 'NOT ') . 'EXISTS (' . $ticked(' AND live.active = 1') . ')');
        }
        if (null !== $filter->hasImages) {
            $query->where(($filter->hasImages ? '' : 'NOT ') . 'EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'image_shop` ims WHERE ims.id_product = p.id_product AND ims.id_shop = ' . $idShop . ')');
        }

        return $query;
    }

    private function like(string $text): string
    {
        // Escaped first, so that the LIKE escapes added after are not doubled.
        return str_replace(['%', '_'], ['\\%', '\\_'], pSQL($text));
    }
}
