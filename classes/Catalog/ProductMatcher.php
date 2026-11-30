<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Db;

/**
 * Finds the products of a shop behind ids, references or EAN13 codes, in bulk. A code
 * shared by several products is ambiguous and matches none of them.
 *
 * The keys are compared by MySQL itself, with the column's collation (case-insensitive, as
 * the back office search): the given keys are joined as a derived table, so every result is
 * returned under the key exactly as given, and "ABC-12" and "abc-12" in the catalogue are
 * both found (ambiguous) for the key "abc-12".
 */
class ProductMatcher
{
    /**
     * @param list<string> $keys
     *
     * @return array<string, list<int>> product ids by key as given, only for the keys found
     */
    public function match(int $idShop, string $by, array $keys): array
    {
        $keys = array_values(array_unique($keys));
        if ([] === $keys) {
            return [];
        }
        $shop = ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON ps.id_product = %s.id_product AND ps.id_shop = ' . $idShop;
        $given = self::derivedTable($keys);
        $sql = match ($by) {
            'product_id' => 'SELECT p.id_product AS k, p.id_product FROM `' . _DB_PREFIX_ . 'product` p' . sprintf($shop, 'p')
                . ' WHERE p.id_product IN (' . implode(',', array_map('intval', $keys)) . ')',
            'reference' => 'SELECT g.k, p.id_product FROM ' . $given . ' INNER JOIN `' . _DB_PREFIX_ . 'product` p ON p.reference = g.k'
                . $this->collate('product', 'reference') . sprintf($shop, 'p'),
            // A combination EAN points to its product: the scores belong to the product.
            'ean13' => 'SELECT g.k, p.id_product FROM ' . $given . ' INNER JOIN `' . _DB_PREFIX_ . 'product` p ON p.ean13 = g.k'
                . $this->collate('product', 'ean13') . sprintf($shop, 'p')
                . ' UNION SELECT g.k, pa.id_product FROM ' . $given . ' INNER JOIN `' . _DB_PREFIX_ . 'product_attribute` pa ON pa.ean13 = g.k'
                . $this->collate('product_attribute', 'ean13') . sprintf($shop, 'pa'),
            default => throw new \InvalidArgumentException(sprintf('Unknown product key "%s".', $by)),
        };
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($sql);

        return self::group(is_array($rows) ? array_values($rows) : []);
    }

    /**
     * The given keys take the connection's collation, which may differ from the column's (MySQL 8
     * defaults to utf8mb4_0900_ai_ci): forcing the column's one avoids an "illegal mix of collations".
     */
    private function collate(string $table, string $column): string
    {
        $collation = Db::getInstance(_PS_USE_SQL_SLAVE_)->getValue(
            'SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
            . ' AND TABLE_NAME = "' . pSQL(_DB_PREFIX_ . $table) . '" AND COLUMN_NAME = "' . pSQL($column) . '"',
            false
        );

        return is_string($collation) && 1 === preg_match('/^[a-z0-9_]+$/', $collation) ? ' COLLATE ' . $collation : '';
    }

    /**
     * The keys as a derived table g(k): SELECT "a" AS k UNION ALL SELECT "b"...
     *
     * @param list<string> $keys
     */
    public static function derivedTable(array $keys): string
    {
        $selects = [];
        foreach ($keys as $i => $key) {
            $selects[] = 'SELECT "' . pSQL($key) . '"' . (0 === $i ? ' AS k' : '');
        }

        return '(' . implode(' UNION ALL ', $selects) . ') g';
    }

    /**
     * @param list<array<string, mixed>> $rows each {k, id_product}
     *
     * @return array<string, list<int>>
     */
    public static function group(array $rows): array
    {
        $found = [];
        foreach ($rows as $row) {
            $found[(string) $row['k']][] = (int) $row['id_product'];
        }

        return array_map(static fn (array $ids): array => array_values(array_unique($ids)), $found);
    }
}
