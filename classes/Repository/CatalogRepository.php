<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Repository;

use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ProductLinks;

/**
 * Read queries on products, categories, tax rules and manufacturers, always scoped to one shop.
 */
class CatalogRepository
{
    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * @param array{query?: ?string, id_category?: ?int, active?: ?bool, max_quantity?: ?int, id_manufacturer?: ?int} $filters
     *
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    public function searchProducts(array $filters, int $idShop, int $idLang, int $limit, int $offset, string $sort): array
    {
        $from = ' FROM `' . _DB_PREFIX_ . 'product` p'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON (ps.`id_product` = p.`id_product` AND ps.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON (pl.`id_product` = p.`id_product` AND pl.`id_lang` = ' . (int) $idLang . ' AND pl.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'category_lang` cl ON (cl.`id_category` = ps.`id_category_default` AND cl.`id_lang` = ' . (int) $idLang . ' AND cl.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'stock_available` sa ON (sa.`id_product` = p.`id_product` AND sa.`id_product_attribute` = 0'
            . \StockAvailable::addSqlShopRestriction(null, $idShop, 'sa') . ')';

        $where = ' WHERE 1';
        $query = isset($filters['query']) ? trim((string) $filters['query']) : '';
        if ('' !== $query) {
            $like = '\'%' . pSQL(addcslashes($query, '%_\\')) . '%\'';
            $exact = '\'' . pSQL($query) . '\'';
            $where .= ' AND (pl.`name` LIKE ' . $like . ' OR p.`reference` LIKE ' . $like
                . ' OR p.`ean13` = ' . $exact . ' OR p.`mpn` = ' . $exact . ' OR p.`upc` = ' . $exact
                . (ctype_digit($query) ? ' OR p.`id_product` = ' . (int) $query : '') . ')';
        }
        if (!empty($filters['id_category'])) {
            $where .= ' AND EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'category_product` cp'
                . ' WHERE cp.`id_product` = p.`id_product` AND cp.`id_category` = ' . (int) $filters['id_category'] . ')';
        }
        if (isset($filters['active'])) {
            $where .= ' AND ps.`active` = ' . ($filters['active'] ? 1 : 0);
        }
        if (isset($filters['max_quantity'])) {
            $where .= ' AND COALESCE(sa.`quantity`, 0) <= ' . (int) $filters['max_quantity'];
        }
        if (!empty($filters['id_manufacturer'])) {
            $where .= ' AND p.`id_manufacturer` = ' . (int) $filters['id_manufacturer'];
        }

        $orderBy = match ($sort) {
            'name' => 'pl.`name` ASC',
            'quantity_asc' => 'COALESCE(sa.`quantity`, 0) ASC, p.`id_product` ASC',
            'date_upd_desc' => 'ps.`date_upd` DESC',
            default => 'p.`id_product` DESC',
        };

        $total = (int) $this->db->getValue('SELECT COUNT(*)' . $from . $where);
        $rows = $this->db->executeS(
            'SELECT p.`id_product`, p.`reference`, p.`ean13`, pl.`name`, ps.`active`, ps.`price`, ps.`visibility`,'
            . ' ps.`id_category_default`, cl.`name` AS category_name, COALESCE(sa.`quantity`, 0) AS quantity,'
            . ' p.`cache_default_attribute`, ps.`date_upd`'
            . $from . $where
            . ' ORDER BY ' . $orderBy
            . ' LIMIT ' . (int) $offset . ', ' . (int) $limit
        );

        return ['total' => $total, 'rows' => is_array($rows) ? array_values($rows) : []];
    }

    /**
     * @return list<int>
     */
    public function productShopIds(int $idProduct): array
    {
        $rows = $this->db->executeS(
            'SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'product_shop` WHERE `id_product` = ' . (int) $idProduct
        );

        return is_array($rows) ? array_map(static fn (array $row): int => (int) $row['id_shop'], $rows) : [];
    }

    /**
     * @return list<int>
     */
    public function categoryShopIds(int $idCategory): array
    {
        $rows = $this->db->executeS(
            'SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'category_shop` WHERE `id_category` = ' . (int) $idCategory
        );

        return is_array($rows) ? array_map(static fn (array $row): int => (int) $row['id_shop'], $rows) : [];
    }

    /**
     * Ids of a category and all its subcategories (nested set bounds).
     *
     * @return list<int>
     */
    public function categoryTreeIds(\Category $category): array
    {
        $rows = $this->db->executeS(
            'SELECT `id_category` FROM `' . _DB_PREFIX_ . 'category`'
            . ' WHERE `nleft` >= ' . (int) $category->nleft . ' AND `nright` <= ' . (int) $category->nright
        );

        return is_array($rows) ? array_map(static fn (array $row): int => (int) $row['id_category'], $rows) : [];
    }

    /**
     * Products of a shop associated with a category tree or having one of its categories as main category.
     *
     * @return list<int>
     */
    public function productsOfCategoryTree(\Category $category, int $idShop): array
    {
        $ids = implode(',', array_map('intval', $this->categoryTreeIds($category)) ?: [0]);
        // Products of this shop only: the others must not be rewritten in this shop context.
        $rows = $this->db->executeS(
            'SELECT DISTINCT p.`id_product` FROM `' . _DB_PREFIX_ . 'product` p'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON (ps.`id_product` = p.`id_product` AND ps.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'category_product` cp ON (cp.`id_product` = p.`id_product`)'
            . ' WHERE cp.`id_category` IN (' . $ids . ') OR p.`id_category_default` IN (' . $ids . ')'
        );

        return is_array($rows) ? array_map(static fn (array $row): int => (int) $row['id_product'], $rows) : [];
    }

    public function productExistsInShop(int $idProduct, int $idShop): bool
    {
        return (bool) $this->db->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'product_shop`'
            . ' WHERE `id_product` = ' . (int) $idProduct . ' AND `id_shop` = ' . (int) $idShop
        );
    }

    /**
     * A redirect target as the product page would reach it on this shop: whether it is enabled
     * there, and for a category whether it is a root visitors cannot be sent to (the home category
     * of the shop is accepted). Null when it is not on the shop.
     *
     * The same rule is written in SQL for many products at once in
     * CatalogWriter::withUnreachableMainCategory(): change both together.
     *
     * @return array{active: bool, root: bool}|null
     */
    public function redirectTarget(bool $isProduct, int $id, int $idShop): ?array
    {
        if ($isProduct) {
            $active = $this->db->getValue(
                'SELECT `active` FROM `' . _DB_PREFIX_ . 'product_shop`'
                . ' WHERE `id_product` = ' . (int) $id . ' AND `id_shop` = ' . (int) $idShop,
                false
            );

            return false === $active || null === $active ? null : ['active' => (bool) $active, 'root' => false];
        }

        $row = $this->db->getRow(
            'SELECT c.`active`, c.`id_parent`, c.`is_root_category`, s.`id_category` AS home FROM `' . _DB_PREFIX_ . 'category` c'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'category_shop` cs ON (cs.`id_category` = c.`id_category` AND cs.`id_shop` = ' . (int) $idShop . ')'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'shop` s ON (s.`id_shop` = cs.`id_shop`)'
            . ' WHERE c.`id_category` = ' . (int) $id,
            false
        );
        if (!is_array($row)) {
            return null;
        }

        return [
            'active' => (bool) $row['active'],
            'root' => 0 === (int) $row['id_parent'] || ((bool) $row['is_root_category'] && (int) $id !== (int) $row['home']),
        ];
    }

    /**
     * @param list<int> $idCategories
     *
     * @return list<int> the ids that do not exist in the shop
     */
    public function missingCategories(array $idCategories, int $idShop): array
    {
        if ([] === $idCategories) {
            return [];
        }

        $rows = $this->db->executeS(
            'SELECT `id_category` FROM `' . _DB_PREFIX_ . 'category_shop`'
            . ' WHERE `id_shop` = ' . (int) $idShop
            . ' AND `id_category` IN (' . implode(',', array_map('intval', $idCategories)) . ')'
        );
        $found = is_array($rows) ? array_map(static fn (array $row): int => (int) $row['id_category'], $rows) : [];

        return array_values(array_diff($idCategories, $found));
    }

    /**
     * @param list<int> $idProducts
     *
     * @return list<int> the ids that are not products of the shop
     */
    public function missingProducts(array $idProducts, int $idShop): array
    {
        if ([] === $idProducts) {
            return [];
        }

        // state = 1: not a temporary product still being created in the back office.
        $rows = $this->db->executeS(
            'SELECT ps.`id_product` FROM `' . _DB_PREFIX_ . 'product_shop` ps'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product` p ON (p.`id_product` = ps.`id_product` AND p.`state` = 1)'
            . ' WHERE ps.`id_shop` = ' . (int) $idShop
            . ' AND ps.`id_product` IN (' . implode(',', array_map('intval', $idProducts)) . ')'
        );
        $found = is_array($rows) ? array_map(static fn (array $row): int => (int) $row['id_product'], $rows) : [];

        return array_values(array_diff($idProducts, $found));
    }

    /**
     * Related products (accessories) of a product that belong to the shop.
     *
     * @return list<array{id_product: int, name: string, reference: string}>
     */
    public function productAccessories(int $idProduct, int $idShop, int $idLang): array
    {
        $rows = $this->db->executeS(
            'SELECT a.`id_product_2` AS id_product, pl.`name`, p.`reference`'
            . ' FROM `' . _DB_PREFIX_ . 'accessory` a'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON (ps.`id_product` = a.`id_product_2` AND ps.`id_shop` = ' . (int) $idShop . ')'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product` p ON (p.`id_product` = a.`id_product_2`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON (pl.`id_product` = a.`id_product_2` AND pl.`id_lang` = ' . (int) $idLang . ' AND pl.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE a.`id_product_1` = ' . (int) $idProduct
        );

        return is_array($rows)
            ? array_values(array_map(static fn (array $row): array => [
                'id_product' => (int) $row['id_product'],
                'name' => (string) $row['name'],
                'reference' => (string) $row['reference'],
            ], $rows))
            : [];
    }

    /**
     * Replaces the accessories of a product that belong to the shop. Links to products of
     * other shops are invisible from this one, so they are kept.
     *
     * @param list<int> $idAccessories products of the shop, already checked
     */
    public function replaceAccessories(int $idProduct, array $idAccessories, int $idShop): bool
    {
        // Written by SQL: the history reads the links before the write.
        ChangeCapture::active()?->productLinksWillChange($idProduct, ProductLinks::ACCESSORIES);
        $deleted = $this->db->execute(
            'DELETE a FROM `' . _DB_PREFIX_ . 'accessory` a'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON (ps.`id_product` = a.`id_product_2` AND ps.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE a.`id_product_1` = ' . (int) $idProduct
        );
        if (!$deleted) {
            return false;
        }
        if ([] === $idAccessories) {
            return true;
        }

        // The rows Product::changeAccessoriesForProduct() writes, but checked: the core helper ignores
        // insert failures. The links kept point outside the shop, the new ones inside: no duplicate pair.
        return $this->db->insert('accessory', array_map(
            static fn (int $idAccessory): array => ['id_product_1' => $idProduct, 'id_product_2' => $idAccessory],
            $idAccessories
        ));
    }

    /**
     * Combinations in any shop: product_attribute is global, product_attribute_shop is per shop.
     */
    public function hasCombinationsInAnyShop(int $idProduct): bool
    {
        return (bool) $this->db->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'product_attribute` WHERE `id_product` = ' . (int) $idProduct
        );
    }

    public function isPack(int $idProduct): bool
    {
        return (bool) $this->db->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'pack` WHERE `id_product_pack` = ' . (int) $idProduct
        );
    }

    public function hasEcotaxInOtherShops(int $idProduct, int $idShop): bool
    {
        return (bool) $this->db->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'product_shop`'
            . ' WHERE `id_product` = ' . (int) $idProduct . ' AND `id_shop` != ' . (int) $idShop . ' AND `ecotax` > 0'
        );
    }

    /**
     * Whether a downloadable file is attached to the product (virtual products).
     */
    public function hasDownloadableFile(int $idProduct): bool
    {
        return (bool) $this->db->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'product_download` WHERE `id_product` = ' . (int) $idProduct
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function categories(int $idShop, int $idLang, ?string $query, int $limit): array
    {
        $where = ' WHERE c.`id_parent` > 0';
        if (null !== $query && '' !== trim($query)) {
            $where .= ' AND cl.`name` LIKE \'%' . pSQL(addcslashes(trim($query), '%_\\')) . '%\'';
        }

        $rows = $this->db->executeS(
            'SELECT c.`id_category`, cl.`name`, c.`id_parent`, c.`level_depth`, c.`active`, c.`is_root_category`,'
            . ' (SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'category_product` cp WHERE cp.`id_category` = c.`id_category`) AS products_count'
            . ' FROM `' . _DB_PREFIX_ . 'category` c'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'category_shop` cs ON (cs.`id_category` = c.`id_category` AND cs.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'category_lang` cl ON (cl.`id_category` = c.`id_category` AND cl.`id_lang` = ' . (int) $idLang . ' AND cl.`id_shop` = ' . (int) $idShop . ')'
            . $where
            . ' ORDER BY c.`nleft` ASC'
            . ' LIMIT ' . (int) $limit
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function taxRulesGroups(int $idShop): array
    {
        $rows = $this->db->executeS(
            'SELECT trg.`id_tax_rules_group`, trg.`name`, trg.`active`'
            . ' FROM `' . _DB_PREFIX_ . 'tax_rules_group` trg'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'tax_rules_group_shop` trgs ON (trgs.`id_tax_rules_group` = trg.`id_tax_rules_group` AND trgs.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE trg.`deleted` = 0'
            . ' ORDER BY trg.`name` ASC'
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    public function taxRulesGroupExists(int $idTaxRulesGroup, int $idShop): bool
    {
        return (bool) $this->db->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'tax_rules_group` trg'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'tax_rules_group_shop` trgs ON (trgs.`id_tax_rules_group` = trg.`id_tax_rules_group` AND trgs.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE trg.`deleted` = 0 AND trg.`id_tax_rules_group` = ' . (int) $idTaxRulesGroup
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function manufacturers(int $idShop, ?string $query, int $limit): array
    {
        $where = ' WHERE 1';
        if (null !== $query && '' !== trim($query)) {
            $where .= ' AND m.`name` LIKE \'%' . pSQL(addcslashes(trim($query), '%_\\')) . '%\'';
        }

        $rows = $this->db->executeS(
            'SELECT m.`id_manufacturer`, m.`name`, m.`active`'
            . ' FROM `' . _DB_PREFIX_ . 'manufacturer` m'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'manufacturer_shop` ms ON (ms.`id_manufacturer` = m.`id_manufacturer` AND ms.`id_shop` = ' . (int) $idShop . ')'
            . $where
            . ' ORDER BY m.`name` ASC LIMIT ' . (int) $limit
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    public function manufacturerExists(int $idManufacturer, int $idShop): bool
    {
        return (bool) $this->db->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'manufacturer_shop`'
            . ' WHERE `id_manufacturer` = ' . (int) $idManufacturer . ' AND `id_shop` = ' . (int) $idShop
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function combinations(int $idProduct, int $idShop, int $idLang, int $limit): array
    {
        $rows = $this->db->executeS(
            'SELECT pa.`id_product_attribute`, pa.`reference`, pa.`ean13`, pa.`mpn`, pas.`price` AS price_impact, pas.`default_on`,'
            . ' COALESCE(sa.`quantity`, 0) AS quantity,'
            . ' GROUP_CONCAT(CONCAT(agl.`name`, \': \', al.`name`) ORDER BY ag.`position` SEPARATOR \', \') AS attributes'
            . ' FROM `' . _DB_PREFIX_ . 'product_attribute` pa'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_attribute_shop` pas ON (pas.`id_product_attribute` = pa.`id_product_attribute` AND pas.`id_shop` = ' . (int) $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_attribute_combination` pac ON (pac.`id_product_attribute` = pa.`id_product_attribute`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'attribute` a ON (a.`id_attribute` = pac.`id_attribute`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'attribute_lang` al ON (al.`id_attribute` = a.`id_attribute` AND al.`id_lang` = ' . (int) $idLang . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'attribute_group` ag ON (ag.`id_attribute_group` = a.`id_attribute_group`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'attribute_group_lang` agl ON (agl.`id_attribute_group` = ag.`id_attribute_group` AND agl.`id_lang` = ' . (int) $idLang . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'stock_available` sa ON (sa.`id_product` = pa.`id_product` AND sa.`id_product_attribute` = pa.`id_product_attribute`'
            . \StockAvailable::addSqlShopRestriction(null, $idShop, 'sa') . ')'
            . ' WHERE pa.`id_product` = ' . (int) $idProduct
            . ' GROUP BY pa.`id_product_attribute`'
            . ' ORDER BY pa.`id_product_attribute` ASC'
            . ' LIMIT ' . (int) $limit
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * Supplier references of a product and of the given combinations, for the suppliers associated with this shop
     * (supplier_shop). The default supplier comes first so that the limit never drops it.
     *
     * @param list<int> $combinationIds the combinations whose references to read (the product level is always read)
     *
     * @return list<array<string, mixed>>
     */
    public function productSuppliers(int $idProduct, int $idShop, int $defaultSupplierId, array $combinationIds, int $limit): array
    {
        $attributeIds = array_merge([0], array_map('intval', $combinationIds));
        $rows = $this->db->executeS(
            'SELECT psu.`id_supplier`, s.`name`, psu.`id_product_attribute`, psu.`product_supplier_reference`'
            . ' FROM `' . _DB_PREFIX_ . 'product_supplier` psu'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'supplier` s ON (s.`id_supplier` = psu.`id_supplier`)'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'supplier_shop` ss ON (ss.`id_supplier` = psu.`id_supplier` AND ss.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE psu.`id_product` = ' . (int) $idProduct
            . ' AND psu.`id_product_attribute` IN (' . implode(',', $attributeIds) . ')'
            . ' ORDER BY (psu.`id_supplier` = ' . (int) $defaultSupplierId . ') DESC, psu.`id_supplier` ASC, psu.`id_product_attribute` ASC'
            . ' LIMIT ' . (int) $limit
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * @return list<array{id_category: int, name: string}>
     */
    public function productCategories(int $idProduct, int $idShop, int $idLang): array
    {
        $rows = $this->db->executeS(
            'SELECT cp.`id_category`, cl.`name`'
            . ' FROM `' . _DB_PREFIX_ . 'category_product` cp'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'category_lang` cl ON (cl.`id_category` = cp.`id_category` AND cl.`id_lang` = ' . (int) $idLang . ' AND cl.`id_shop` = ' . (int) $idShop . ')'
            . ' WHERE cp.`id_product` = ' . (int) $idProduct
            . ' ORDER BY cp.`id_category` ASC'
        );

        return is_array($rows)
            ? array_values(array_map(static fn (array $row): array => ['id_category' => (int) $row['id_category'], 'name' => (string) $row['name']], $rows))
            : [];
    }
}
