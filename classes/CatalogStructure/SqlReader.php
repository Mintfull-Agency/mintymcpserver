<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

/**
 * Read helpers shared by the repositories of the catalog structure.
 */
abstract class SqlReader
{
    public function __construct(protected readonly \Db $db)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function rows(string $sql): array
    {
        $rows = $this->db->executeS($sql);

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function row(string $sql): ?array
    {
        $row = $this->db->getRow($sql);

        return is_array($row) && [] !== $row ? $row : null;
    }

    protected function count(string $sql): int
    {
        return (int) $this->db->getValue($sql);
    }

    /**
     * @return list<int>
     */
    protected function ids(string $sql, string $column): array
    {
        return array_values(array_map(static fn (array $row): int => (int) $row[$column], $this->rows($sql)));
    }

    protected static function table(string $name): string
    {
        return '`' . _DB_PREFIX_ . $name . '`';
    }

    /**
     * LIKE pattern for a "contains" filter, with its wildcards escaped.
     */
    protected static function contains(string $text): string
    {
        return '\'%' . pSQL(addcslashes(trim($text), '%_\\')) . '%\'';
    }

    /**
     * Catalog price rules (any shop) with a condition of this type on one of these ids.
     *
     * @param list<int> $values
     *
     * @return list<int>
     */
    protected function priceRulesWithCondition(string $type, array $values): array
    {
        if ([] === $values) {
            return [];
        }

        return $this->ids(
            'SELECT DISTINCT g.`id_specific_price_rule` FROM ' . self::table('specific_price_rule_condition') . ' c'
            . ' INNER JOIN ' . self::table('specific_price_rule_condition_group') . ' g'
            . ' ON g.`id_specific_price_rule_condition_group` = c.`id_specific_price_rule_condition_group`'
            . ' WHERE c.`type` = \'' . pSQL($type) . '\' AND c.`value` IN (\'' . implode('\',\'', array_map('intval', $values)) . '\')'
            . ' ORDER BY g.`id_specific_price_rule`',
            'id_specific_price_rule'
        );
    }

    /**
     * Cart rules (any shop) with a product restriction of this type on one of these ids, and the
     * shops they apply to (every shop when they are not restricted to some). Deleting such an
     * object makes CartRule::cleanProductRuleIntegrity() strip that restriction from every one of
     * them, whatever their shops: the voucher then applies to more products, or to any product.
     *
     * @param string $type cart_rule_product_rule type: manufacturers, suppliers or attributes
     * @param list<int> $ids
     *
     * @return list<array{id_cart_rule: int, name: string, shops: list<int>}>
     */
    protected function cartRulesWithProductRule(string $type, array $ids, int $idLang): array
    {
        if ([] === $ids) {
            return [];
        }
        $rules = $this->rows(
            'SELECT DISTINCT cr.`id_cart_rule`, cr.`shop_restriction`, crl.`name`'
            . ' FROM ' . self::table('cart_rule_product_rule_value') . ' v'
            . ' INNER JOIN ' . self::table('cart_rule_product_rule') . ' r ON r.`id_product_rule` = v.`id_product_rule`'
            . ' INNER JOIN ' . self::table('cart_rule_product_rule_group') . ' g ON g.`id_product_rule_group` = r.`id_product_rule_group`'
            . ' INNER JOIN ' . self::table('cart_rule') . ' cr ON cr.`id_cart_rule` = g.`id_cart_rule`'
            . ' LEFT JOIN ' . self::table('cart_rule_lang') . ' crl ON crl.`id_cart_rule` = cr.`id_cart_rule` AND crl.`id_lang` = ' . $idLang
            . ' WHERE r.`type` = \'' . pSQL($type) . '\' AND v.`id_item` IN (' . implode(',', array_map('intval', $ids)) . ')'
            . ' ORDER BY cr.`id_cart_rule`'
        );
        if ([] === $rules) {
            return [];
        }
        $restricted = [];
        foreach ($this->rows(
            'SELECT `id_cart_rule`, `id_shop` FROM ' . self::table('cart_rule_shop')
            . ' WHERE `id_cart_rule` IN (' . implode(',', array_map(static fn (array $rule): int => (int) $rule['id_cart_rule'], $rules)) . ')'
            . ' ORDER BY `id_shop`'
        ) as $row) {
            $restricted[(int) $row['id_cart_rule']][] = (int) $row['id_shop'];
        }
        $allShops = null;

        $result = [];
        foreach ($rules as $rule) {
            $id = (int) $rule['id_cart_rule'];
            if ((bool) $rule['shop_restriction']) {
                $shops = $restricted[$id] ?? [];
            } else {
                $allShops ??= $this->ids('SELECT `id_shop` FROM ' . self::table('shop') . ' WHERE `deleted` = 0 ORDER BY `id_shop`', 'id_shop');
                $shops = $allShops;
            }
            $result[] = ['id_cart_rule' => $id, 'name' => (string) ($rule['name'] ?? ''), 'shops' => $shops];
        }

        return $result;
    }

    /**
     * Texts of a multilingual table, by id then language ISO code.
     *
     * @param list<int> $ids
     * @param list<string> $columns
     *
     * @return array<int, array<string, array<string, string>>> [id => [iso => [column => text]]]
     */
    protected function translations(string $langTable, string $key, array $ids, array $columns): array
    {
        if ([] === $ids) {
            return [];
        }
        $select = implode(', ', array_map(static fn (string $column): string => 't.`' . bqSQL($column) . '`', $columns));
        $rows = $this->rows(
            'SELECT t.`' . bqSQL($key) . '` AS id, l.`iso_code`, ' . $select
            . ' FROM ' . self::table($langTable) . ' t INNER JOIN ' . self::table('lang') . ' l ON l.`id_lang` = t.`id_lang`'
            . ' WHERE t.`' . bqSQL($key) . '` IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY l.`id_lang`'
        );
        $result = [];
        foreach ($rows as $row) {
            foreach ($columns as $column) {
                $result[(int) $row['id']][(string) $row['iso_code']][$column] = (string) $row[$column];
            }
        }

        return $result;
    }
}
