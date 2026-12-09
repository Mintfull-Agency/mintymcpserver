<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo;

use Db;

/**
 * Reads what the SEO and AEO tools look at, always for one shop: its domains, its own
 * pages (ps_meta), and the search engine fields of products, categories, CMS pages and brands.
 * Catalogue reads go by batches of ids so that a large catalogue stays fast.
 */
class SeoRepository
{
    public function __construct(private readonly Db $db)
    {
    }

    /**
     * @return list<array{domain: string, domain_ssl: string, physical_uri: string, virtual_uri: string, main: bool, active: bool}>
     */
    public function shopUrls(int $idShop): array
    {
        $rows = $this->db->executeS(
            'SELECT domain, domain_ssl, physical_uri, virtual_uri, main, active FROM `' . _DB_PREFIX_ . 'shop_url`'
            . ' WHERE id_shop = ' . $idShop . ' ORDER BY main DESC, id_shop_url'
        );

        return array_map(static fn (array $row): array => [
            'domain' => (string) $row['domain'],
            'domain_ssl' => (string) $row['domain_ssl'],
            'physical_uri' => (string) $row['physical_uri'],
            'virtual_uri' => (string) $row['virtual_uri'],
            'main' => (bool) $row['main'],
            'active' => (bool) $row['active'],
        ], is_array($rows) ? $rows : []);
    }

    /**
     * @return list<int>
     */
    public function allShopIds(): array
    {
        return array_map('intval', array_column($this->db->executeS('SELECT id_shop FROM `' . _DB_PREFIX_ . 'shop` ORDER BY id_shop') ?: [], 'id_shop'));
    }

    public function homeCategoryId(int $idShop): int
    {
        return (int) $this->db->getValue('SELECT id_category FROM `' . _DB_PREFIX_ . 'shop` WHERE id_shop = ' . $idShop);
    }

    public function moduleActive(string $name, int $idShop): ?bool
    {
        $idModule = (int) $this->db->getValue('SELECT id_module FROM `' . _DB_PREFIX_ . 'module` WHERE name = \'' . pSQL($name) . '\'');
        if (0 === $idModule) {
            return null;
        }

        return (bool) $this->db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . 'module_shop` WHERE id_module = ' . $idModule . ' AND id_shop = ' . $idShop);
    }

    /**
     * The shop's own pages (home, contact, search...) with their texts in one language.
     *
     * @return list<array{id_meta: int, page: string, configurable: bool, title: string, description: string, url_rewrite: string}>
     */
    public function metaPages(int $idShop, int $idLang): array
    {
        $rows = $this->db->executeS(
            'SELECT m.id_meta, m.page, m.configurable, ml.title, ml.description, ml.url_rewrite FROM `' . _DB_PREFIX_ . 'meta` m'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'meta_lang` ml ON ml.id_meta = m.id_meta AND ml.id_shop = ' . $idShop . ' AND ml.id_lang = ' . $idLang
            . ' ORDER BY m.configurable DESC, m.page'
        );

        return array_map(static fn (array $row): array => [
            'id_meta' => (int) $row['id_meta'],
            'page' => (string) $row['page'],
            'configurable' => (bool) $row['configurable'],
            'title' => (string) $row['title'],
            'description' => (string) $row['description'],
            'url_rewrite' => (string) $row['url_rewrite'],
        ], is_array($rows) ? $rows : []);
    }

    /**
     * @return array{page: string, configurable: bool}|null
     */
    public function metaPage(int $idMeta): ?array
    {
        $row = $this->db->getRow('SELECT page, configurable FROM `' . _DB_PREFIX_ . 'meta` WHERE id_meta = ' . $idMeta);

        return is_array($row) && [] !== $row ? ['page' => (string) $row['page'], 'configurable' => (bool) $row['configurable']] : null;
    }

    /**
     * Texts of one page of the shop, by language id.
     *
     * @return array<int, array{title: string, description: string, url_rewrite: string}>
     */
    public function metaPageTexts(int $idMeta, int $idShop): array
    {
        $texts = [];
        foreach ($this->db->executeS(
            'SELECT id_lang, title, description, url_rewrite FROM `' . _DB_PREFIX_ . 'meta_lang` WHERE id_meta = ' . $idMeta . ' AND id_shop = ' . $idShop
        ) ?: [] as $row) {
            $texts[(int) $row['id_lang']] = [
                'title' => (string) $row['title'],
                'description' => (string) $row['description'],
                'url_rewrite' => (string) $row['url_rewrite'],
            ];
        }

        return $texts;
    }

    /**
     * Another page of the shop that already uses this rewritten URL in that language.
     */
    public function metaUrlRewriteOwner(string $urlRewrite, int $idLang, int $idShop, int $exceptIdMeta): ?string
    {
        $page = $this->db->getValue(
            'SELECT m.page FROM `' . _DB_PREFIX_ . 'meta_lang` ml INNER JOIN `' . _DB_PREFIX_ . 'meta` m ON m.id_meta = ml.id_meta'
            . ' WHERE ml.id_shop = ' . $idShop . ' AND ml.id_lang = ' . $idLang . ' AND ml.id_meta <> ' . $exceptIdMeta
            . ' AND ml.url_rewrite = \'' . pSQL($urlRewrite) . '\''
        );

        return false === $page || null === $page ? null : (string) $page;
    }

    /**
     * Search engine fields of a batch of products of the shop, ids above $afterId, with what their page
     * gives while they are disabled (redirect_type on the shop, "default" when empty).
     *
     * @return list<array{id: int, name: string, meta_title: string, meta_description: string, link_rewrite: string, description: string, redirect_type: string}>
     */
    public function productSeoBatch(int $idShop, int $idLang, bool $active, int $afterId, int $size): array
    {
        $rows = $this->db->executeS(
            'SELECT p.id_product, pl.name, pl.meta_title, pl.meta_description, pl.link_rewrite, pl.description, ps.redirect_type'
            . $this->productFrom($idShop, $idLang, $active)
            . ' AND p.id_product > ' . $afterId . ' ORDER BY p.id_product LIMIT ' . $size
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id_product'],
            'name' => (string) $row['name'],
            'meta_title' => (string) $row['meta_title'],
            'meta_description' => (string) $row['meta_description'],
            'link_rewrite' => (string) $row['link_rewrite'],
            'description' => (string) $row['description'],
            'redirect_type' => '' === (string) $row['redirect_type'] ? 'default' : (string) $row['redirect_type'],
        ], is_array($rows) ? $rows : []);
    }

    /**
     * Values of one text column shared by several of the audited products, normalized as TextChecks::duplicateKey().
     *
     * @param 'meta_title'|'meta_description'|'link_rewrite' $column
     *
     * @return array<string, true>
     */
    public function productDuplicates(int $idShop, int $idLang, bool $active, string $column): array
    {
        $rows = $this->db->executeS(
            'SELECT LOWER(TRIM(pl.`' . bqSQL($column) . '`)) AS v' . $this->productFrom($idShop, $idLang, $active)
            . ' AND TRIM(pl.`' . bqSQL($column) . '`) <> \'\' GROUP BY v HAVING COUNT(*) > 1'
        );

        return self::keys($rows);
    }

    /**
     * Data of a batch of products needed to judge their completeness for answer engines.
     *
     * @return list<array{id: int, name: string, id_manufacturer: int, ean13: string, upc: string, isbn: string, mpn: string, features: int, images: int, description: string, price: float, quantity: int, out_of_stock: int}>
     */
    public function completenessBatch(int $idShop, int $idLang, bool $active, int $afterId, int $size): array
    {
        $rows = $this->db->executeS(
            'SELECT p.id_product, pl.name, p.id_manufacturer, p.ean13, p.upc, p.isbn, p.mpn, pl.description, ps.price'
            . $this->productFrom($idShop, $idLang, $active)
            . ' AND p.id_product > ' . $afterId . ' ORDER BY p.id_product LIMIT ' . $size
        );
        $rows = is_array($rows) ? $rows : [];
        if ([] === $rows) {
            return [];
        }
        $ids = implode(',', array_map(static fn (array $row): int => (int) $row['id_product'], $rows));
        $features = $this->countBy('SELECT id_product, COUNT(DISTINCT id_feature) AS n FROM `' . _DB_PREFIX_ . 'feature_product` WHERE id_product IN (' . $ids . ') GROUP BY id_product');
        $images = $this->countBy(
            'SELECT i.id_product, COUNT(*) AS n FROM `' . _DB_PREFIX_ . 'image` i INNER JOIN `' . _DB_PREFIX_ . 'image_shop` ims ON ims.id_image = i.id_image AND ims.id_shop = ' . $idShop
            . ' WHERE i.id_product IN (' . $ids . ') GROUP BY i.id_product'
        );
        $stock = [];
        foreach ($this->db->executeS(
            'SELECT id_product, quantity, out_of_stock FROM `' . _DB_PREFIX_ . 'stock_available` WHERE id_product IN (' . $ids . ') AND id_product_attribute = 0'
            . ' AND (id_shop = ' . $idShop . ' OR (id_shop = 0 AND id_shop_group = ' . $this->shopGroupId($idShop) . '))'
        ) ?: [] as $row) {
            $stock[(int) $row['id_product']] = ['quantity' => (int) $row['quantity'], 'out_of_stock' => (int) $row['out_of_stock']];
        }

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id_product'],
            'name' => (string) $row['name'],
            'id_manufacturer' => (int) $row['id_manufacturer'],
            'ean13' => (string) $row['ean13'],
            'upc' => (string) $row['upc'],
            'isbn' => (string) $row['isbn'],
            'mpn' => (string) $row['mpn'],
            'features' => $features[(int) $row['id_product']] ?? 0,
            'images' => $images[(int) $row['id_product']] ?? 0,
            'description' => (string) $row['description'],
            'price' => (float) $row['price'],
            'quantity' => $stock[(int) $row['id_product']]['quantity'] ?? 0,
            'out_of_stock' => $stock[(int) $row['id_product']]['out_of_stock'] ?? 2,
        ], $rows);
    }

    /**
     * Search engine fields of the categories of the shop, root and home categories left out.
     *
     * @return list<array{id: int, name: string, active: bool, meta_title: string, meta_description: string, link_rewrite: string, description: string, products: int}>
     */
    public function categorySeoRows(int $idShop, int $idLang, bool $active): array
    {
        $rows = $this->db->executeS(
            'SELECT c.id_category, c.active, cl.name, cl.meta_title, cl.meta_description, cl.link_rewrite, cl.description,'
            . ' (SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'category_product` cp INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps'
            . ' ON ps.id_product = cp.id_product AND ps.id_shop = ' . $idShop . ' AND ps.active = 1 WHERE cp.id_category = c.id_category) AS products'
            . ' FROM `' . _DB_PREFIX_ . 'category` c'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'category_shop` cs ON cs.id_category = c.id_category AND cs.id_shop = ' . $idShop
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'category_lang` cl ON cl.id_category = c.id_category AND cl.id_shop = ' . $idShop . ' AND cl.id_lang = ' . $idLang
            . ' WHERE c.id_parent <> 0 AND c.is_root_category = 0 AND c.active = ' . (int) $active
            . ' ORDER BY c.id_category'
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id_category'],
            'name' => (string) $row['name'],
            'active' => (bool) $row['active'],
            'meta_title' => (string) $row['meta_title'],
            'meta_description' => (string) $row['meta_description'],
            'link_rewrite' => (string) $row['link_rewrite'],
            'description' => (string) $row['description'],
            'products' => (int) $row['products'],
        ], is_array($rows) ? $rows : []);
    }

    /**
     * CMS pages of the shop with their search engine fields in one language.
     *
     * @return list<array{id: int, title: string, head_seo_title: string, meta_description: string, link_rewrite: string, content: string, active: bool, indexation: bool}>
     */
    public function cmsSeoRows(int $idShop, int $idLang): array
    {
        $rows = $this->db->executeS(
            'SELECT c.id_cms, c.active, c.indexation, cl.meta_title, cl.head_seo_title, cl.meta_description, cl.link_rewrite, cl.content'
            . ' FROM `' . _DB_PREFIX_ . 'cms` c'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'cms_shop` cs ON cs.id_cms = c.id_cms AND cs.id_shop = ' . $idShop
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'cms_lang` cl ON cl.id_cms = c.id_cms AND cl.id_shop = ' . $idShop . ' AND cl.id_lang = ' . $idLang
            . ' ORDER BY c.id_cms'
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id_cms'],
            'title' => (string) $row['meta_title'],
            'head_seo_title' => (string) $row['head_seo_title'],
            'meta_description' => (string) $row['meta_description'],
            'link_rewrite' => (string) $row['link_rewrite'],
            'content' => (string) $row['content'],
            'active' => (bool) $row['active'],
            'indexation' => (bool) $row['indexation'],
        ], is_array($rows) ? $rows : []);
    }

    /**
     * id_cms by role (ps_cms_role, filled by the legal compliance modules).
     *
     * @return array<string, int>
     */
    public function cmsRoles(): array
    {
        $roles = [];
        foreach ($this->db->executeS('SELECT name, id_cms FROM `' . _DB_PREFIX_ . 'cms_role` WHERE id_cms > 0') ?: [] as $row) {
            $roles[(string) $row['name']] = (int) $row['id_cms'];
        }

        return $roles;
    }

    /**
     * Brands of the shop with their texts in one language (brand texts are the same in every shop).
     *
     * @return list<array{id: int, name: string, active: bool, meta_title: string, meta_description: string, description: string, products: int}>
     */
    public function brandRows(int $idShop, int $idLang): array
    {
        $rows = $this->db->executeS(
            'SELECT m.id_manufacturer, m.name, m.active, ml.meta_title, ml.meta_description, ml.description,'
            . ' (SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'product` p INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON ps.id_product = p.id_product AND ps.id_shop = ' . $idShop
            . ' WHERE p.id_manufacturer = m.id_manufacturer) AS products'
            . ' FROM `' . _DB_PREFIX_ . 'manufacturer` m'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'manufacturer_shop` ms ON ms.id_manufacturer = m.id_manufacturer AND ms.id_shop = ' . $idShop
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'manufacturer_lang` ml ON ml.id_manufacturer = m.id_manufacturer AND ml.id_lang = ' . $idLang
            . ' ORDER BY m.name'
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id_manufacturer'],
            'name' => (string) $row['name'],
            'active' => (bool) $row['active'],
            'meta_title' => (string) $row['meta_title'],
            'meta_description' => (string) $row['meta_description'],
            'description' => (string) $row['description'],
            'products' => (int) $row['products'],
        ], is_array($rows) ? $rows : []);
    }

    /**
     * The displayed categories right under the home category of the shop, in their order.
     *
     * @return list<array{id: int, name: string, link_rewrite: string}>
     */
    public function mainCategories(int $idShop, int $idLang, int $limit): array
    {
        $rows = $this->db->executeS(
            'SELECT c.id_category, cl.name, cl.link_rewrite FROM `' . _DB_PREFIX_ . 'category` c'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'category_shop` cs ON cs.id_category = c.id_category AND cs.id_shop = ' . $idShop
            . ' INNER JOIN `' . _DB_PREFIX_ . 'category_lang` cl ON cl.id_category = c.id_category AND cl.id_shop = ' . $idShop . ' AND cl.id_lang = ' . $idLang
            . ' WHERE c.active = 1 AND c.id_parent = ' . $this->homeCategoryId($idShop)
            . ' ORDER BY cs.position, c.id_category LIMIT ' . $limit
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id_category'],
            'name' => (string) $row['name'],
            'link_rewrite' => (string) $row['link_rewrite'],
        ], is_array($rows) ? $rows : []);
    }

    /**
     * The first displayed product of the shop, a sample for the robots.txt checks.
     */
    public function sampleProductId(int $idShop): ?int
    {
        $id = (int) $this->db->getValue(
            'SELECT ps.id_product FROM `' . _DB_PREFIX_ . 'product_shop` ps INNER JOIN `' . _DB_PREFIX_ . 'product` p ON p.id_product = ps.id_product'
            . ' WHERE ps.id_shop = ' . $idShop . ' AND ps.active = 1 AND ps.visibility IN (\'both\', \'catalog\') AND p.state = 1 ORDER BY ps.id_product'
        );

        return 0 === $id ? null : $id;
    }

    /**
     * The first displayed category under the home category, a sample for the robots.txt checks.
     */
    public function sampleCategoryId(int $idShop): ?int
    {
        $id = (int) $this->db->getValue(
            'SELECT c.id_category FROM `' . _DB_PREFIX_ . 'category` c INNER JOIN `' . _DB_PREFIX_ . 'category_shop` cs ON cs.id_category = c.id_category AND cs.id_shop = ' . $idShop
            . ' WHERE c.active = 1 AND c.id_parent = ' . $this->homeCategoryId($idShop) . ' ORDER BY cs.position, c.id_category'
        );

        return 0 === $id ? null : $id;
    }

    /**
     * What the back office holds of one product of the shop, to compare with its printed structured data.
     *
     * @return array{id: int, name: string, reference: string, ean13: string, upc: string, isbn: string, mpn: string, brand: string, active: bool, condition: string}|null
     */
    public function productFacts(int $idShop, int $idLang, int $idProduct): ?array
    {
        $row = $this->db->getRow(
            'SELECT p.id_product, pl.name, p.reference, p.ean13, p.upc, p.isbn, p.mpn, ps.active, ps.`condition`, m.name AS brand'
            . ' FROM `' . _DB_PREFIX_ . 'product` p'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON ps.id_product = p.id_product AND ps.id_shop = ' . $idShop
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON pl.id_product = p.id_product AND pl.id_shop = ' . $idShop . ' AND pl.id_lang = ' . $idLang
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'manufacturer` m ON m.id_manufacturer = p.id_manufacturer'
            . ' WHERE p.id_product = ' . $idProduct
        );
        if (!is_array($row) || [] === $row) {
            return null;
        }

        return [
            'id' => (int) $row['id_product'],
            'name' => (string) $row['name'],
            'reference' => (string) $row['reference'],
            'ean13' => (string) $row['ean13'],
            'upc' => (string) $row['upc'],
            'isbn' => (string) $row['isbn'],
            'mpn' => (string) $row['mpn'],
            'brand' => (string) $row['brand'],
            'active' => (bool) $row['active'],
            'condition' => (string) $row['condition'],
        ];
    }

    /**
     * Whether a combination belongs to the product on this shop.
     */
    public function combinationBelongs(int $idProduct, int $idProductAttribute, int $idShop): bool
    {
        return (bool) $this->db->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'product_attribute_shop` WHERE id_product = ' . $idProduct
            . ' AND id_product_attribute = ' . $idProductAttribute . ' AND id_shop = ' . $idShop
        );
    }

    private function productFrom(int $idShop, int $idLang, bool $active): string
    {
        return ' FROM `' . _DB_PREFIX_ . 'product` p'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON ps.id_product = p.id_product AND ps.id_shop = ' . $idShop
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON pl.id_product = p.id_product AND pl.id_shop = ' . $idShop . ' AND pl.id_lang = ' . $idLang
            . ' WHERE p.state = 1 AND ps.active = ' . (int) $active;
    }

    private function shopGroupId(int $idShop): int
    {
        return (int) $this->db->getValue('SELECT id_shop_group FROM `' . _DB_PREFIX_ . 'shop` WHERE id_shop = ' . $idShop);
    }

    /**
     * @return array<int, int>
     */
    private function countBy(string $sql): array
    {
        $counts = [];
        foreach ($this->db->executeS($sql) ?: [] as $row) {
            $counts[(int) $row['id_product']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * @param mixed $rows
     *
     * @return array<string, true>
     */
    private static function keys($rows): array
    {
        $keys = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $keys[TextChecks::duplicateKey((string) $row['v'])] = true;
        }

        return $keys;
    }
}
