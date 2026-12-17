<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Pricing;

use Mintfull\MintyMcpServer\CatalogStructure\SqlReader;

/**
 * Reads the specific prices of products (product page > Pricing > Specific prices), with the
 * product data their final price is computed from.
 *
 * Prices attached to a cart (id_cart > 0, written by an order edit) are never listed: they belong
 * to that cart.
 */
class SpecificPriceRepository extends SqlReader
{
    public const SOURCES = ['all', 'manual', 'price_rule'];
    private const NULL_DATE = '0000-00-00 00:00:00';

    /**
     * @param array{product_id?: int|null, combination_id?: int|null, running_now?: bool, group_id?: int|null, ending_within_days?: int|null, source?: string, now?: string} $filter
     *
     * @return list<array<string, mixed>> raw rows, with product_name, product_reference and group_name
     */
    public function search(int $idShop, int $idLang, array $filter, int $limit, int $offset): array
    {
        return $this->rows(
            'SELECT sp.*, pl.`name` AS product_name, p.`reference` AS product_reference, gl.`name` AS group_name, '
            . self::runningSql('sp', self::now($filter['now'] ?? null)) . ' AS running_now'
            . $this->from($idShop, $idLang, $filter)
            . ' ORDER BY sp.`id_product`, sp.`id_product_attribute`, sp.`from_quantity`, sp.`id_specific_price`'
            . ' LIMIT ' . max(0, $offset) . ', ' . max(1, $limit)
        );
    }

    /**
     * @param array{product_id?: int|null, combination_id?: int|null, running_now?: bool, group_id?: int|null, ending_within_days?: int|null, source?: string, now?: string} $filter
     */
    public function searchCount(int $idShop, int $idLang, array $filter): int
    {
        return $this->count('SELECT COUNT(*)' . $this->from($idShop, $idLang, $filter));
    }

    /**
     * @param string|null $now see PriceReader::now(); null: the PHP time now
     *
     * @return array<string, mixed>|null the raw row, with product_name, product_reference and group_name
     */
    public function find(int $idSpecificPrice, int $idLang, ?string $now = null): ?array
    {
        return $this->row(
            'SELECT sp.*, pl.`name` AS product_name, p.`reference` AS product_reference, gl.`name` AS group_name, '
            . self::runningSql('sp', self::now($now)) . ' AS running_now'
            . ' FROM ' . self::table('specific_price') . ' sp'
            . self::joins($idLang, 'IF(sp.`id_shop` > 0, sp.`id_shop`, p.`id_shop_default`)')
            . ' WHERE sp.`id_specific_price` = ' . $idSpecificPrice
        );
    }

    /**
     * Specific prices of these products on this exact combination (0 = the product as a whole) that a
     * new one could clash with: of this shop or of every shop, catalog price rules included, and those
     * written for every product.
     *
     * @param list<int> $productIds
     *
     * @return array<int, list<array<string, mixed>>> raw rows by product id
     */
    public function sameTarget(array $productIds, int $idProductAttribute, int $idShop): array
    {
        if ([] === $productIds) {
            return [];
        }
        $rows = $this->rows(
            'SELECT * FROM ' . self::table('specific_price')
            // id_product 0: a row for every product (a catalog price rule without condition).
            . ' WHERE `id_product` IN (0, ' . implode(',', array_map('intval', $productIds)) . ')'
            . ' AND `id_product_attribute` = ' . $idProductAttribute
            . ' AND `id_cart` = 0 AND `id_shop` IN (0, ' . $idShop . ')'
            . ' ORDER BY `id_specific_price`'
        );
        $byProduct = [];
        foreach ($rows as $row) {
            $targets = 0 === (int) $row['id_product'] ? $productIds : [(int) $row['id_product']];
            foreach ($targets as $idProduct) {
                $byProduct[(int) $idProduct][] = $row;
            }
        }

        return $byProduct;
    }

    /**
     * Products of the shop with what their price is computed from.
     *
     * @param list<int> $productIds
     *
     * @return array<int, array{name: string, reference: string, price: float, id_tax_rules_group: int}> by product id
     */
    public function products(array $productIds, int $idShop, int $idLang): array
    {
        if ([] === $productIds) {
            return [];
        }
        $rows = $this->rows(
            'SELECT p.`id_product`, p.`reference`, pl.`name`, ps.`price`, ps.`id_tax_rules_group`'
            . ' FROM ' . self::table('product') . ' p'
            . ' INNER JOIN ' . self::table('product_shop') . ' ps ON ps.`id_product` = p.`id_product` AND ps.`id_shop` = ' . $idShop
            . ' LEFT JOIN ' . self::table('product_lang') . ' pl ON pl.`id_product` = p.`id_product` AND pl.`id_shop` = ' . $idShop . ' AND pl.`id_lang` = ' . $idLang
            . ' WHERE p.`id_product` IN (' . implode(',', array_map('intval', $productIds)) . ')'
        );
        $products = [];
        foreach ($rows as $row) {
            $products[(int) $row['id_product']] = [
                'name' => (string) $row['name'],
                'reference' => (string) $row['reference'],
                'price' => (float) $row['price'],
                'id_tax_rules_group' => (int) $row['id_tax_rules_group'],
            ];
        }

        return $products;
    }

    /**
     * Price impacts (tax excluded) of combinations on the shop, by combination id; a combination of
     * another product, or missing on the shop, is left out.
     *
     * @param list<int> $combinationIds
     *
     * @return array<int, float>
     */
    public function impacts(array $combinationIds, int $idShop, ?int $idProduct = null): array
    {
        $combinationIds = array_values(array_filter(array_map('intval', $combinationIds), static fn (int $id): bool => $id > 0));
        if ([] === $combinationIds) {
            return [];
        }
        $rows = $this->rows(
            'SELECT pas.`id_product_attribute`, pas.`price` FROM ' . self::table('product_attribute_shop') . ' pas'
            . ' WHERE pas.`id_shop` = ' . $idShop . ' AND pas.`id_product_attribute` IN (' . implode(',', $combinationIds) . ')'
            . (null === $idProduct ? '' : ' AND pas.`id_product` = ' . $idProduct)
        );
        $impacts = [];
        foreach ($rows as $row) {
            $impacts[(int) $row['id_product_attribute']] = (float) $row['price'];
        }

        return $impacts;
    }

    /**
     * Default combination of each product that has combinations on the shop (the one its page shows
     * first), with its price impact tax excluded.
     *
     * @param list<int> $productIds
     *
     * @return array<int, array{id: int, impact: float}> by product id
     */
    public function defaultCombinations(array $productIds, int $idShop): array
    {
        if ([] === $productIds) {
            return [];
        }
        $rows = $this->rows(
            'SELECT pas.`id_product`, pas.`id_product_attribute`, pas.`price` FROM ' . self::table('product_attribute_shop') . ' pas'
            . ' WHERE pas.`id_shop` = ' . $idShop . ' AND pas.`default_on` = 1'
            . ' AND pas.`id_product` IN (' . implode(',', array_map('intval', $productIds)) . ')'
        );
        $defaults = [];
        foreach ($rows as $row) {
            $defaults[(int) $row['id_product']] = ['id' => (int) $row['id_product_attribute'], 'impact' => (float) $row['price']];
        }

        return $defaults;
    }

    /**
     * Lowest and highest impact of the combinations of each product on the shop, those that bring its
     * price to 0 left out; no entry for a product without combination.
     *
     * @param list<int> $productIds
     *
     * @return array<int, array{min: float, max: float}> by product id
     */
    public function impactRanges(array $productIds, int $idShop): array
    {
        if ([] === $productIds) {
            return [];
        }
        $rows = $this->rows(
            'SELECT pas.`id_product`, MIN(pas.`price`) AS min_impact, MAX(pas.`price`) AS max_impact FROM ' . self::table('product_attribute_shop') . ' pas'
            . ' INNER JOIN ' . self::table('product_shop') . ' ps ON ps.`id_product` = pas.`id_product` AND ps.`id_shop` = pas.`id_shop`'
            . ' WHERE pas.`id_shop` = ' . $idShop . ' AND ps.`price` + pas.`price` > 0'
            . ' AND pas.`id_product` IN (' . implode(',', array_map('intval', $productIds)) . ') GROUP BY pas.`id_product`'
        );
        $ranges = [];
        foreach ($rows as $row) {
            $ranges[(int) $row['id_product']] = ['min' => (float) $row['min_impact'], 'max' => (float) $row['max_impact']];
        }

        return $ranges;
    }

    public function customerExists(int $idCustomer): bool
    {
        return (bool) $this->db->getValue('SELECT 1 FROM ' . self::table('customer') . ' WHERE `id_customer` = ' . $idCustomer . ' AND `deleted` = 0');
    }

    /**
     * Presents a raw row: the percentage as shown in the back office, open dates as null, the origin.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        $idRule = (int) $row['id_specific_price_rule'];
        $percentage = 'percentage' === (string) $row['reduction_type'];

        return [
            'id_specific_price' => (int) $row['id_specific_price'],
            'product_id' => (int) $row['id_product'],
            'product_name' => 0 === (int) $row['id_product'] ? null : (string) ($row['product_name'] ?? ''),
            'product_reference' => 0 === (int) $row['id_product'] ? null : (string) ($row['product_reference'] ?? ''),
            'combination_id' => (int) $row['id_product_attribute'],
            'all_shops' => 0 === (int) $row['id_shop'],
            'id_shop' => (int) $row['id_shop'],
            'currency' => (int) $row['id_currency'] > 0 ? (string) \Currency::getIsoCodeById((int) $row['id_currency']) : null,
            'country' => (int) $row['id_country'] > 0 ? (string) \Country::getIsoById((int) $row['id_country']) : null,
            'group_id' => (int) $row['id_group'],
            'group_name' => (int) $row['id_group'] > 0 ? (string) ($row['group_name'] ?? '') : null,
            'customer_id' => (int) $row['id_customer'],
            'from_quantity' => (int) $row['from_quantity'],
            'fixed_price_tax_excl' => (float) $row['price'] < 0 ? null : round((float) $row['price'], 6),
            'reduction_type' => (string) $row['reduction_type'],
            // Stored as a fraction (0.2), shown and given as in the back office (20 = 20 %).
            'reduction' => $percentage ? round((float) $row['reduction'] * 100, 4) : round((float) $row['reduction'], 6),
            'reduction_tax' => (bool) $row['reduction_tax'],
            'date_from' => '' === SpecificPriceTerms::date($row['from'] ?? '') ? null : (string) $row['from'],
            'date_to' => '' === SpecificPriceTerms::date($row['to'] ?? '') ? null : (string) $row['to'],
            'running_now' => (bool) ($row['running_now'] ?? false),
            'source' => 0 === $idRule ? 'manual' : 'price_rule',
            'id_specific_price_rule' => $idRule,
            // Generated by a catalog price rule: rewritten each time the rule is applied.
            'read_only' => 0 !== $idRule,
        ];
    }

    /**
     * @param array{product_id?: int|null, combination_id?: int|null, running_now?: bool, group_id?: int|null, ending_within_days?: int|null, source?: string, now?: string} $filter
     */
    private function from(int $idShop, int $idLang, array $filter): string
    {
        $where = ['sp.`id_cart` = 0', 'sp.`id_shop` IN (0, ' . $idShop . ')'];
        $idProduct = $filter['product_id'] ?? null;
        if (null !== $idProduct) {
            // A rule without condition holds one row for every product (id_product 0).
            $where[] = 'sp.`id_product` IN (0, ' . (int) $idProduct . ')';
        }
        $idCombination = $filter['combination_id'] ?? null;
        if (null !== $idCombination) {
            $where[] = 'sp.`id_product_attribute` IN (0, ' . (int) $idCombination . ')';
        }
        $now = self::now($filter['now'] ?? null);
        if ($filter['running_now'] ?? false) {
            $where[] = self::runningSql('sp', $now) . ' = 1';
        }
        $idGroup = $filter['group_id'] ?? null;
        if (null !== $idGroup) {
            $where[] = 'sp.`id_group` = ' . (int) $idGroup;
        }
        $days = $filter['ending_within_days'] ?? null;
        if (null !== $days) {
            $until = (new \DateTimeImmutable($now))->modify('+' . (int) $days . ' days')->format('Y-m-d H:i:s');
            $where[] = 'sp.`to` <> \'' . self::NULL_DATE . '\' AND sp.`to` >= \'' . $now . '\' AND sp.`to` <= \'' . $until . '\'';
        }
        $source = $filter['source'] ?? 'all';
        if ('manual' === $source) {
            $where[] = 'sp.`id_specific_price_rule` = 0';
        } elseif ('price_rule' === $source) {
            $where[] = 'sp.`id_specific_price_rule` > 0';
        }

        return ' FROM ' . self::table('specific_price') . ' sp' . self::joins($idLang, (string) $idShop) . ' WHERE ' . implode(' AND ', $where);
    }

    private static function joins(int $idLang, string $shopSql): string
    {
        return ' LEFT JOIN ' . self::table('product') . ' p ON p.`id_product` = sp.`id_product`'
            . ' LEFT JOIN ' . self::table('product_lang') . ' pl ON pl.`id_product` = sp.`id_product` AND pl.`id_lang` = ' . $idLang . ' AND pl.`id_shop` = ' . $shopSql
            . ' LEFT JOIN ' . self::table('group_lang') . ' gl ON gl.`id_group` = sp.`id_group` AND gl.`id_lang` = ' . $idLang;
    }

    /**
     * PrestaShop compares the dates of a specific price with the PHP time of the shop (its timezone),
     * not with the clock of MySQL, which may run in another timezone.
     */
    private static function runningSql(string $alias, string $now): string
    {
        return 'IF((' . $alias . '.`from` = \'' . self::NULL_DATE . '\' OR ' . $alias . '.`from` <= \'' . $now . '\') AND (' . $alias . '.`to` = \'' . self::NULL_DATE . '\' OR ' . $alias . '.`to` >= \'' . $now . '\'), 1, 0)';
    }

    /**
     * A "Y-m-d H:i:s" date safe to put in SQL.
     */
    private static function now(?string $now): string
    {
        if (null === $now) {
            return date('Y-m-d H:i:s');
        }
        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $now)) {
            throw new \InvalidArgumentException(sprintf('Not a date: %s', $now));
        }

        return $now;
    }
}
