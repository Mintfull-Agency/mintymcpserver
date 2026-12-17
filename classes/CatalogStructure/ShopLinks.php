<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

/**
 * Which shops an object of the catalog structure belongs to (its "_shop" association table).
 */
class ShopLinks
{
    /** Tables with a "_shop" association, by object table: the primary key is "id_" + table. */
    public const TABLES = ['attribute_group', 'attribute', 'feature', 'manufacturer', 'supplier', 'tax_rules_group', 'group', 'product', 'product_attribute'];

    /** @var array<int, string>|null */
    private ?array $names = null;

    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * @return list<int>
     */
    public function shopsOf(string $table, int $id): array
    {
        $rows = $this->db->executeS(
            'SELECT `id_shop` FROM `' . _DB_PREFIX_ . self::table($table) . '_shop` WHERE `id_' . self::table($table) . '` = ' . (int) $id . ' ORDER BY `id_shop`'
        );

        return is_array($rows) ? array_values(array_map(static fn (array $row): int => (int) $row['id_shop'], $rows)) : [];
    }

    public function isOnShop(string $table, int $id, int $idShop): bool
    {
        return (bool) $this->db->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . self::table($table) . '_shop` WHERE `id_' . self::table($table) . '` = ' . (int) $id . ' AND `id_shop` = ' . (int) $idShop
        );
    }

    /**
     * Every shop of the installation, active or not.
     *
     * @return list<int>
     */
    public function allShopIds(): array
    {
        return array_keys($this->shopNames());
    }

    /**
     * @return array<int, string> shop name by id
     */
    public function shopNames(): array
    {
        if (null === $this->names) {
            $rows = $this->db->executeS('SELECT `id_shop`, `name` FROM `' . _DB_PREFIX_ . 'shop` WHERE `deleted` = 0 ORDER BY `id_shop`');
            $this->names = [];
            foreach (is_array($rows) ? $rows : [] as $row) {
                $this->names[(int) $row['id_shop']] = (string) $row['name'];
            }
        }

        return $this->names;
    }

    private static function table(string $table): string
    {
        if (!in_array($table, self::TABLES, true)) {
            throw new \InvalidArgumentException(sprintf('No shop association for "%s".', $table));
        }

        return bqSQL($table);
    }
}
