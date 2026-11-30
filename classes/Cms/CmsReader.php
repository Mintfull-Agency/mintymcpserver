<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Cms;

use Db;
use Mintfull\MintyMcpServer\Exception\NotFoundException;

/**
 * CMS pages and categories of a shop. Their category, position and status are shared by
 * every shop they belong to; their texts are per shop.
 */
class CmsReader
{
    // The CMS home ("Accueil"), on every shop; a page in it sits in no category.
    public const ROOT = 1;

    private const TABLES = [
        'page' => ['cms', 'id_cms', 'id_cms_category'],
        'category' => ['cms_category', 'id_cms_category', 'id_parent'],
    ];

    public function __construct(private readonly Db $db)
    {
    }

    /**
     * Categories of the shop, parents first, in their order.
     *
     * @return list<array{id: int, parent: int, name: string, link_rewrite: string, active: bool}>
     */
    public function categories(int $idShop, int $idLang): array
    {
        $rows = $this->db->executeS(
            'SELECT c.id_cms_category, c.id_parent, c.active, cl.name, cl.link_rewrite'
            . ' FROM `' . _DB_PREFIX_ . 'cms_category` c'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'cms_category_shop` cs ON cs.id_cms_category = c.id_cms_category AND cs.id_shop = ' . $idShop
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'cms_category_lang` cl ON cl.id_cms_category = c.id_cms_category AND cl.id_shop = ' . $idShop . ' AND cl.id_lang = ' . $idLang
            // The CMS home is on every shop, even one created without its association row.
            . ' WHERE cs.id_shop IS NOT NULL OR c.id_cms_category = ' . self::ROOT
            . ' ORDER BY c.level_depth, c.id_parent, c.position'
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id_cms_category'],
            'parent' => (int) $row['id_parent'],
            'name' => (string) $row['name'],
            'link_rewrite' => (string) $row['link_rewrite'],
            'active' => (bool) $row['active'],
        ], is_array($rows) ? $rows : []);
    }

    /**
     * Pages of the shop, by category and order.
     *
     * @return list<array{id: int, category: int, title: string, link_rewrite: string, active: bool, indexation: bool}>
     */
    public function pages(int $idShop, int $idLang): array
    {
        $rows = $this->db->executeS(
            'SELECT c.id_cms, c.id_cms_category, c.active, c.indexation, cl.meta_title, cl.link_rewrite'
            . ' FROM `' . _DB_PREFIX_ . 'cms` c'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'cms_shop` cs ON cs.id_cms = c.id_cms AND cs.id_shop = ' . $idShop
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'cms_lang` cl ON cl.id_cms = c.id_cms AND cl.id_shop = ' . $idShop . ' AND cl.id_lang = ' . $idLang
            . ' ORDER BY c.id_cms_category, c.position'
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id_cms'],
            'category' => (int) $row['id_cms_category'],
            'title' => (string) $row['meta_title'],
            'link_rewrite' => (string) $row['link_rewrite'],
            'active' => (bool) $row['active'],
            'indexation' => (bool) $row['indexation'],
        ], is_array($rows) ? $rows : []);
    }

    /**
     * Shared columns of a page or category of the shop; indexation for a page only.
     *
     * @return array{id: int, parent: int, active: bool, indexation?: bool}
     *
     * @throws NotFoundException when it is not on the shop
     */
    public function item(string $kind, int $idShop, int $id): array
    {
        [$table, $key, $parent] = self::TABLES[$kind];
        $onShop = 'category' === $kind && self::ROOT === $id
            ? ''
            : ' INNER JOIN `' . _DB_PREFIX_ . $table . '_shop` s ON s.`' . $key . '` = t.`' . $key . '` AND s.id_shop = ' . $idShop;
        $row = $this->db->executeS(
            'SELECT t.`' . $parent . '` AS parent, t.active' . ('page' === $kind ? ', t.indexation' : '') . ' FROM `' . _DB_PREFIX_ . $table . '` t'
            . $onShop
            . ' WHERE t.`' . $key . '` = ' . $id
        );
        if (!is_array($row) || [] === $row) {
            throw new NotFoundException(sprintf('No CMS %s %d on this shop: see cms_list.', $kind, $id), 'Find the right id with cms_list.');
        }

        $item = ['id' => $id, 'parent' => (int) $row[0]['parent'], 'active' => (bool) $row[0]['active']];
        if ('page' === $kind) {
            $item['indexation'] = (bool) $row[0]['indexation'];
        }

        return $item;
    }

    /**
     * Texts of a page or category of the shop in one language, by column.
     *
     * @return array<string, string>
     */
    public function texts(string $kind, int $idShop, int $id, int $idLang): array
    {
        [$table, $key] = self::TABLES[$kind];
        $row = $this->db->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . $table . '_lang` WHERE `' . $key . '` = ' . $id . ' AND id_shop = ' . $idShop . ' AND id_lang = ' . $idLang
        );
        $texts = is_array($row) && [] !== $row ? $row[0] : [];
        unset($texts[$key], $texts['id_shop'], $texts['id_lang']);

        return array_map('strval', $texts);
    }

    /**
     * The other shops a page or category belongs to.
     *
     * @return list<int>
     */
    public function otherShops(string $kind, int $id, int $idShop): array
    {
        [$table, $key] = self::TABLES[$kind];

        return array_map('intval', array_column($this->db->executeS(
            'SELECT id_shop FROM `' . _DB_PREFIX_ . $table . '_shop` WHERE `' . $key . '` = ' . $id . ' AND id_shop <> ' . $idShop . ' ORDER BY id_shop'
        ) ?: [], 'id_shop'));
    }

    /**
     * The other shops of every page (or category) of the shop, in one query.
     *
     * @return array<int, list<int>> other shops by id
     */
    public function otherShopsByItem(string $kind, int $idShop): array
    {
        [$table, $key] = self::TABLES[$kind];
        $others = [];
        foreach ($this->db->executeS(
            'SELECT o.`' . $key . '` AS id, o.id_shop FROM `' . _DB_PREFIX_ . $table . '_shop` o'
            . ' INNER JOIN `' . _DB_PREFIX_ . $table . '_shop` s ON s.`' . $key . '` = o.`' . $key . '` AND s.id_shop = ' . $idShop
            . ' WHERE o.id_shop <> ' . $idShop . ' ORDER BY o.id_shop'
        ) ?: [] as $row) {
            $others[(int) $row['id']][] = (int) $row['id_shop'];
        }

        return $others;
    }

    /**
     * Pages (or sub-categories) of a category, every shop included, in their order.
     *
     * @return list<int>
     */
    public function children(string $kind, int $idCategory): array
    {
        [$table, $key, $parent] = self::TABLES[$kind];

        return array_map('intval', array_column($this->db->executeS(
            'SELECT `' . $key . '` AS id FROM `' . _DB_PREFIX_ . $table . '` WHERE `' . $parent . '` = ' . $idCategory . ' ORDER BY position, `' . $key . '`'
        ) ?: [], 'id'));
    }

    /**
     * Those of the ids that belong to the shop, in the same order.
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    public function onShop(string $kind, array $ids, int $idShop): array
    {
        if ([] === $ids) {
            return [];
        }
        [$table, $key] = self::TABLES[$kind];
        $on = array_map('intval', array_column($this->db->executeS(
            'SELECT `' . $key . '` AS id FROM `' . _DB_PREFIX_ . $table . '_shop` WHERE id_shop = ' . $idShop . ' AND `' . $key . '` IN (' . implode(',', $ids) . ')'
        ) ?: [], 'id'));

        return array_values(array_filter($ids, static fn (int $id): bool => in_array($id, $on, true)));
    }

    /**
     * Shops among the given ones that a category is not on.
     *
     * @param list<int> $shopIds
     *
     * @return list<int> the shops it is missing from
     */
    public function categoryMissingFrom(int $idCategory, array $shopIds): array
    {
        if (self::ROOT === $idCategory || [] === $shopIds) {
            return [];
        }
        $on = array_map('intval', array_column($this->db->executeS(
            'SELECT id_shop FROM `' . _DB_PREFIX_ . 'cms_category_shop` WHERE id_cms_category = ' . $idCategory
        ) ?: [], 'id_shop'));

        return array_values(array_diff($shopIds, $on));
    }

    /**
     * A category and its ancestors, the root excluded.
     *
     * @return list<int>
     */
    public function ancestors(int $idCategory): array
    {
        $ancestors = [];
        while ($idCategory > self::ROOT && !in_array($idCategory, $ancestors, true)) {
            $ancestors[] = $idCategory;
            $idCategory = (int) $this->db->getValue('SELECT id_parent FROM `' . _DB_PREFIX_ . 'cms_category` WHERE id_cms_category = ' . $idCategory, false);
        }

        return $ancestors;
    }

    /**
     * Link blocks (ps_linklist, footer) of the shop that list the page.
     *
     * @return list<int>
     */
    public function linkBlocks(int $idPage, int $idShop): array
    {
        $blocks = [];
        foreach ($this->linkBlocksListing($idPage) as $block) {
            if (in_array($idShop, $block['shops'], true)) {
                $blocks[] = $block['id'];
            }
        }

        return $blocks;
    }

    /**
     * Link blocks (ps_linklist) of every shop that list the page, with their shops and raw content.
     *
     * @return list<array{id: int, shops: list<int>, content: string}>
     */
    public function linkBlocksListing(int $idPage): array
    {
        $table = _DB_PREFIX_ . 'link_block';
        if (!$this->db->executeS('SHOW TABLES LIKE "' . pSQL($table) . '_shop"')) {
            return [];
        }
        $blocks = [];
        foreach ($this->db->executeS(
            'SELECT b.id_link_block, b.content, GROUP_CONCAT(s.id_shop ORDER BY s.id_shop) AS shops FROM `' . $table . '` b'
            . ' INNER JOIN `' . $table . '_shop` s ON s.id_link_block = b.id_link_block'
            . ' GROUP BY b.id_link_block, b.content ORDER BY b.id_link_block'
        ) ?: [] as $row) {
            $content = (string) $row['content'];
            if (in_array($idPage, LinkBlockContent::pages($content), true)) {
                $blocks[] = [
                    'id' => (int) $row['id_link_block'],
                    'shops' => array_map('intval', explode(',', (string) $row['shops'])),
                    'content' => $content,
                ];
            }
        }

        return $blocks;
    }

    /**
     * Shops among the given ones whose terms of service (PS_CONDITIONS_CMS_ID) are the page.
     *
     * @param list<int> $shopIds
     *
     * @return list<int>
     */
    public function termsOfServiceShops(int $idPage, array $shopIds): array
    {
        return array_values(array_filter(
            $shopIds,
            static fn (int $idShop): bool => $idPage === (int) \Configuration::get('PS_CONDITIONS_CMS_ID', null, null, $idShop)
        ));
    }

    /**
     * Names of every shop, by id.
     *
     * @return array<int, string>
     */
    public function shopNames(): array
    {
        $names = [];
        foreach (\Shop::getShops(false) as $id => $shop) {
            $names[(int) $id] = (string) $shop['name'];
        }

        return $names;
    }
}
