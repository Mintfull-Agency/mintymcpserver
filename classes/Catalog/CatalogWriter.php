<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Category;
use Configuration;
use Db;
use DbQuery;
use Hook;
use Language;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ProductLinks;
use Mintfull\MintyMcpServer\Repository\CatalogRepository;
use Product;
use Tools;

/**
 * Bulk changes to the products and categories of one shop. Category membership is global
 * in PrestaShop: only products and categories of the shop are accepted.
 */
class CatalogWriter
{
    private readonly CatalogRepository $catalog;

    /**
     * @param CatalogRepository|null $catalog on the master (the default): it checks what a write is about to rely on
     */
    public function __construct(?CatalogRepository $catalog = null)
    {
        $this->catalog = $catalog ?? new CatalogRepository(Db::getInstance());
    }

    /**
     * @return array{id: int, name: string}
     *
     * The shop's home category is accepted (new products get it as main category); the absolute
     * root and the root categories of other shops are not.
     *
     * @throws NotFoundException when the category is not on the shop
     * @throws InvalidArgumentsException when it is a root
     */
    public function category(int $idShop, int $idCategory, int $idLang): array
    {
        $row = Db::getInstance(_PS_USE_SQL_SLAVE_)->getRow(
            'SELECT c.id_category, c.id_parent, c.is_root_category, cl.name FROM `' . _DB_PREFIX_ . 'category` c'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'category_shop` cs ON cs.id_category = c.id_category AND cs.id_shop = ' . $idShop
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'category_lang` cl ON cl.id_category = c.id_category AND cl.id_shop = ' . $idShop . ' AND cl.id_lang = ' . $idLang
            . ' WHERE c.id_category = ' . $idCategory,
            false
        );
        if (!is_array($row)) {
            throw new NotFoundException(
                sprintf('No category %d on this shop.', $idCategory),
                'Find its id with categories_list (or pb_search_link_target with kind "category" when PrettyBlocks is installed).'
            );
        }
        if (0 === (int) $row['id_parent'] || (1 === (int) $row['is_root_category'] && $idCategory !== $this->homeCategory($idShop))) {
            throw new InvalidArgumentsException('Products cannot be put in a root category.', 'Pick a category under the home category (see categories_list).', ['category_id' => 'root category']);
        }

        return ['id' => $idCategory, 'name' => (string) $row['name']];
    }

    /**
     * The home category of the shop (its root category in the shop table, "Home" by default).
     */
    public function homeCategory(int $idShop): int
    {
        return (int) Db::getInstance(_PS_USE_SQL_SLAVE_)->getValue(
            'SELECT id_category FROM `' . _DB_PREFIX_ . 'shop` WHERE id_shop = ' . $idShop,
            false
        );
    }

    /**
     * The given products whose main category is this one on any shop, or in the product table:
     * category membership is shared by every shop, so none of them may leave the category.
     *
     * @param list<int> $productIds
     *
     * @return list<int>
     */
    public function mainOnAnyShop(int $idCategory, array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }
        $in = implode(',', array_map('intval', $productIds));
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS(
            'SELECT id_product FROM `' . _DB_PREFIX_ . 'product_shop` WHERE id_category_default = ' . $idCategory . ' AND id_product IN (' . $in . ')'
            . ' UNION SELECT id_product FROM `' . _DB_PREFIX_ . 'product` WHERE id_category_default = ' . $idCategory . ' AND id_product IN (' . $in . ')'
        );
        $ids = array_map(static fn (array $row): int => (int) $row['id_product'], is_array($rows) ? array_values($rows) : []);
        sort($ids);

        return array_values(array_unique($ids));
    }

    /**
     * The given products that are already in the category.
     *
     * @param list<int> $productIds
     *
     * @return list<int>
     */
    public function inCategory(int $idCategory, array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }

        return $this->ids((new DbQuery())
            ->select('id_product')
            ->from('category_product')
            ->where('id_category = ' . $idCategory)
            ->where('id_product IN (' . implode(',', $productIds) . ')'));
    }

    /**
     * Default category of each given product, by product id.
     *
     * @param list<int> $productIds
     *
     * @return array<int, int>
     */
    public function defaults(int $idShop, array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS((new DbQuery())
            ->select('id_product, id_category_default')
            ->from('product_shop')
            ->where('id_shop = ' . $idShop)
            ->where('id_product IN (' . implode(',', $productIds) . ')'));
        $defaults = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $defaults[(int) $row['id_product']] = (int) $row['id_category_default'];
        }

        return $defaults;
    }

    /**
     * The given products that are on (or off) on the shop.
     *
     * @param list<int> $productIds
     *
     * @return list<int>
     */
    public function withStatus(int $idShop, array $productIds, bool $active): array
    {
        if ([] === $productIds) {
            return [];
        }

        return $this->ids((new DbQuery())
            ->select('id_product')
            ->from('product_shop')
            ->where('id_shop = ' . $idShop)
            ->where('active = ' . ($active ? 1 : 0))
            ->where('id_product IN (' . implode(',', $productIds) . ')'));
    }

    /**
     * Puts the products at the end of the category, as the back office does. Hooks are left to
     * notify(), called once everything is written.
     *
     * @param list<int> $productIds products not in the category yet
     *
     * @throws PartialWrite naming the products already added
     */
    public function addToCategory(int $idCategory, array $productIds): void
    {
        if ([] === $productIds) {
            return;
        }
        self::linksWillChange($productIds);
        $added = [];
        try {
            $position = (int) Db::getInstance()->getValue(
                'SELECT MAX(position) FROM `' . _DB_PREFIX_ . 'category_product` WHERE id_category = ' . $idCategory,
                false
            );
            foreach (array_chunk($productIds, 200) as $chunk) {
                $rows = [];
                foreach ($chunk as $idProduct) {
                    $rows[] = ['id_category' => $idCategory, 'id_product' => $idProduct, 'position' => ++$position];
                }
                if (!Db::getInstance()->insert('category_product', $rows)) {
                    throw new \RuntimeException('Insert into category_product failed.');
                }
                array_push($added, ...$chunk);
            }
        } catch (\Throwable $e) {
            throw new PartialWrite(sprintf(
                'Products added to category %d before the failure: %s; the others were not added.',
                $idCategory,
                [] === $added ? 'none' : implode(',', $added)
            ), $e);
        }
    }

    /**
     * @param list<int> $productIds products in the category, none of them with it as main category on any shop
     *
     * @throws PartialWrite when the products left the category but its positions could not be renumbered
     */
    public function removeFromCategory(int $idCategory, array $productIds): void
    {
        if ([] === $productIds) {
            return;
        }
        self::linksWillChange($productIds);
        if (!Db::getInstance()->delete('category_product', 'id_category = ' . $idCategory . ' AND id_product IN (' . implode(',', $productIds) . ')')) {
            throw new ToolException('The products could not be taken out of the category.', 'Nothing was changed. Check the category with catalog_find_products before retrying.');
        }
        try {
            Product::cleanPositions($idCategory);
        } catch (\Throwable $e) {
            throw new PartialWrite(sprintf('All the products were taken out of category %d, but its product positions were not renumbered.', $idCategory), $e);
        }
    }

    /**
     * Makes the category the main one of the products on the shop, adding them to it when needed.
     *
     * @param list<int> $productIds
     *
     * @return list<int> the products that were added to the category
     *
     * @throws PartialWrite naming what was already written
     */
    public function setDefaultCategory(int $idShop, int $idCategory, array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }
        $toAdd = array_values(array_diff($productIds, $this->inCategory($idCategory, $productIds)));
        $this->addToCategory($idCategory, $toAdd);
        try {
            $this->updateProducts($idShop, $productIds, ['id_category_default' => $idCategory]);
        } catch (PartialWrite $e) {
            throw new PartialWrite(sprintf('Products added to category %d: %s. %s', $idCategory, [] === $toAdd ? 'none' : implode(',', $toAdd), $e->done), $e->getPrevious() ?? $e);
        } catch (\Throwable $e) {
            throw new PartialWrite(sprintf(
                'Products added to category %d: %s; the main category of the products was not changed.',
                $idCategory,
                [] === $toAdd ? 'none' : implode(',', $toAdd)
            ), $e);
        }

        return $toAdd;
    }

    /**
     * @param list<int> $productIds
     * @param ProductRedirect|null $redirect page of the products while they are disabled, written with the status
     */
    public function setActive(int $idShop, array $productIds, bool $active, ?ProductRedirect $redirect = null): void
    {
        if ([] === $productIds) {
            return;
        }
        $values = ['active' => $active ? 1 : 0];
        if (null !== $redirect) {
            $values += ['redirect_type' => pSQL($redirect->type), 'id_type_redirected' => $redirect->targetId];
        }
        $this->updateProducts($idShop, $productIds, $values);
    }

    /**
     * Page of each product while it is disabled on the shop: redirect type and target.
     *
     * @param list<int> $productIds
     *
     * @return array<int, array{redirect_type: string, redirect_target_id: int}>
     */
    public function redirects(int $idShop, array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS((new DbQuery())
            ->select('id_product, redirect_type, id_type_redirected')
            ->from('product_shop')
            ->where('id_shop = ' . $idShop)
            ->where('id_product IN (' . implode(',', array_map('intval', $productIds)) . ')'));
        $redirects = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $type = (string) $row['redirect_type'];
            $redirects[(int) $row['id_product']] = [
                'redirect_type' => '' === $type ? ProductRedirect::DEFAULT : $type,
                'redirect_target_id' => (int) $row['id_type_redirected'],
            ];
        }

        return $redirects;
    }

    /**
     * The given products whose main category on the shop is disabled, a root or not on the shop: a
     * redirect to the main category would land on an error page. Read on the master: it gates a write.
     *
     * The same rule as CatalogRepository::redirectTarget() for one category, in SQL for many
     * products at once: change both together.
     *
     * @param list<int> $productIds
     *
     * @return list<int>
     */
    public function withUnreachableMainCategory(int $idShop, array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }

        $rows = Db::getInstance()->executeS((new DbQuery())
            ->select('ps.id_product')
            ->from('product_shop', 'ps')
            ->leftJoin('category', 'c', 'c.id_category = ps.id_category_default')
            ->leftJoin('category_shop', 'cs', 'cs.id_category = ps.id_category_default AND cs.id_shop = ' . $idShop)
            ->leftJoin('shop', 's', 's.id_shop = ps.id_shop')
            ->where('ps.id_shop = ' . $idShop)
            ->where('ps.id_product IN (' . implode(',', array_map('intval', $productIds)) . ')')
            // As CatalogRepository::redirectTarget(): the shop's home category is the only root visitors can reach.
            ->where('c.active = 0 OR c.id_category IS NULL OR cs.id_category IS NULL OR c.id_parent = 0'
                . ' OR (c.is_root_category = 1 AND c.id_category <> s.id_category)')
            ->orderBy('ps.id_product ASC'), true, false);

        return array_map(static fn (array $row): int => (int) $row['id_product'], is_array($rows) ? array_values($rows) : []);
    }

    /**
     * A redirect target as the product page would reach it on this shop (see CatalogRepository::redirectTarget()).
     *
     * @return array{active: bool, root: bool}|null
     */
    public function redirectTarget(bool $isProduct, int $id, int $idShop): ?array
    {
        return $this->catalog->redirectTarget($isProduct, $id, $idShop);
    }

    /**
     * Creates a category on this shop only, with the same name in every language.
     *
     * @return int the new category id
     */
    public function createCategory(int $idShop, string $name, int $idParent, bool $active): int
    {
        $name = trim(strip_tags($name));
        if ('' === $name || mb_strlen($name) > 128 || 1 === preg_match('/[<>={}]/', $name)) {
            throw new InvalidArgumentsException('A category name is 1 to 128 characters, without < > = { }.', null, ['name' => 'invalid category name']);
        }
        $category = new Category();
        $category->id_parent = $idParent;
        $category->active = $active;
        foreach (Language::getLanguages(false) as $language) {
            $category->name[(int) $language['id_lang']] = $name;
            $category->link_rewrite[(int) $language['id_lang']] = Tools::str2url($name) ?: 'category';
        }
        // Only this list decides the shops of a multishop object, not the constructor.
        $category->id_shop_list = [$idShop];
        if (!$category->add()) {
            throw new ToolException('The category could not be created.', 'Nothing was created. Retry in a moment, or create it in the back office to see the reason.');
        }

        return (int) $category->id;
    }

    /**
     * Child categories of a parent on this shop, by lowercased name.
     *
     * @return array<string, int>
     */
    public function childrenByName(int $idShop, int $idLang, int $idParent): array
    {
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS((new DbQuery())
            ->select('c.id_category, cl.name')
            ->from('category', 'c')
            ->innerJoin('category_shop', 'cs', 'cs.id_category = c.id_category AND cs.id_shop = ' . $idShop)
            ->innerJoin('category_lang', 'cl', 'cl.id_category = c.id_category AND cl.id_shop = ' . $idShop . ' AND cl.id_lang = ' . $idLang)
            ->where('c.id_parent = ' . $idParent));
        $children = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $children[mb_strtolower(trim((string) $row['name']))] = (int) $row['id_category'];
        }

        return $children;
    }

    /**
     * product_shop for the shop, and product too when it is the default shop: that copy
     * is the one the back office reads first.
     *
     * @param list<int> $productIds
     * @param array<string, int|string> $values
     */
    private function updateProducts(int $idShop, array $productIds, array $values): void
    {
        // Fields of the products written by SQL: no hook runs, so the history is told here.
        $recording = ChangeCapture::active();
        foreach (null === $recording ? [] : $productIds as $idProduct) {
            $recording->objectIdWillChange(Product::class, (int) $idProduct);
        }
        $values['date_upd'] = date('Y-m-d H:i:s');
        $where = 'id_product IN (' . implode(',', $productIds) . ')';
        if (!Db::getInstance()->update('product_shop', $values, $where . ' AND id_shop = ' . $idShop)) {
            throw new ToolException('The products could not be updated.', 'Nothing was changed. Check them with catalog_find_products before retrying.');
        }
        if ($idShop === (int) Configuration::get('PS_SHOP_DEFAULT')) {
            try {
                $ok = Db::getInstance()->update('product', $values, $where);
            } catch (\Throwable $e) {
                $ok = $e;
            }
            if (true !== $ok) {
                throw new PartialWrite(
                    'The products were changed on this shop, but not in their default copy (product table) read first by the back office.',
                    $ok instanceof \Throwable ? $ok : new \RuntimeException('Update of the product table failed.')
                );
            }
        }
    }

    /**
     * @return array{id: int, name: string}
     *
     * @throws NotFoundException when the brand does not exist or is not available on the shop
     */
    public function manufacturer(int $idShop, int $idManufacturer): array
    {
        $name = Db::getInstance(_PS_USE_SQL_SLAVE_)->getValue(
            'SELECT m.name FROM `' . _DB_PREFIX_ . 'manufacturer` m'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'manufacturer_shop` ms ON ms.id_manufacturer = m.id_manufacturer AND ms.id_shop = ' . $idShop
            . ' WHERE m.id_manufacturer = ' . $idManufacturer,
            false
        );
        if (false === $name || null === $name) {
            throw new NotFoundException(sprintf('No brand %d on this shop.', $idManufacturer), 'Find its id with manufacturers_list.');
        }

        return ['id' => $idManufacturer, 'name' => (string) $name];
    }

    /**
     * @return array{id: int, name: string}
     *
     * @throws NotFoundException when the supplier does not exist or is not available on the shop
     */
    public function supplier(int $idShop, int $idSupplier): array
    {
        $name = Db::getInstance(_PS_USE_SQL_SLAVE_)->getValue(
            'SELECT s.name FROM `' . _DB_PREFIX_ . 'supplier` s'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'supplier_shop` ss ON ss.id_supplier = s.id_supplier AND ss.id_shop = ' . $idShop
            . ' WHERE s.id_supplier = ' . $idSupplier,
            false
        );
        if (false === $name || null === $name) {
            throw new NotFoundException(sprintf('No supplier %d on this shop.', $idSupplier), 'Find its id with suppliers_list.');
        }

        return ['id' => $idSupplier, 'name' => (string) $name];
    }

    /**
     * Brand of each product (0 for none). The brand is global: it lives in the product table only.
     *
     * @param list<int> $productIds
     *
     * @return array<int, int> brand id by product
     */
    public function manufacturers(array $productIds): array
    {
        return array_map('intval', $this->productColumn('id_manufacturer', $productIds));
    }

    /**
     * MPN of each product. Global too: the product table only.
     *
     * @param list<int> $productIds
     *
     * @return array<int, string> MPN by product
     */
    public function mpns(array $productIds): array
    {
        return array_map('strval', $this->productColumn('mpn', $productIds));
    }

    /**
     * The reference a supplier gives each product itself, not one of its combinations. Products the
     * supplier does not deliver are missing from the result.
     *
     * @param list<int> $productIds
     *
     * @return array<int, string> trimmed reference by product
     */
    public function supplierReferences(int $idSupplier, array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS((new DbQuery())
            ->select('id_product, product_supplier_reference')
            ->from('product_supplier')
            ->where('id_supplier = ' . $idSupplier . ' AND id_product_attribute = 0')
            ->where('id_product IN (' . implode(',', $productIds) . ')'));
        $references = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $references[(int) $row['id_product']] = trim((string) $row['product_supplier_reference']);
        }

        return $references;
    }

    /**
     * @param list<int> $productIds
     */
    public function setManufacturer(array $productIds, int $idManufacturer): void
    {
        if ([] === $productIds) {
            return;
        }
        self::productsWillChange($productIds);
        $ok = Db::getInstance()->update(
            'product',
            ['id_manufacturer' => $idManufacturer, 'date_upd' => date('Y-m-d H:i:s')],
            'id_product IN (' . implode(',', $productIds) . ')'
        );
        if (!$ok) {
            throw new ToolException('The products could not be updated.', 'Nothing was changed. Check them with catalog_find_products before retrying.');
        }
    }

    /**
     * One UPDATE per product, each value being its own.
     *
     * @param array<int, string> $mpns MPN by product
     *
     * @throws PartialWrite when an update fails, saying how many products were already written
     */
    public function setMpns(array $mpns): void
    {
        if ([] === $mpns) {
            return;
        }
        self::productsWillChange(array_keys($mpns));
        $done = 0;
        foreach ($mpns as $idProduct => $mpn) {
            try {
                $ok = Db::getInstance()->update('product', ['mpn' => pSQL($mpn), 'date_upd' => date('Y-m-d H:i:s')], 'id_product = ' . (int) $idProduct);
            } catch (\Throwable $e) {
                $ok = $e;
            }
            if (true === $ok) {
                ++$done;
                continue;
            }
            $cause = $ok instanceof \Throwable ? $ok : new \RuntimeException(sprintf('Update of product %d failed.', $idProduct));
            // Thrown even when nothing was written: the caller logs the cause.
            throw new PartialWrite(0 === $done
                ? sprintf('No MPN was written: product %d failed first.', $idProduct)
                : sprintf('The MPN of %d products was written before product %d failed.', $done, $idProduct), $cause);
        }
    }

    /**
     * Fields written by SQL: no hook runs, so the history is told here.
     *
     * @param list<int> $productIds
     */
    private static function productsWillChange(array $productIds): void
    {
        $recording = ChangeCapture::active();
        foreach (null === $recording ? [] : $productIds as $idProduct) {
            $recording->objectIdWillChange(Product::class, (int) $idProduct);
        }
    }

    /**
     * @param list<int> $productIds
     *
     * @return array<int, mixed> column value by product
     */
    private function productColumn(string $column, array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS((new DbQuery())
            ->select('id_product, `' . $column . '` AS value')
            ->from('product')
            ->where('id_product IN (' . implode(',', $productIds) . ')'));
        $values = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $values[(int) $row['id_product']] = $row['value'];
        }

        return $values;
    }

    /**
     * Shops that hold at least one of the products: category membership is shared by all of them.
     *
     * @param list<int> $productIds
     *
     * @return list<int>
     */
    public function productShops(array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }

        return $this->ids((new DbQuery())
            ->select('DISTINCT id_shop')
            ->from('product_shop')
            ->where('id_product IN (' . implode(',', array_map('intval', $productIds)) . ')')
            ->orderBy('id_shop ASC'));
    }

    /**
     * Same signal as a product saved in the back office: search and filter caches follow.
     * Called once every write is done, so that a failing hook never hides what was written.
     *
     * @param list<int> $productIds
     */
    public function notify(array $productIds): void
    {
        foreach ($productIds as $idProduct) {
            Hook::exec('actionProductSave', ['id_product' => $idProduct, 'product' => new Product($idProduct)]);
        }
    }

    /**
     * Category membership is written by SQL here: the history reads it before the write.
     *
     * @param list<int> $productIds
     */
    private static function linksWillChange(array $productIds): void
    {
        $recording = ChangeCapture::active();
        foreach (null === $recording ? [] : $productIds as $idProduct) {
            $recording->productLinksWillChange((int) $idProduct, ProductLinks::CATEGORIES);
        }
    }

    /**
     * @return list<int>
     */
    private function ids(DbQuery $query): array
    {
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($query);

        return array_map(static fn (array $row): int => (int) reset($row), is_array($rows) ? array_values($rows) : []);
    }
}
