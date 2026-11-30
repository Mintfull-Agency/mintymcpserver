<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ShopAdmin;

use Db;

/**
 * The shops of the installation, for the settings shared by several of them.
 */
class ShopDirectory
{
    public function __construct(private readonly Db $db)
    {
    }

    /**
     * @return array<int, string> name by shop id, deleted shops left out
     */
    public function names(): array
    {
        $rows = $this->db->executeS('SELECT id_shop, name FROM `' . _DB_PREFIX_ . 'shop` WHERE deleted = 0 ORDER BY id_shop');
        $shops = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $shops[(int) $row['id_shop']] = (string) $row['name'];
        }

        return $shops;
    }

    public function groupOf(int $idShop): int
    {
        return (int) $this->db->getValue('SELECT id_shop_group FROM `' . _DB_PREFIX_ . 'shop` WHERE id_shop = ' . $idShop, false);
    }
}
