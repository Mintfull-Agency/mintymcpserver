<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog\Images;

use Db;

/**
 * The products and combinations of a shop behind references and EAN-13 codes, and the
 * alternative text a photo of them gets when the agent gives none.
 */
class PhotoTargets
{
    public const LEGEND_MAX_LENGTH = 128;

    /**
     * @param list<string> $keys
     *
     * @return array<string, list<array{product: int, combination: int}>> by lower case key, only the keys found
     */
    public function find(int $idShop, array $keys): array
    {
        $keys = array_values(array_unique(array_filter($keys, static fn (string $key): bool => '' !== $key)));
        if ([] === $keys) {
            return [];
        }
        $in = "'" . implode("','", array_map(static fn (string $key): string => pSQL($key), $keys)) . "'";
        $product = 'FROM `' . _DB_PREFIX_ . 'product` p'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON ps.id_product = p.id_product AND ps.id_shop = ' . $idShop;
        $combination = 'FROM `' . _DB_PREFIX_ . 'product_attribute` pa'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_attribute_shop` pas ON pas.id_product_attribute = pa.id_product_attribute AND pas.id_shop = ' . $idShop;
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS(
            'SELECT p.reference AS k, p.id_product, 0 AS c ' . $product . ' WHERE p.reference IN (' . $in . ')'
            . ' UNION SELECT p.ean13, p.id_product, 0 ' . $product . ' WHERE p.ean13 IN (' . $in . ')'
            . ' UNION SELECT pa.reference, pa.id_product, pa.id_product_attribute ' . $combination . ' WHERE pa.reference IN (' . $in . ')'
            . ' UNION SELECT pa.ean13, pa.id_product, pa.id_product_attribute ' . $combination . ' WHERE pa.ean13 IN (' . $in . ')'
        );

        // Keyed as the candidates are: the collation also matches what LOWER() would not (trailing spaces).
        $found = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $found[mb_strtolower(trim((string) $row['k']))][] = ['product' => (int) $row['id_product'], 'combination' => (int) $row['c']];
        }

        return $found;
    }

    /**
     * Name of the product in each language, followed by the values of the combination
     * ("Rouge à lèvres Carmin"), cut to what an alternative text takes.
     *
     * @param list<int> $languageIds
     *
     * @return array<int, string> by language id
     */
    public function legends(int $idShop, int $idProduct, int $idCombination, array $languageIds): array
    {
        if ([] === $languageIds) {
            return [];
        }
        $db = Db::getInstance(_PS_USE_SQL_SLAVE_);
        $names = array_column($db->executeS(
            'SELECT id_lang, name FROM `' . _DB_PREFIX_ . 'product_lang` WHERE id_product = ' . $idProduct
            . ' AND id_shop = ' . $idShop . ' AND id_lang IN (' . implode(',', array_map('intval', $languageIds)) . ')'
        ) ?: [], 'name', 'id_lang');
        $values = $idCombination > 0 ? array_column($db->executeS(
            'SELECT al.id_lang, GROUP_CONCAT(al.name ORDER BY ag.position, a.position SEPARATOR \' \') AS name'
            . ' FROM `' . _DB_PREFIX_ . 'product_attribute_combination` pac'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'attribute` a ON a.id_attribute = pac.id_attribute'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'attribute_group` ag ON ag.id_attribute_group = a.id_attribute_group'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'attribute_lang` al ON al.id_attribute = a.id_attribute'
            . ' WHERE pac.id_product_attribute = ' . $idCombination . ' GROUP BY al.id_lang'
        ) ?: [], 'name', 'id_lang') : [];

        $legends = [];
        foreach ($languageIds as $idLang) {
            $legend = self::legend((string) ($names[$idLang] ?? ''), (string) ($values[$idLang] ?? ''));
            if ('' !== $legend) {
                $legends[(int) $idLang] = $legend;
            }
        }

        return $legends;
    }

    /**
     * The characters an image legend refuses are dropped (Validate::isGenericName).
     */
    public static function legend(string $name, string $values): string
    {
        $legend = trim((string) preg_replace('/\s+/', ' ', str_replace(['<', '>', '=', '{', '}'], ' ', trim($name . ' ' . $values))));

        return mb_substr($legend, 0, self::LEGEND_MAX_LENGTH);
    }
}
