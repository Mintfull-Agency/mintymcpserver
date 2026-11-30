<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Db;
use DbQuery;
use Feature;
use FeatureValue;
use Language;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ProductLinks;
use Shop;

/**
 * Product features ("caractéristiques"). A product holds its features for every shop: only
 * the feature itself is attached to shops, so the ones created here go to all of them.
 */
class FeatureWriter
{
    /**
     * Feature id by name in a language, null when there is none.
     *
     * @throws InvalidArgumentsException when several features share the name
     */
    public function find(string $name, int $idLang): ?int
    {
        $ids = array_map('intval', array_column(Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS((new DbQuery())
            ->select('DISTINCT id_feature')
            ->from('feature_lang')
            ->where('id_lang = ' . $idLang)
            ->where('LOWER(TRIM(name)) = "' . pSQL(mb_strtolower(trim($name))) . '"')) ?: [], 'id_feature'));
        if (count($ids) > 1) {
            throw new InvalidArgumentsException(
                sprintf('Several features are named "%s" (ids %s): rename them in the back office first.', $name, implode(', ', $ids)),
                'Catalog > Attributes & Features > Features: give each feature its own name, then call the tool again.'
            );
        }

        return $ids[0] ?? null;
    }

    public function create(string $name): int
    {
        $feature = new Feature();
        $feature->name = array_fill_keys(Language::getIDs(false), $name);
        // Feature::getHighestPosition() is missing from older PrestaShop 9 releases.
        $feature->position = (int) Db::getInstance()->getValue('SELECT MAX(position) FROM `' . _DB_PREFIX_ . 'feature`', false) + 1;
        // Only this list decides the shops of a multishop object.
        $feature->id_shop_list = $this->shopIds();
        if (!$feature->add()) {
            throw new ToolException(sprintf('The feature "%s" could not be created.', $name));
        }

        return (int) $feature->id;
    }

    /**
     * Every shop: a feature created here is attached to all of them.
     *
     * @return list<int>
     */
    public function shopIds(): array
    {
        return array_values(array_map('intval', Shop::getShops(false, null, true)));
    }

    /**
     * Predefined value of a feature with this text, null when there is none.
     */
    public function findValue(int $idFeature, string $value, int $idLang): ?int
    {
        $id = Db::getInstance(_PS_USE_SQL_SLAVE_)->getValue(
            'SELECT fv.id_feature_value FROM `' . _DB_PREFIX_ . 'feature_value` fv'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'feature_value_lang` fvl ON fvl.id_feature_value = fv.id_feature_value AND fvl.id_lang = ' . $idLang
            . ' WHERE fv.id_feature = ' . $idFeature . ' AND fv.custom = 0 AND fvl.value = "' . pSQL($value) . '"'
            . ' ORDER BY fv.id_feature_value ASC',
            false
        );

        return $id ? (int) $id : null;
    }

    public function createValue(int $idFeature, string $value): int
    {
        $featureValue = new FeatureValue();
        $featureValue->id_feature = $idFeature;
        $featureValue->custom = false;
        $featureValue->value = array_fill_keys(Language::getIDs(false), $value);
        if (!$featureValue->add()) {
            throw new ToolException(sprintf('The value "%s" could not be created.', $value));
        }

        return (int) $featureValue->id;
    }

    /**
     * A custom value: specific to one product, with a text per language (the given ones, the
     * main text for the others), as the back office product page creates them.
     *
     * @param array<int, string> $texts text by language id
     */
    public function createCustomValue(int $idFeature, string $value, array $texts): int
    {
        $featureValue = new FeatureValue();
        $featureValue->id_feature = $idFeature;
        $featureValue->custom = true;
        $values = [];
        foreach (Language::getIDs(false) as $idLang) {
            $values[(int) $idLang] = $texts[(int) $idLang] ?? $value;
        }
        $featureValue->value = $values;
        if (!$featureValue->add()) {
            throw new ToolException(sprintf('The custom value "%s" could not be created.', $value));
        }

        return (int) $featureValue->id;
    }

    /**
     * Current values of the products for these features: one entry per value, in the given
     * language, custom ones flagged.
     *
     * @param list<int> $productIds
     * @param list<int> $featureIds
     *
     * @return array<int, array<int, list<array{id: int, value: string, custom: bool}>>> values by feature id, by product id
     */
    public function current(array $productIds, array $featureIds, int $idLang): array
    {
        if ([] === $productIds || [] === $featureIds) {
            return [];
        }
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS(
            'SELECT fp.id_product, fp.id_feature, fp.id_feature_value, fv.custom, fvl.value'
            . ' FROM `' . _DB_PREFIX_ . 'feature_product` fp'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'feature_value` fv ON fv.id_feature_value = fp.id_feature_value'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'feature_value_lang` fvl ON fvl.id_feature_value = fp.id_feature_value AND fvl.id_lang = ' . $idLang
            . ' WHERE fp.id_product IN (' . implode(',', $productIds) . ') AND fp.id_feature IN (' . implode(',', $featureIds) . ')'
            . ' ORDER BY fp.id_product, fp.id_feature, fvl.value, fp.id_feature_value'
        );
        $current = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $current[(int) $row['id_product']][(int) $row['id_feature']][] = [
                'id' => (int) $row['id_feature_value'],
                'value' => (string) $row['value'],
                'custom' => (bool) $row['custom'],
            ];
        }

        return $current;
    }

    /**
     * Texts of feature values in every language.
     *
     * @param list<int> $valueIds
     *
     * @return array<int, array<int, string>> text by language id, by value id
     */
    public function texts(array $valueIds): array
    {
        if ([] === $valueIds) {
            return [];
        }
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS(
            'SELECT id_feature_value, id_lang, value FROM `' . _DB_PREFIX_ . 'feature_value_lang`'
            . ' WHERE id_feature_value IN (' . implode(',', array_map('intval', $valueIds)) . ')'
        );
        $texts = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $texts[(int) $row['id_feature_value']][(int) $row['id_lang']] = (string) $row['value'];
        }

        return $texts;
    }

    /**
     * Gives the product exactly these values for the feature (none removes it). Every former
     * value of that feature goes: an updated score must replace the old one, not sit next to it.
     * The former custom values were the product's own: they are deleted, as the core's
     * Product::deleteFeatures() does, unless another product still uses them.
     *
     * @param list<int> $valueIds
     */
    public function set(int $idProduct, int $idFeature, array $valueIds): void
    {
        // Written by SQL, custom values deleted by SQL too: the history reads them (texts included) first.
        ChangeCapture::active()?->productLinksWillChange($idProduct, ProductLinks::FEATURES);
        $db = Db::getInstance();
        $formerCustom = array_map('intval', array_column($db->executeS(
            'SELECT fp.id_feature_value FROM `' . _DB_PREFIX_ . 'feature_product` fp'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'feature_value` fv ON fv.id_feature_value = fp.id_feature_value AND fv.custom = 1'
            . ' WHERE fp.id_product = ' . $idProduct . ' AND fp.id_feature = ' . $idFeature
        ) ?: [], 'id_feature_value'));

        if (!$db->delete('feature_product', 'id_product = ' . $idProduct . ' AND id_feature = ' . $idFeature)) {
            throw new ToolException(sprintf('The feature %d of product %d could not be written.', $idFeature, $idProduct));
        }
        foreach (array_values(array_unique($valueIds)) as $idValue) {
            if (!$db->insert('feature_product', ['id_feature' => $idFeature, 'id_product' => $idProduct, 'id_feature_value' => $idValue])) {
                throw new ToolException(sprintf('The feature %d of product %d was emptied but its value %d could not be written.', $idFeature, $idProduct, $idValue));
            }
        }

        $orphans = array_values(array_diff($formerCustom, $valueIds));
        if ([] !== $orphans) {
            $in = implode(',', $orphans);
            $unused = 'id_feature_value IN (' . $in . ') AND id_feature_value NOT IN (SELECT id_feature_value FROM `' . _DB_PREFIX_ . 'feature_product` WHERE id_feature_value IN (' . $in . '))';
            $db->execute('DELETE FROM `' . _DB_PREFIX_ . 'feature_value_lang` WHERE ' . $unused);
            $db->execute('DELETE FROM `' . _DB_PREFIX_ . 'feature_value` WHERE custom = 1 AND ' . $unused);
        }
    }
}
