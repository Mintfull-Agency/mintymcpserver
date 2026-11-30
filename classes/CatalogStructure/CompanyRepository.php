<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

/**
 * Reads brands (manufacturers) and suppliers, which share their shape, on one shop.
 */
class CompanyRepository extends SqlReader
{
    public const MANUFACTURER = 'manufacturer';
    public const SUPPLIER = 'supplier';

    /**
     * @return array{id: int, name: string, active: bool, date_add: string, date_upd: string}|null
     */
    public function company(string $kind, int $id): ?array
    {
        $table = self::kind($kind);
        $row = $this->row('SELECT `id_' . $table . '` AS id, `name`, `active`, `date_add`, `date_upd` FROM ' . self::table($table) . ' WHERE `id_' . $table . '` = ' . $id);

        return null === $row ? null : [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'active' => (bool) $row['active'],
            'date_add' => (string) $row['date_add'],
            'date_upd' => (string) $row['date_upd'],
        ];
    }

    /**
     * @param list<string> $columns
     *
     * @return array<string, array<string, string>> [iso => [column => text]]
     */
    public function texts(string $kind, int $id, array $columns): array
    {
        $table = self::kind($kind);

        return $this->translations($table . '_lang', 'id_' . $table, [$id], $columns)[$id] ?? [];
    }

    /**
     * Another brand (or supplier) of that name, whatever its shops.
     */
    public function nameTaken(string $kind, string $name, int $exceptId = 0): ?int
    {
        $table = self::kind($kind);
        $id = (int) $this->db->getValue(
            'SELECT `id_' . $table . '` FROM ' . self::table($table) . ' WHERE LOWER(TRIM(`name`)) = \'' . pSQL(mb_strtolower(trim($name))) . '\''
            . ' AND `id_' . $table . '` <> ' . $exceptId
        );

        return $id > 0 ? $id : null;
    }

    /**
     * Suppliers of the shop.
     *
     * @return list<array{id_supplier: int, name: string, active: bool, products_count: int}>
     */
    public function suppliers(int $idShop, ?string $query, ?bool $active, int $limit, int $offset): array
    {
        $rows = $this->rows(
            'SELECT s.`id_supplier`, s.`name`, s.`active`,'
            . ' (SELECT COUNT(DISTINCT psu.`id_product`) FROM ' . self::table('product_supplier') . ' psu INNER JOIN ' . self::table('product_shop') . ' ps'
            . ' ON ps.`id_product` = psu.`id_product` AND ps.`id_shop` = ' . $idShop . ' WHERE psu.`id_supplier` = s.`id_supplier`) AS products_count'
            . $this->fromSuppliers($idShop, $query, $active)
            . ' ORDER BY s.`name` ASC LIMIT ' . $offset . ', ' . $limit
        );

        return array_map(static fn (array $row): array => [
            'id_supplier' => (int) $row['id_supplier'],
            'name' => (string) $row['name'],
            'active' => (bool) $row['active'],
            'products_count' => (int) $row['products_count'],
        ], $rows);
    }

    public function suppliersCount(int $idShop, ?string $query, ?bool $active): int
    {
        return $this->count('SELECT COUNT(*)' . $this->fromSuppliers($idShop, $query, $active));
    }

    /**
     * Products of the shop with this brand (or supplied by this supplier).
     */
    public function productsCount(string $kind, int $id, ?int $idShop): int
    {
        $shopJoin = null === $idShop ? '' : ' INNER JOIN ' . self::table('product_shop') . ' ps ON ps.`id_product` = p.`id_product` AND ps.`id_shop` = ' . $idShop;
        if (self::MANUFACTURER === self::kind($kind)) {
            return $this->count('SELECT COUNT(*) FROM ' . self::table('product') . ' p' . $shopJoin . ' WHERE p.`id_manufacturer` = ' . $id);
        }

        return $this->count(
            'SELECT COUNT(DISTINCT p.`id_product`) FROM ' . self::table('product_supplier') . ' p' . $shopJoin . ' WHERE p.`id_supplier` = ' . $id
        );
    }

    /**
     * Postal addresses of brands on the shop (brand addresses are professional, never a customer's).
     *
     * @return list<int>
     */
    public function brandAddressIds(int $idShop, ?int $idManufacturer, int $limit, int $offset): array
    {
        return $this->ids(
            'SELECT a.`id_address` FROM ' . self::table('address') . ' a'
            . ' INNER JOIN ' . self::table('manufacturer_shop') . ' ms ON ms.`id_manufacturer` = a.`id_manufacturer` AND ms.`id_shop` = ' . $idShop
            . ' WHERE a.`deleted` = 0 AND a.`id_manufacturer` > 0' . (null === $idManufacturer ? '' : ' AND a.`id_manufacturer` = ' . $idManufacturer)
            . ' ORDER BY a.`id_manufacturer`, a.`id_address` LIMIT ' . $offset . ', ' . $limit,
            'id_address'
        );
    }

    /**
     * The brand of a brand address, null when the address is not a live brand address.
     */
    public function brandOfAddress(int $idAddress): ?int
    {
        $id = (int) $this->db->getValue(
            'SELECT `id_manufacturer` FROM ' . self::table('address') . ' WHERE `id_address` = ' . $idAddress . ' AND `deleted` = 0 AND `id_manufacturer` > 0'
        );

        return $id > 0 ? $id : null;
    }

    /**
     * The address of a supplier (the back office keeps one per supplier), null when it has none.
     */
    public function supplierAddressId(int $idSupplier): ?int
    {
        $id = (int) $this->db->getValue(
            'SELECT `id_address` FROM ' . self::table('address') . ' WHERE `id_supplier` = ' . $idSupplier . ' AND `deleted` = 0 ORDER BY `id_address` DESC'
        );

        return $id > 0 ? $id : null;
    }

    /**
     * @return list<int>
     */
    public function priceRulesOn(string $kind, int $id): array
    {
        return $this->priceRulesWithCondition(self::kind($kind), [$id]);
    }

    /**
     * Cart rules (any shop) restricted to products of this brand or supplier, with their shops.
     *
     * @return list<array{id_cart_rule: int, name: string, shops: list<int>}>
     */
    public function cartRulesOn(string $kind, int $id, int $idLang): array
    {
        return $this->cartRulesWithProductRule(self::kind($kind) . 's', [$id], $idLang);
    }

    private function fromSuppliers(int $idShop, ?string $query, ?bool $active): string
    {
        return ' FROM ' . self::table('supplier') . ' s'
            . ' INNER JOIN ' . self::table('supplier_shop') . ' ss ON ss.`id_supplier` = s.`id_supplier` AND ss.`id_shop` = ' . $idShop
            . ' WHERE 1'
            . (null === $query || '' === trim($query) ? '' : ' AND s.`name` LIKE ' . self::contains($query))
            . (null === $active ? '' : ' AND s.`active` = ' . (int) $active);
    }

    private static function kind(string $kind): string
    {
        if (self::MANUFACTURER !== $kind && self::SUPPLIER !== $kind) {
            throw new \InvalidArgumentException(sprintf('Unknown company kind "%s".', $kind));
        }

        return $kind;
    }
}
