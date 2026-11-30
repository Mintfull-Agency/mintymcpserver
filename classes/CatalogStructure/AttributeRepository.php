<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

/**
 * Reads attribute groups ("Size", "Color") and their values, on one shop.
 */
class AttributeRepository extends SqlReader
{
    /**
     * @return list<array{id_attribute_group: int, name: string, public_name: string, group_type: string, position: int, values_count: int}>
     */
    public function groups(int $idShop, int $idLang, ?string $query): array
    {
        $where = null === $query || '' === trim($query) ? '' : ' AND (agl.`name` LIKE ' . self::contains($query) . ' OR agl.`public_name` LIKE ' . self::contains($query) . ')';
        $rows = $this->rows(
            'SELECT ag.`id_attribute_group`, agl.`name`, agl.`public_name`, ag.`group_type`, ag.`position`,'
            . ' (SELECT COUNT(*) FROM ' . self::table('attribute') . ' a INNER JOIN ' . self::table('attribute_shop') . ' ats'
            . ' ON ats.`id_attribute` = a.`id_attribute` AND ats.`id_shop` = ' . $idShop . ' WHERE a.`id_attribute_group` = ag.`id_attribute_group`) AS values_count'
            . ' FROM ' . self::table('attribute_group') . ' ag'
            . ' INNER JOIN ' . self::table('attribute_group_shop') . ' ags ON ags.`id_attribute_group` = ag.`id_attribute_group` AND ags.`id_shop` = ' . $idShop
            . ' LEFT JOIN ' . self::table('attribute_group_lang') . ' agl ON agl.`id_attribute_group` = ag.`id_attribute_group` AND agl.`id_lang` = ' . $idLang
            . ' WHERE 1' . $where . ' ORDER BY ag.`position` ASC, ag.`id_attribute_group` ASC'
        );

        return array_map(static fn (array $row): array => [
            'id_attribute_group' => (int) $row['id_attribute_group'],
            'name' => (string) $row['name'],
            'public_name' => (string) $row['public_name'],
            'group_type' => (string) $row['group_type'],
            'position' => (int) $row['position'] + 1,
            'values_count' => (int) $row['values_count'],
        ], $rows);
    }

    /**
     * @return array{id_attribute_group: int, group_type: string, position: int}|null
     */
    public function group(int $idGroup): ?array
    {
        $row = $this->row('SELECT `id_attribute_group`, `group_type`, `position` FROM ' . self::table('attribute_group') . ' WHERE `id_attribute_group` = ' . $idGroup);

        return null === $row ? null : [
            'id_attribute_group' => (int) $row['id_attribute_group'],
            'group_type' => (string) $row['group_type'],
            'position' => (int) $row['position'],
        ];
    }

    /**
     * @return array<string, array<string, string>> [iso => [name, public_name]]
     */
    public function groupTexts(int $idGroup): array
    {
        return $this->translations('attribute_group_lang', 'id_attribute_group', [$idGroup], ['name', 'public_name'])[$idGroup] ?? [];
    }

    /**
     * Values of a group on the shop, in their order.
     *
     * @return list<array{id_attribute: int, name: string, color: string, position: int}>
     */
    public function values(int $idGroup, int $idShop, int $idLang, int $limit, int $offset): array
    {
        $rows = $this->rows(
            'SELECT a.`id_attribute`, al.`name`, a.`color`, a.`position` FROM ' . self::table('attribute') . ' a'
            . ' INNER JOIN ' . self::table('attribute_shop') . ' ats ON ats.`id_attribute` = a.`id_attribute` AND ats.`id_shop` = ' . $idShop
            . ' LEFT JOIN ' . self::table('attribute_lang') . ' al ON al.`id_attribute` = a.`id_attribute` AND al.`id_lang` = ' . $idLang
            . ' WHERE a.`id_attribute_group` = ' . $idGroup
            . ' ORDER BY a.`position` ASC, a.`id_attribute` ASC LIMIT ' . $offset . ', ' . $limit
        );

        return array_map(static fn (array $row): array => [
            'id_attribute' => (int) $row['id_attribute'],
            'name' => (string) $row['name'],
            'color' => (string) $row['color'],
            'position' => (int) $row['position'] + 1,
        ], $rows);
    }

    public function valuesCount(int $idGroup, int $idShop): int
    {
        return $this->count(
            'SELECT COUNT(*) FROM ' . self::table('attribute') . ' a'
            . ' INNER JOIN ' . self::table('attribute_shop') . ' ats ON ats.`id_attribute` = a.`id_attribute` AND ats.`id_shop` = ' . $idShop
            . ' WHERE a.`id_attribute_group` = ' . $idGroup
        );
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, array<string, array<string, string>>> [id => [iso => [name]]]
     */
    public function valueTexts(array $ids): array
    {
        return $this->translations('attribute_lang', 'id_attribute', $ids, ['name']);
    }

    /**
     * @return array{id_attribute: int, id_attribute_group: int, color: string, position: int}|null
     */
    public function value(int $idAttribute): ?array
    {
        $row = $this->row('SELECT `id_attribute`, `id_attribute_group`, `color`, `position` FROM ' . self::table('attribute') . ' WHERE `id_attribute` = ' . $idAttribute);

        return null === $row ? null : [
            'id_attribute' => (int) $row['id_attribute'],
            'id_attribute_group' => (int) $row['id_attribute_group'],
            'color' => (string) $row['color'],
            'position' => (int) $row['position'],
        ];
    }

    /**
     * Every group in its order (positions are shared by all shops), and those on the shop.
     *
     * @return array{all: list<int>, on_shop: list<int>}
     */
    public function groupOrder(int $idShop): array
    {
        return [
            'all' => $this->ids('SELECT `id_attribute_group` FROM ' . self::table('attribute_group') . ' ORDER BY `position`, `id_attribute_group`', 'id_attribute_group'),
            'on_shop' => $this->ids(
                'SELECT ag.`id_attribute_group` FROM ' . self::table('attribute_group') . ' ag INNER JOIN ' . self::table('attribute_group_shop') . ' s'
                . ' ON s.`id_attribute_group` = ag.`id_attribute_group` AND s.`id_shop` = ' . $idShop . ' ORDER BY ag.`position`, ag.`id_attribute_group`',
                'id_attribute_group'
            ),
        ];
    }

    /**
     * @return array{all: list<int>, on_shop: list<int>}
     */
    public function valueOrder(int $idGroup, int $idShop): array
    {
        return [
            'all' => $this->ids('SELECT `id_attribute` FROM ' . self::table('attribute') . ' WHERE `id_attribute_group` = ' . $idGroup . ' ORDER BY `position`, `id_attribute`', 'id_attribute'),
            'on_shop' => $this->ids(
                'SELECT a.`id_attribute` FROM ' . self::table('attribute') . ' a INNER JOIN ' . self::table('attribute_shop') . ' s'
                . ' ON s.`id_attribute` = a.`id_attribute` AND s.`id_shop` = ' . $idShop
                . ' WHERE a.`id_attribute_group` = ' . $idGroup . ' ORDER BY a.`position`, a.`id_attribute`',
                'id_attribute'
            ),
        ];
    }

    /**
     * Whether another value of the group already has this name in this language.
     */
    public function valueNameTaken(int $idGroup, string $name, int $idLang, int $exceptId = 0): ?int
    {
        $id = (int) $this->db->getValue(
            'SELECT a.`id_attribute` FROM ' . self::table('attribute') . ' a INNER JOIN ' . self::table('attribute_lang') . ' al'
            . ' ON al.`id_attribute` = a.`id_attribute` AND al.`id_lang` = ' . $idLang
            . ' WHERE a.`id_attribute_group` = ' . $idGroup . ' AND a.`id_attribute` <> ' . $exceptId
            . ' AND LOWER(TRIM(al.`name`)) = \'' . pSQL(mb_strtolower(trim($name))) . '\''
        );

        return $id > 0 ? $id : null;
    }

    /**
     * What deleting these values does to the combinations, on every shop: the combinations whose
     * every value goes are deleted, the others only lose a value.
     *
     * @param list<int> $attributeIds
     *
     * @return array{combinations_deleted: int, combinations_changed: int, products: int}
     */
    public function combinationImpact(array $attributeIds): array
    {
        if ([] === $attributeIds) {
            return ['combinations_deleted' => 0, 'combinations_changed' => 0, 'products' => 0];
        }
        $in = implode(',', array_map('intval', $attributeIds));
        $row = $this->row(
            'SELECT SUM(x.`all_go`) AS deleted, SUM(1 - x.`all_go`) AS changed, COUNT(DISTINCT x.`id_product`) AS products FROM ('
            . ' SELECT pac.`id_product_attribute`, pa.`id_product`, MIN(pac.`id_attribute` IN (' . $in . ')) AS all_go'
            . ' FROM ' . self::table('product_attribute_combination') . ' pac'
            . ' INNER JOIN ' . self::table('product_attribute') . ' pa ON pa.`id_product_attribute` = pac.`id_product_attribute`'
            // Only the combinations holding one of the values, found through the id_attribute index (not a scan of every combination).
            . ' WHERE pac.`id_product_attribute` IN (SELECT h.`id_product_attribute` FROM ' . self::table('product_attribute_combination') . ' h'
            . ' WHERE h.`id_attribute` IN (' . $in . '))'
            . ' GROUP BY pac.`id_product_attribute`, pa.`id_product`) x'
        );

        return [
            'combinations_deleted' => (int) ($row['deleted'] ?? 0),
            'combinations_changed' => (int) ($row['changed'] ?? 0),
            'products' => (int) ($row['products'] ?? 0),
        ];
    }

    /**
     * Shops holding a combination with one of these values: deleting the values deletes or changes
     * those combinations on every shop, whatever the shops of the values themselves.
     *
     * @param list<int> $attributeIds
     *
     * @return list<int>
     */
    public function combinationShops(array $attributeIds): array
    {
        if ([] === $attributeIds) {
            return [];
        }

        return $this->ids(
            'SELECT DISTINCT pas.`id_shop` FROM ' . self::table('product_attribute_combination') . ' pac'
            . ' INNER JOIN ' . self::table('product_attribute_shop') . ' pas ON pas.`id_product_attribute` = pac.`id_product_attribute`'
            . ' WHERE pac.`id_attribute` IN (' . implode(',', array_map('intval', $attributeIds)) . ') ORDER BY pas.`id_shop`',
            'id_shop'
        );
    }

    /**
     * Some products of the shop with a combination holding one of these values.
     *
     * @param list<int> $attributeIds
     *
     * @return list<array{id_product: int, name: string}>
     */
    public function productsUsing(array $attributeIds, int $idShop, int $idLang, int $limit): array
    {
        if ([] === $attributeIds) {
            return [];
        }
        $rows = $this->rows(
            'SELECT DISTINCT pa.`id_product`, pl.`name` FROM ' . self::table('product_attribute_combination') . ' pac'
            . ' INNER JOIN ' . self::table('product_attribute') . ' pa ON pa.`id_product_attribute` = pac.`id_product_attribute`'
            . ' INNER JOIN ' . self::table('product_shop') . ' ps ON ps.`id_product` = pa.`id_product` AND ps.`id_shop` = ' . $idShop
            . ' LEFT JOIN ' . self::table('product_lang') . ' pl ON pl.`id_product` = pa.`id_product` AND pl.`id_lang` = ' . $idLang . ' AND pl.`id_shop` = ' . $idShop
            . ' WHERE pac.`id_attribute` IN (' . implode(',', array_map('intval', $attributeIds)) . ')'
            . ' ORDER BY pa.`id_product` LIMIT ' . $limit
        );

        return array_map(static fn (array $row): array => ['id_product' => (int) $row['id_product'], 'name' => (string) $row['name']], $rows);
    }

    /**
     * @return list<int>
     */
    public function valueIds(int $idGroup): array
    {
        return $this->ids('SELECT `id_attribute` FROM ' . self::table('attribute') . ' WHERE `id_attribute_group` = ' . $idGroup, 'id_attribute');
    }

    /**
     * Catalog price rules with a condition on one of these values: the core leaves them, and they then match nothing.
     *
     * @param list<int> $attributeIds
     *
     * @return list<int>
     */
    public function priceRulesOn(array $attributeIds): array
    {
        return $this->priceRulesWithCondition('attribute', $attributeIds);
    }

    /**
     * Cart rules (any shop) restricted to products with one of these values, with their shops.
     *
     * @param list<int> $attributeIds
     *
     * @return list<array{id_cart_rule: int, name: string, shops: list<int>}>
     */
    public function cartRulesOn(array $attributeIds, int $idLang): array
    {
        return $this->cartRulesWithProductRule('attributes', $attributeIds, $idLang);
    }
}
