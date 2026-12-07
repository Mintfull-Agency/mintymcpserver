<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ShopAdmin;

use Db;
use Mintfull\MintyMcpServer\History\OwnSettings;

/**
 * Reads the main menu of ps_mainmenu where the module keeps it: the MOD_BLOCKTOPMENU_ITEMS
 * configuration of the shop (falling back to its group and the global value, as the module does)
 * and its custom links (tables linksmenutop and linksmenutop_lang, id_shop 0 or the shop).
 */
class MenuRepository
{
    public const MODULE = 'ps_mainmenu';
    public const ITEMS_KEY = OwnSettings::MAIN_MENU_ITEMS;

    /**
     * Where the name of each type of item is, and the table that ties it to a shop.
     * [table, key, name column, texts per shop and language, shop table]
     */
    private const OBJECTS = [
        'category' => ['category_lang', 'id_category', 'name', true, 'category_shop'],
        'product' => ['product_lang', 'id_product', 'name', true, 'product_shop'],
        'cms_page' => ['cms_lang', 'id_cms', 'meta_title', true, 'cms_shop'],
        'cms_category' => ['cms_category_lang', 'id_cms_category', 'name', true, 'cms_category_shop'],
        'brand' => ['manufacturer', 'id_manufacturer', 'name', false, 'manufacturer_shop'],
        'supplier' => ['supplier', 'id_supplier', 'name', false, 'supplier_shop'],
        'shop' => ['shop', 'id_shop', 'name', false, null],
    ];

    public function __construct(
        private readonly Db $db,
        private readonly ShopDirectory $shops,
    ) {
    }

    /**
     * Whether ps_mainmenu is installed and runs on the shop.
     */
    public function isAvailable(int $idShop): bool
    {
        return (bool) $this->db->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'module` m INNER JOIN `' . _DB_PREFIX_ . 'module_shop` ms ON ms.id_module = m.id_module'
            . " WHERE m.name = '" . self::MODULE . "' AND ms.id_shop = " . $idShop,
            false
        );
    }

    /**
     * @return list<string>
     */
    public function itemCodes(int $idShop): array
    {
        $stored = \Configuration::get(self::ITEMS_KEY, null, $this->shops->groupOf($idShop), $idShop);

        return MenuItems::split(is_string($stored) ? $stored : '');
    }

    /**
     * Names of the objects of one type on the shop, in the language.
     *
     * @param list<int> $ids
     *
     * @return array<int, string> name by id, objects missing from the shop left out
     */
    public function names(string $type, array $ids, int $idShop, int $idLang): array
    {
        if ([] === $ids || !isset(self::OBJECTS[$type])) {
            return [];
        }
        [$table, $key, $column, $perLanguage, $shopTable] = self::OBJECTS[$type];
        $in = implode(',', array_map('intval', $ids));
        $sql = 'SELECT t.`' . $key . '` AS id, t.`' . $column . '` AS name FROM `' . _DB_PREFIX_ . $table . '` t';
        if (null !== $shopTable) {
            $sql .= ' INNER JOIN `' . _DB_PREFIX_ . $shopTable . '` s ON s.`' . $key . '` = t.`' . $key . '` AND s.id_shop = ' . $idShop;
        }
        $sql .= ' WHERE t.`' . $key . '` IN (' . $in . ')';
        if ($perLanguage) {
            $sql .= ' AND t.id_lang = ' . $idLang . ' AND t.id_shop = ' . $idShop;
        }
        $names = [];
        foreach ($this->db->executeS($sql) ?: [] as $row) {
            $names[(int) $row['id']] = (string) $row['name'];
        }

        return $names;
    }

    /**
     * Whether the object exists on the shop (any object of a type without shop table).
     */
    public function exists(string $type, int $id, int $idShop): bool
    {
        if (!isset(self::OBJECTS[$type])) {
            return false;
        }
        [$table, $key, , , $shopTable] = self::OBJECTS[$type];
        $sql = null === $shopTable
            ? 'SELECT 1 FROM `' . _DB_PREFIX_ . $table . '` WHERE `' . $key . '` = ' . $id
            : 'SELECT 1 FROM `' . _DB_PREFIX_ . $shopTable . '` WHERE `' . $key . '` = ' . $id . ' AND id_shop = ' . $idShop;

        return (bool) $this->db->getValue($sql, false);
    }

    /**
     * Custom links the shop shows (its own and those of id_shop 0), with their texts on the shop.
     *
     * @return array<int, array{id: int, id_shop: int, new_window: bool, texts: array<int, array{label: string, url: string}>}>
     */
    public function customLinks(int $idShop): array
    {
        $links = [];
        $rows = $this->db->executeS(
            'SELECT id_linksmenutop, id_shop, new_window FROM `' . _DB_PREFIX_ . 'linksmenutop`'
            . ' WHERE id_shop IN (0, ' . $idShop . ') ORDER BY id_linksmenutop'
        );
        foreach ($rows ?: [] as $row) {
            $id = (int) $row['id_linksmenutop'];
            $links[$id] = ['id' => $id, 'id_shop' => (int) $row['id_shop'], 'new_window' => (bool) $row['new_window'], 'texts' => []];
        }
        if ([] === $links) {
            return [];
        }
        // The module reads the texts of the shop (ll.id_shop = shop), whatever the link's own id_shop.
        $texts = $this->db->executeS(
            'SELECT id_linksmenutop, id_lang, label, link FROM `' . _DB_PREFIX_ . 'linksmenutop_lang`'
            . ' WHERE id_shop = ' . $idShop . ' AND id_linksmenutop IN (' . implode(',', array_keys($links)) . ')'
        );
        foreach ($texts ?: [] as $row) {
            $links[(int) $row['id_linksmenutop']]['texts'][(int) $row['id_lang']] = ['label' => (string) $row['label'], 'url' => (string) $row['link']];
        }

        return $links;
    }
}
