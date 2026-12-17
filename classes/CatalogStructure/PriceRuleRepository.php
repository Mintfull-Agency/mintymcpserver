<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

/**
 * Reads catalog price rules (Catalog > Discounts > Catalog price rules) and checks their conditions.
 */
class PriceRuleRepository extends SqlReader
{
    public const CONDITION_TYPES = ['category', 'manufacturer', 'supplier', 'attribute', 'feature'];
    private const NULL_DATE = '0000-00-00 00:00:00';

    /**
     * Rules of the shop and those of every shop (id_shop 0).
     *
     * @return list<array<string, mixed>>
     */
    public function rules(int $idShop, ?string $query, bool $currentOnly, int $limit, int $offset): array
    {
        return array_map([self::class, 'present'], $this->rows(
            'SELECT *' . $this->from($idShop, $query, $currentOnly) . ' ORDER BY `id_specific_price_rule` LIMIT ' . $offset . ', ' . $limit
        ));
    }

    public function rulesCount(int $idShop, ?string $query, bool $currentOnly): int
    {
        return $this->count('SELECT COUNT(*)' . $this->from($idShop, $query, $currentOnly));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function rule(int $idRule): ?array
    {
        $row = $this->row('SELECT * FROM ' . self::table('specific_price_rule') . ' WHERE `id_specific_price_rule` = ' . $idRule);

        return null === $row ? null : self::present($row);
    }

    /**
     * Conditions of the rules: a list of groups (any group may match), each a list of conditions (all must match).
     *
     * @param list<int> $ruleIds
     *
     * @return array<int, list<list<array{type: string, id: int}>>> by rule id
     */
    public function conditions(array $ruleIds): array
    {
        if ([] === $ruleIds) {
            return [];
        }
        $rows = $this->rows(
            'SELECT g.`id_specific_price_rule`, g.`id_specific_price_rule_condition_group` AS id_group, c.`type`, c.`value`'
            . ' FROM ' . self::table('specific_price_rule_condition_group') . ' g'
            . ' INNER JOIN ' . self::table('specific_price_rule_condition') . ' c ON c.`id_specific_price_rule_condition_group` = g.`id_specific_price_rule_condition_group`'
            . ' WHERE g.`id_specific_price_rule` IN (' . implode(',', array_map('intval', $ruleIds)) . ')'
            . ' ORDER BY g.`id_specific_price_rule_condition_group`, c.`id_specific_price_rule_condition`'
        );
        $groups = [];
        foreach ($rows as $row) {
            $groups[(int) $row['id_specific_price_rule']][(int) $row['id_group']][] = ['type' => (string) $row['type'], 'id' => (int) $row['value']];
        }

        return array_map(static fn (array $byGroup): array => array_values($byGroup), $groups);
    }

    /**
     * Name of the target of a condition, in a language ("Size: XL" for an attribute value).
     */
    public function conditionName(string $type, int $id, int $idLang): string
    {
        $sql = match ($type) {
            'category' => 'SELECT `name` FROM ' . self::table('category_lang') . ' WHERE `id_category` = ' . $id . ' AND `id_lang` = ' . $idLang,
            'manufacturer' => 'SELECT `name` FROM ' . self::table('manufacturer') . ' WHERE `id_manufacturer` = ' . $id,
            'supplier' => 'SELECT `name` FROM ' . self::table('supplier') . ' WHERE `id_supplier` = ' . $id,
            'attribute' => 'SELECT CONCAT(agl.`name`, \': \', al.`name`) FROM ' . self::table('attribute') . ' a'
                . ' LEFT JOIN ' . self::table('attribute_lang') . ' al ON al.`id_attribute` = a.`id_attribute` AND al.`id_lang` = ' . $idLang
                . ' LEFT JOIN ' . self::table('attribute_group_lang') . ' agl ON agl.`id_attribute_group` = a.`id_attribute_group` AND agl.`id_lang` = ' . $idLang
                . ' WHERE a.`id_attribute` = ' . $id,
            'feature' => 'SELECT CONCAT(fl.`name`, \': \', fvl.`value`) FROM ' . self::table('feature_value') . ' fv'
                . ' LEFT JOIN ' . self::table('feature_value_lang') . ' fvl ON fvl.`id_feature_value` = fv.`id_feature_value` AND fvl.`id_lang` = ' . $idLang
                . ' LEFT JOIN ' . self::table('feature_lang') . ' fl ON fl.`id_feature` = fv.`id_feature` AND fl.`id_lang` = ' . $idLang
                . ' WHERE fv.`id_feature_value` = ' . $id,
            default => null,
        };

        return null === $sql ? '' : (string) $this->db->getValue($sql);
    }

    /**
     * Whether the target of a condition exists on the shop.
     */
    public function conditionTargetExists(string $type, int $id, int $idShop): bool
    {
        $sql = match ($type) {
            'category' => 'SELECT 1 FROM ' . self::table('category_shop') . ' WHERE `id_category` = ' . $id . ' AND `id_shop` = ' . $idShop,
            'manufacturer' => 'SELECT 1 FROM ' . self::table('manufacturer_shop') . ' WHERE `id_manufacturer` = ' . $id . ' AND `id_shop` = ' . $idShop,
            'supplier' => 'SELECT 1 FROM ' . self::table('supplier_shop') . ' WHERE `id_supplier` = ' . $id . ' AND `id_shop` = ' . $idShop,
            'attribute' => 'SELECT 1 FROM ' . self::table('attribute_shop') . ' WHERE `id_attribute` = ' . $id . ' AND `id_shop` = ' . $idShop,
            'feature' => 'SELECT 1 FROM ' . self::table('feature_value') . ' fv INNER JOIN ' . self::table('feature_shop') . ' fs'
                . ' ON fs.`id_feature` = fv.`id_feature` AND fs.`id_shop` = ' . $idShop . ' WHERE fv.`id_feature_value` = ' . $id,
            default => null,
        };

        return null !== $sql && (bool) $this->db->getValue($sql);
    }

    /**
     * A currency of the shop by ISO code, null when the shop has none.
     */
    public function currencyId(string $iso, int $idShop): ?int
    {
        $id = (int) $this->db->getValue(
            'SELECT c.`id_currency` FROM ' . self::table('currency') . ' c INNER JOIN ' . self::table('currency_shop') . ' cs'
            . ' ON cs.`id_currency` = c.`id_currency` AND cs.`id_shop` = ' . $idShop
            . ' WHERE c.`deleted` = 0 AND c.`iso_code` = \'' . pSQL(strtoupper(trim($iso))) . '\''
        );

        return $id > 0 ? $id : null;
    }

    public function countryId(string $iso): ?int
    {
        $id = (int) $this->db->getValue('SELECT `id_country` FROM ' . self::table('country') . ' WHERE `iso_code` = \'' . pSQL(strtoupper(trim($iso))) . '\'');

        return $id > 0 ? $id : null;
    }

    public function groupOnShop(int $idGroup, int $idShop): bool
    {
        return (bool) $this->db->getValue('SELECT 1 FROM ' . self::table('group_shop') . ' WHERE `id_group` = ' . $idGroup . ' AND `id_shop` = ' . $idShop);
    }

    /**
     * Products of the shop the conditions pick: an estimate made before the rule is written (an attribute
     * condition counts the product of any combination holding the value).
     *
     * @param list<list<array{type: string, id: int}>> $conditionGroups
     */
    public function productsMatching(array $conditionGroups, int $idShop): int
    {
        return $this->count('SELECT COUNT(*)' . self::selection($conditionGroups, $idShop));
    }

    /**
     * The largest discount, in percent of the regular price, the reduction of a rule gives among the
     * products the conditions pick on the shop, combination by combination (product_shop price plus the
     * impact of the combination, tax excluded, default currency), prices at 0 left out; null when nothing
     * priced is picked. One aggregated query.
     *
     * As the core: an attribute condition picks combinations, whose price the fixed price replaces;
     * otherwise the rule is on the whole product and the impact of each combination is added to it.
     * Groups of both kinds: the lower of the two results.
     *
     * @param list<list<array{type: string, id: int}>> $conditionGroups
     * @param float|null $fixedPrice null when the rule keeps the product price
     */
    public function highestDiscount(array $conditionGroups, int $idShop, ?float $fixedPrice, float $amount, float $percent): ?float
    {
        $regular = '(ps.`price` + IFNULL(pas.`price`, 0))';
        $base = $regular;
        if (null !== $fixedPrice) {
            $fixed = self::decimal($fixedPrice);
            $withImpact = '(' . $fixed . ' + IFNULL(pas.`price`, 0))';
            $groups = array_filter($conditionGroups);
            $onCombinations = count(array_filter($groups, static fn (array $group): bool => in_array('attribute', array_column($group, 'type'), true)));
            $base = match (true) {
                0 === $onCombinations => $withImpact,
                count($groups) === $onCombinations => $fixed,
                default => 'LEAST(' . $fixed . ', ' . $withImpact . ')',
            };
        }
        $final = 'GREATEST(' . $base . ' * ' . self::decimal(1 - $percent / 100) . ' - ' . self::decimal($amount) . ', 0)';
        $row = $this->row('SELECT MAX((1 - ' . $final . ' / ' . $regular . ') * 100) AS discount' . self::pricedSelection($conditionGroups, $idShop));

        return null === $row || null === $row['discount'] ? null : max(0.0, (float) $row['discount']);
    }

    /**
     * Tax rules groups of the priced products the conditions pick on the shop.
     *
     * @param list<list<array{type: string, id: int}>> $conditionGroups
     *
     * @return list<int>
     */
    public function taxRulesGroups(array $conditionGroups, int $idShop): array
    {
        return array_map(
            static fn (array $row): int => (int) $row['id_tax_rules_group'],
            $this->rows('SELECT DISTINCT ps.`id_tax_rules_group`' . self::pricedSelection($conditionGroups, $idShop))
        );
    }

    /**
     * Units of $idCurrency for one unit of the default currency of the shop (1 for it, and for
     * "every currency"); null when the currency has no rate on the shop.
     */
    public function conversionRate(int $idCurrency, int $idShop): ?float
    {
        if ($idCurrency <= 0 || $idCurrency === (int) \Configuration::get('PS_CURRENCY_DEFAULT', null, null, $idShop)) {
            return 1.0;
        }
        $rate = (float) $this->db->getValue(
            'SELECT `conversion_rate` FROM ' . self::table('currency_shop') . ' WHERE `id_currency` = ' . $idCurrency . ' AND `id_shop` = ' . $idShop
        );

        return $rate > 0 ? $rate : null;
    }

    /**
     * FROM and WHERE of the products of the shop the condition groups pick (every product without group).
     *
     * @param list<list<array{type: string, id: int}>> $conditionGroups
     */
    private static function selection(array $conditionGroups, int $idShop): string
    {
        $or = self::conditionClauses($conditionGroups);

        return ' FROM ' . self::table('product') . ' p'
            . ' INNER JOIN ' . self::table('product_shop') . ' ps ON ps.`id_product` = p.`id_product` AND ps.`id_shop` = ' . $idShop
            . ([] === $or ? '' : ' WHERE (' . implode(' OR ', $or) . ')');
    }

    /**
     * FROM and WHERE of the combinations (the product itself when it has none) the condition groups
     * pick on the shop, those at 0 left out.
     *
     * @param list<list<array{type: string, id: int}>> $conditionGroups
     */
    private static function pricedSelection(array $conditionGroups, int $idShop): string
    {
        $or = self::conditionClauses($conditionGroups, true);

        return ' FROM ' . self::table('product') . ' p'
            . ' INNER JOIN ' . self::table('product_shop') . ' ps ON ps.`id_product` = p.`id_product` AND ps.`id_shop` = ' . $idShop
            . ' LEFT JOIN ' . self::table('product_attribute_shop') . ' pas ON pas.`id_product` = p.`id_product` AND pas.`id_shop` = ' . $idShop
            . ' WHERE ps.`price` + IFNULL(pas.`price`, 0) > 0' . ([] === $or ? '' : ' AND (' . implode(' OR ', $or) . ')');
    }

    private static function decimal(float $value): string
    {
        return sprintf('%.6F', $value);
    }

    /**
     * @param list<list<array{type: string, id: int}>> $conditionGroups
     * @param bool $byCombination an attribute condition tests the combination "pas", not the product as a whole
     *
     * @return list<string>
     */
    private static function conditionClauses(array $conditionGroups, bool $byCombination = false): array
    {
        $or = [];
        foreach ($conditionGroups as $group) {
            $and = array_map(static fn (array $condition): string => self::conditionSql($condition, $byCombination), $group);
            if ([] !== $and) {
                $or[] = '(' . implode(' AND ', $and) . ')';
            }
        }

        return $or;
    }

    /**
     * Products the rule gives a specific price to now; a rule without condition holds one row for every product.
     */
    public function productsApplied(int $idRule, int $idShop): int
    {
        $all = (bool) $this->db->getValue(
            'SELECT 1 FROM ' . self::table('specific_price') . ' WHERE `id_specific_price_rule` = ' . $idRule . ' AND `id_product` = 0'
        );
        if ($all) {
            return $this->productsMatching([], $idShop);
        }

        return $this->count('SELECT COUNT(DISTINCT `id_product`) FROM ' . self::table('specific_price') . ' WHERE `id_specific_price_rule` = ' . $idRule);
    }

    /**
     * @param array{type: string, id: int} $condition
     */
    private static function conditionSql(array $condition, bool $byCombination): string
    {
        $id = (int) $condition['id'];
        if ($byCombination && 'attribute' === $condition['type']) {
            return 'EXISTS (SELECT 1 FROM ' . self::table('product_attribute_combination') . ' y'
                . ' WHERE y.`id_product_attribute` = pas.`id_product_attribute` AND y.`id_attribute` = ' . $id . ')';
        }

        return match ($condition['type']) {
            'category' => 'EXISTS (SELECT 1 FROM ' . self::table('category_product') . ' x WHERE x.`id_product` = p.`id_product` AND x.`id_category` = ' . $id . ')',
            'manufacturer' => 'p.`id_manufacturer` = ' . $id,
            'supplier' => 'EXISTS (SELECT 1 FROM ' . self::table('product_supplier') . ' x WHERE x.`id_product` = p.`id_product` AND x.`id_supplier` = ' . $id . ')',
            'feature' => 'EXISTS (SELECT 1 FROM ' . self::table('feature_product') . ' x WHERE x.`id_product` = p.`id_product` AND x.`id_feature_value` = ' . $id . ')',
            'attribute' => 'EXISTS (SELECT 1 FROM ' . self::table('product_attribute') . ' x INNER JOIN ' . self::table('product_attribute_combination') . ' y'
                . ' ON y.`id_product_attribute` = x.`id_product_attribute` WHERE x.`id_product` = p.`id_product` AND y.`id_attribute` = ' . $id . ')',
            default => '0',
        };
    }

    private function from(int $idShop, ?string $query, bool $currentOnly): string
    {
        $where = ' WHERE `id_shop` IN (0, ' . $idShop . ')';
        if (null !== $query && '' !== trim($query)) {
            $where .= ' AND `name` LIKE ' . self::contains($query);
        }
        if ($currentOnly) {
            $where .= ' AND (`from` = \'' . self::NULL_DATE . '\' OR `from` <= NOW()) AND (`to` = \'' . self::NULL_DATE . '\' OR `to` >= NOW())';
        }

        return ' FROM ' . self::table('specific_price_rule') . $where;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function present(array $row): array
    {
        return [
            'id_specific_price_rule' => (int) $row['id_specific_price_rule'],
            'name' => (string) $row['name'],
            'id_shop' => (int) $row['id_shop'],
            'id_currency' => (int) $row['id_currency'],
            'currency' => (int) $row['id_currency'] > 0 ? (string) \Currency::getIsoCodeById((int) $row['id_currency']) : null,
            'id_country' => (int) $row['id_country'],
            'country' => (int) $row['id_country'] > 0 ? (string) \Country::getIsoById((int) $row['id_country']) : null,
            'id_group' => (int) $row['id_group'],
            'from_quantity' => (int) $row['from_quantity'],
            'price' => (float) $row['price'],
            'reduction_type' => (string) $row['reduction_type'],
            'reduction' => (float) $row['reduction'],
            'reduction_tax' => (bool) $row['reduction_tax'],
            'date_from' => self::NULL_DATE === (string) $row['from'] ? null : (string) $row['from'],
            'date_to' => self::NULL_DATE === (string) $row['to'] ? null : (string) $row['to'],
        ];
    }
}
