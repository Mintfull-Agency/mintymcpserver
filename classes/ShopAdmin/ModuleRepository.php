<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ShopAdmin;

use Db;

/**
 * Installed modules as the database knows them: the installed version, whether each one runs on a
 * shop (a module_shop row), its hooks, and what makes it critical (payment or carrier module).
 */
class ModuleRepository
{
    /** Role slug of the "View" permission on a module: ROLE_MOD_MODULE_<NAME>_READ (Access::sluggifyModule). */
    private const VIEW_SLUG_PREFIX = 'ROLE_MOD_MODULE_';
    private const VIEW_SLUG_SUFFIX = '_READ';

    public function __construct(private readonly Db $db)
    {
    }

    /**
     * Every installed module, with its state on the shop, by technical name.
     *
     * @return list<array{id: int, name: string, version: string, active: bool}>
     */
    public function installed(int $idShop): array
    {
        $rows = $this->db->executeS(
            'SELECT m.id_module, m.name, m.version, ms.id_module AS on_shop FROM `' . _DB_PREFIX_ . 'module` m'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'module_shop` ms ON ms.id_module = m.id_module AND ms.id_shop = ' . $idShop
            . ' ORDER BY m.name'
        );

        return array_map([self::class, 'row'], is_array($rows) ? $rows : []);
    }

    /**
     * @return array{id: int, name: string, version: string, active: bool}|null null when not installed
     *
     * @throws \RuntimeException when the module table cannot be read
     */
    public function find(string $name, int $idShop): ?array
    {
        $row = $this->db->getRow(
            'SELECT m.id_module, m.name, m.version, ms.id_module AS on_shop FROM `' . _DB_PREFIX_ . 'module` m'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'module_shop` ms ON ms.id_module = m.id_module AND ms.id_shop = ' . $idShop
            . " WHERE m.name = '" . pSQL($name) . "'",
            false
        );
        // getRow() answers false for no row and, where PDO does not throw (PHP 7.4), for a failed query.
        if (false === $row && 0 !== (int) $this->db->getNumberError()) {
            throw new \RuntimeException('The module table could not be read: ' . $this->db->getMsgError());
        }

        return is_array($row) && [] !== $row ? self::row($row) : null;
    }

    /**
     * Shops the module runs on.
     *
     * @return list<int>
     */
    public function shopsWhereEnabled(int $idModule): array
    {
        $rows = $this->db->executeS('SELECT id_shop FROM `' . _DB_PREFIX_ . 'module_shop` WHERE id_module = ' . $idModule . ' ORDER BY id_shop');

        return array_map(static fn (array $row): int => (int) $row['id_shop'], is_array($rows) ? $rows : []);
    }

    /**
     * Hooks the module is attached to on the shop (Design > Positions), by hook name.
     *
     * @return list<array{hook: string, position: int}>
     */
    public function hooks(int $idModule, int $idShop): array
    {
        $rows = $this->db->executeS(
            'SELECT h.name, hm.position FROM `' . _DB_PREFIX_ . 'hook_module` hm'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'hook` h ON h.id_hook = hm.id_hook'
            . ' WHERE hm.id_module = ' . $idModule . ' AND hm.id_shop = ' . $idShop
            . ' ORDER BY h.name'
        );

        return array_map(
            static fn (array $row): array => ['hook' => (string) $row['name'], 'position' => (int) $row['position']],
            is_array($rows) ? $rows : []
        );
    }

    /**
     * Technical names, upper-cased as in their role slug, of the modules a profile may view in the
     * Module Manager (Team > Permissions > Modules, "View"): what Module::getPermissionStatic($id,
     * 'view') checks module by module, resolved in one query for a whole list.
     *
     * @return array<string, true> upper-cased module name => true
     */
    public function namesViewableByProfile(int $idProfile): array
    {
        $rows = $this->db->executeS(
            'SELECT ar.slug FROM `' . _DB_PREFIX_ . 'authorization_role` ar'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'module_access` ma ON ma.id_authorization_role = ar.id_authorization_role'
            . ' WHERE ma.id_profile = ' . $idProfile
            . " AND ar.slug LIKE '" . self::VIEW_SLUG_PREFIX . "%" . self::VIEW_SLUG_SUFFIX . "'"
        );
        $names = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $slug = (string) $row['slug'];
            if (str_starts_with($slug, self::VIEW_SLUG_PREFIX) && str_ends_with($slug, self::VIEW_SLUG_SUFFIX)) {
                $names[substr($slug, strlen(self::VIEW_SLUG_PREFIX), -strlen(self::VIEW_SLUG_SUFFIX))] = true;
            }
        }

        return $names;
    }

    /**
     * Modules that offer a payment method at checkout (hooked on paymentOptions on any shop).
     *
     * @return list<string>
     */
    public function paymentModules(): array
    {
        $rows = $this->db->executeS(
            'SELECT DISTINCT m.name FROM `' . _DB_PREFIX_ . 'module` m'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'hook_module` hm ON hm.id_module = m.id_module'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'hook` h ON h.id_hook = hm.id_hook'
            . " WHERE h.name = 'paymentOptions'"
        );

        return array_map(static fn (array $row): string => (string) $row['name'], is_array($rows) ? $rows : []);
    }

    /**
     * Modules that compute the price of an active carrier.
     *
     * @return list<string>
     */
    public function carrierModules(): array
    {
        $rows = $this->db->executeS(
            'SELECT DISTINCT external_module_name FROM `' . _DB_PREFIX_ . 'carrier`'
            . " WHERE is_module = 1 AND deleted = 0 AND active = 1 AND external_module_name <> ''"
        );

        return array_map(static fn (array $row): string => (string) $row['external_module_name'], is_array($rows) ? $rows : []);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{id: int, name: string, version: string, active: bool}
     */
    private static function row(array $row): array
    {
        return [
            'id' => (int) $row['id_module'],
            'name' => (string) $row['name'],
            'version' => (string) $row['version'],
            'active' => null !== $row['on_shop'] && (int) $row['on_shop'] > 0,
        ];
    }
}
