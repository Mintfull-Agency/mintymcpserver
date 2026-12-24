<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

use Mintfull\MintyMcpServer\Catalog\CatalogWriter;
use Mintfull\MintyMcpServer\Catalog\FeatureWriter;
use Mintfull\MintyMcpServer\Catalog\Images\ImageRemover;
use Mintfull\MintyMcpServer\Catalog\ProductCarrierRepository;
use Mintfull\MintyMcpServer\Catalog\ProductSearchIndex;
use Mintfull\MintyMcpServer\Catalog\ProductShopGateway;
use Mintfull\MintyMcpServer\CatalogStructure\AllShopsContext;
use Mintfull\MintyMcpServer\Cms\CmsReader;
use Mintfull\MintyMcpServer\Cms\CmsWriter;
use Mintfull\MintyMcpServer\Cms\LinkBlockContent;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Pricing\SpecificPriceParser;
use Mintfull\MintyMcpServer\Repository\CatalogRepository;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\Shipping\CarrierEditor;
use Mintfull\MintyMcpServer\Shipping\CarrierReader;
use Mintfull\MintyMcpServer\Shipping\CarrierVersioning;
use Mintfull\MintyMcpServer\Shipping\CarrierWriter;

/**
 * ShopObjects on the real PrestaShop classes.
 */
final class PrestaShopObjects implements ShopObjects
{
    /** Fields that name an object, in order of preference. */
    // Never a person's name: the history is shown to connections that see personal data masked.
    private const LABEL_FIELDS = ['name', 'meta_title', 'title', 'reference', 'code'];

    private ?DeletedObjectRepository $deletedRows = null;

    private ?CarrierEditor $carrierEditor = null;

    public function __construct(
        private readonly ModuleLogger $logger = new ModuleLogger(),
        private readonly ProductCarrierRepository $carriers = new ProductCarrierRepository(),
    ) {
    }

    public function fields(string $class): ?array
    {
        if (!class_exists($class) || !is_subclass_of($class, \ObjectModel::class)) {
            return null;
        }
        $definition = \ObjectModel::getDefinition($class);

        return is_array($definition) && isset($definition['fields']) && is_array($definition['fields']) ? $definition['fields'] : null;
    }

    public function load(string $class, int $id, int $idShop): ?object
    {
        if ($id <= 0 || null === $this->fields($class)) {
            return null;
        }
        // The object cache may still hold what was loaded before the write.
        $definition = \ObjectModel::getDefinition($class);
        \Cache::clean('objectmodel_' . $definition['classname'] . '_' . $id . '_*');

        // Product (and Pack) have their own constructor signature; every other class takes
        // (id, id_lang, id_shop), and extra arguments are ignored by the classes that take fewer.
        $object = is_a($class, \Product::class, true)
            ? new $class($id, false, null, $idShop)
            : new $class($id, null, $idShop);

        return \Validate::isLoadedObject($object) ? $object : null;
    }

    public function save(object $object, int $idShop, array $fields): bool
    {
        if (!$object instanceof \ObjectModel || [] === $fields) {
            return false;
        }
        // Only the values of this shop, and only the fields of the change: a full update would
        // revalidate every language and copy the shop values of this shop to the main table.
        $object->id_shop_list = [$idShop];
        $object->setFieldsToUpdate($fields);

        return (bool) $object->update();
    }

    public function delete(object $object): bool
    {
        return $object instanceof \ObjectModel && $this->deleteOne($object);
    }

    public function authorityShops(string $class, int $id): array
    {
        $definition = null === $this->fields($class) ? [] : \ObjectModel::getDefinition($class);
        $table = (string) ($definition['table'] ?? '');
        if ('' !== $table && \Shop::isTableAssociated($table)) {
            return $this->shopsOf($class, $id);
        }
        $db = \Db::getInstance();
        $short = substr((string) strrchr('\\' . $class, '\\'), 1);
        $single = static fn (mixed $idShop): array => (int) $idShop > 0 ? [(int) $idShop] : [];
        switch ($short) {
            case 'CartRule':
                if (!(int) $db->getValue('SELECT `shop_restriction` FROM `' . _DB_PREFIX_ . 'cart_rule` WHERE `id_cart_rule` = ' . $id, false)) {
                    return [];
                }
                $rows = $db->executeS('SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'cart_rule_shop` WHERE `id_cart_rule` = ' . $id);

                return array_values(array_map(static fn (array $row): int => (int) $row['id_shop'], is_array($rows) ? $rows : []));
            case 'Customer':
                return $single($db->getValue('SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'customer` WHERE `id_customer` = ' . $id, false));
            case 'Address':
                return $single($db->getValue(
                    'SELECT c.`id_shop` FROM `' . _DB_PREFIX_ . 'address` a INNER JOIN `' . _DB_PREFIX_ . 'customer` c ON (c.`id_customer` = a.`id_customer`)'
                    . ' WHERE a.`id_address` = ' . $id,
                    false
                ));
            case 'SpecificPrice':
                return $single($db->getValue('SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'specific_price` WHERE `id_specific_price` = ' . $id, false));
            case 'ProductSupplier':
                // Global, but written for a combination (or a product): the shops it is on, as combination_update asks.
                $row = $db->getRow('SELECT `id_product`, `id_product_attribute` FROM `' . _DB_PREFIX_ . 'product_supplier` WHERE `id_product_supplier` = ' . $id, false);
                if (!is_array($row)) {
                    return [];
                }
                $rows = (int) $row['id_product_attribute'] > 0
                    ? $db->executeS('SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'product_attribute_shop` WHERE `id_product_attribute` = ' . (int) $row['id_product_attribute'])
                    : $db->executeS('SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'product_shop` WHERE `id_product` = ' . (int) $row['id_product']);
                $shops = array_values(array_map(static fn (array $shop): int => (int) $shop['id_shop'], is_array($rows) ? $rows : []));

                // No shop left (the combination is gone): every shop, as for an unknown scope.
                return $shops;
            case 'SpecificPriceRule':
                return $single($db->getValue('SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'specific_price_rule` WHERE `id_specific_price_rule` = ' . $id, false));
            default:
                // No shop scope known (Meta, order states...): every shop, as the strictest tool would ask.
                return [];
        }
    }

    public function valueTaken(string $class, int $id, string $field, ?string $value): bool
    {
        if (null === $value || '' === trim($value)) {
            return false;
        }
        $short = substr((string) strrchr('\\' . $class, '\\'), 1);
        $sql = match ($short . '.' . $field) {
            'CartRule.code' => 'SELECT 1 FROM `' . _DB_PREFIX_ . 'cart_rule` WHERE `code` = \'' . pSQL($value) . '\' AND `id_cart_rule` <> ' . $id,
            'Customer.email' => 'SELECT 1 FROM `' . _DB_PREFIX_ . 'customer` WHERE `email` = \'' . pSQL($value) . '\' AND `deleted` = 0 AND `id_customer` <> ' . $id,
            default => null,
        };

        return null !== $sql && (bool) \Db::getInstance()->getValue($sql, false);
    }

    public function clashingObjects(string $class, int $id, array $fields): array
    {
        $short = substr((string) strrchr('\\' . $class, '\\'), 1);
        if ('SpecificPrice' !== $short || !self::isManualPrice($fields)) {
            return [];
        }
        $rows = self::rows(\Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'specific_price`'
            // id_product 0: a price given to every product, as the create tools check.
            . ' WHERE `id_product` IN (0, ' . (int) $fields['id_product'] . ')'
            . ' AND `id_product_attribute` = ' . (int) $fields['id_product_attribute']
            . ' AND `id_cart` = 0 AND `id_specific_price_rule` = 0 AND `id_specific_price` <> ' . $id
            . ' LIMIT 500'
        ));

        return self::clashingPrices($fields, $rows);
    }

    /**
     * Ids of the rows a manual specific price with these fields would overlap (same buyers, quantity
     * and shop, periods that meet).
     *
     * @param array<string, mixed> $fields
     * @param list<array<string, mixed>> $rows
     *
     * @return list<int>
     */
    public static function clashingPrices(array $fields, array $rows): array
    {
        if (!self::isManualPrice($fields)) {
            return [];
        }
        $terms = SpecificPriceParser::termsOf($fields);
        $ids = [];
        foreach ($rows as $row) {
            if (0 === (int) ($row['id_specific_price_rule'] ?? 0) && 0 === (int) ($row['id_cart'] ?? 0) && $terms->overlaps($row)) {
                $ids[] = (int) $row['id_specific_price'];
            }
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function isManualPrice(array $fields): bool
    {
        foreach (['id_product', 'id_product_attribute', 'id_shop', 'id_currency', 'id_country', 'id_group', 'id_customer', 'from_quantity', 'price', 'reduction_type', 'reduction', 'reduction_tax'] as $key) {
            if (!array_key_exists($key, $fields)) {
                return false;
            }
        }

        // A price of a cart or of a catalog price rule is never recreated nor edited by the history.
        return 0 === (int) ($fields['id_cart'] ?? 0) && 0 === (int) ($fields['id_specific_price_rule'] ?? 0);
    }

    public function productsUsing(string $class, int $id): array
    {
        $short = substr((string) strrchr('\\' . $class, '\\'), 1);
        $sql = match ($short) {
            'FeatureValue' => 'SELECT DISTINCT `id_product` FROM `' . _DB_PREFIX_ . 'feature_product` WHERE `id_feature_value` = ' . $id,
            'Category' => 'SELECT DISTINCT `id_product` FROM `' . _DB_PREFIX_ . 'category_product` WHERE `id_category` = ' . $id,
            'Manufacturer' => 'SELECT `id_product` FROM `' . _DB_PREFIX_ . 'product` WHERE `id_manufacturer` = ' . $id,
            'Supplier' => 'SELECT DISTINCT `id_product` FROM `' . _DB_PREFIX_ . 'product_supplier` WHERE `id_supplier` = ' . $id,
            default => null,
        };
        if (null === $sql || $id <= 0) {
            return [];
        }
        $rows = \Db::getInstance()->executeS($sql . ' LIMIT 100');

        return array_values(array_map(static fn (array $row): int => (int) $row['id_product'], is_array($rows) ? $rows : []));
    }

    public function mayManageShops(array $shopIds, int $idEmployee): bool
    {
        $employee = new \Employee($idEmployee);
        if (!\Validate::isLoadedObject($employee)) {
            return false;
        }
        if ([] === $shopIds) {
            $shopIds = array_map('intval', \Shop::getShops(false, null, true));
        }
        try {
            ShopAuthority::assertManagesAll($shopIds, $employee, 'history');
        } catch (ForbiddenException) {
            // The answer of the rule, not a failure: the preview names the reason.
            return false;
        }

        return true;
    }

    public function label(object $object, int $idLang): string
    {
        foreach (self::LABEL_FIELDS as $field) {
            if (!property_exists($object, $field)) {
                continue;
            }
            $value = $object->{$field};
            if (is_array($value)) {
                $value = $value[$idLang] ?? reset($value);
            }
            if (is_scalar($value) && '' !== trim((string) $value)) {
                return mb_substr(trim(strip_tags((string) $value)), 0, 120);
            }
        }

        return '';
    }

    public function configurationScope(?int $idShopGroup, ?int $idShop): array
    {
        // Same resolution as Configuration::updateValue().
        if (null === $idShop || !\Shop::isFeatureActive()) {
            $idShop = (int) \Shop::getContextShopID(true);
        }
        if (null === $idShopGroup || !\Shop::isFeatureActive()) {
            $idShopGroup = (int) \Shop::getContextShopGroupID(true);
        }

        return [(int) $idShopGroup, (int) $idShop];
    }

    public function configurationValue(string $key, bool $multilingual, int $idShopGroup, int $idShop): ConfigurationValue
    {
        $exists = (int) \Configuration::getIdByNameFromGivenContext($key, $idShopGroup ?: null, $idShop ?: null) > 0;
        if (!$exists) {
            return ConfigurationValue::absent();
        }
        if ($multilingual) {
            $values = [];
            foreach (\Configuration::getConfigInMultipleLangs($key, $idShopGroup, $idShop) as $idLang => $value) {
                $values[(int) $idLang] = false === $value || null === $value ? null : (string) $value;
            }

            return new ConfigurationValue(true, $values);
        }
        $value = \Configuration::get($key, null, $idShopGroup, $idShop);

        return new ConfigurationValue(true, false === $value || null === $value ? null : (string) $value);
    }

    public function restoreConfiguration(string $key, ConfigurationValue $value, int $idShopGroup, int $idShop): bool
    {
        if (!$value->exists) {
            \Configuration::deleteFromGivenContext($key, $idShopGroup ?: null, $idShop ?: null);
            \Configuration::resetStaticCache();

            return true;
        }

        // Written to the tables directly: Configuration::updateValue() would purify HTML (or strip
        // tags) and turn null into '', so the value would not come back exactly as it was stored.
        $db = \Db::getInstance();
        $now = date('Y-m-d H:i:s');
        $id = \Configuration::getIdByNameFromGivenContext($key, $idShopGroup ?: null, $idShop ?: null);
        $single = is_array($value->value) ? null : $value->value;
        if ($id <= 0) {
            $saved = $db->insert('configuration', [
                'name' => pSQL($key),
                'id_shop_group' => $idShopGroup ?: null,
                'id_shop' => $idShop ?: null,
                'value' => null === $single ? null : pSQL($single, true),
                'date_add' => $now,
                'date_upd' => $now,
            ], true);
            $id = $saved ? (int) $db->Insert_ID() : 0;
        } elseif (!is_array($value->value)) {
            $saved = $db->update('configuration', [
                'value' => null === $single ? null : pSQL($single, true),
                'date_upd' => $now,
            ], '`id_configuration` = ' . $id, 0, true);
        } else {
            $saved = true;
        }
        if (!$saved || $id <= 0) {
            return false;
        }

        if (is_array($value->value)) {
            $db->delete('configuration_lang', '`id_configuration` = ' . $id);
            foreach ($value->value as $idLang => $text) {
                $saved = $db->insert('configuration_lang', [
                    'id_configuration' => $id,
                    'id_lang' => (int) $idLang,
                    'value' => null === $text ? null : pSQL($text, true),
                    'date_upd' => $now,
                ], true) && $saved;
            }
        }
        \Configuration::resetStaticCache();

        return $saved;
    }

    // ---- Product links (categories, tags, related products, features, carriers, combination images, out-of-stock behaviour) ----

    public function productLinks(int $idProduct, string $kind, int $idShop): ?array
    {
        $db = \Db::getInstance();
        if ($idProduct <= 0 || !ProductLinks::isKind($kind)
            || !$db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . 'product` WHERE `id_product` = ' . $idProduct, false)
        ) {
            return null;
        }
        // Read on the master: this runs right after the writes of the call.
        switch ($kind) {
            case ProductLinks::CATEGORIES:
                $ids = [];
                $positions = [];
                foreach (self::rows($db->executeS('SELECT `id_category`, `position` FROM `' . _DB_PREFIX_ . 'category_product` WHERE `id_product` = ' . $idProduct)) as $row) {
                    $ids[] = (int) $row['id_category'];
                    $positions[(int) $row['id_category']] = (int) $row['position'];
                }

                return ProductLinks::normalize($kind, ['ids' => $ids, 'positions' => $positions]);

            case ProductLinks::ACCESSORIES:
                // The links CatalogRepository::replaceAccessories() rewrites: towards products of the shop.
                $rows = self::rows($db->executeS(
                    'SELECT a.`id_product_2` FROM `' . _DB_PREFIX_ . 'accessory` a'
                    . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON (ps.`id_product` = a.`id_product_2` AND ps.`id_shop` = ' . $idShop . ')'
                    . ' WHERE a.`id_product_1` = ' . $idProduct
                ));

                return ProductLinks::normalize($kind, ['ids' => array_column($rows, 'id_product_2')]);

            case ProductLinks::TAGS:
                $languages = [];
                foreach (self::rows($db->executeS(
                    'SELECT pt.`id_lang`, t.`name` FROM `' . _DB_PREFIX_ . 'product_tag` pt'
                    . ' INNER JOIN `' . _DB_PREFIX_ . 'tag` t ON (t.`id_tag` = pt.`id_tag`)'
                    . ' WHERE pt.`id_product` = ' . $idProduct
                )) as $row) {
                    $languages[(int) $row['id_lang']][] = (string) $row['name'];
                }

                return ProductLinks::normalize($kind, ['lang' => $languages]);

            case ProductLinks::CARRIERS:
                // Per shop, through the references that still have a carrier, as the core reads them.
                return ProductLinks::normalize($kind, ['ids' => $this->carriers->references($idShop, [$idProduct])[$idProduct] ?? []]);

            case ProductLinks::SHOPS:
                return ProductLinks::normalize($kind, [
                    'ids' => array_column(self::rows($db->executeS('SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'product_shop` WHERE `id_product` = ' . $idProduct)), 'id_shop'),
                    'default' => $db->getValue('SELECT `id_shop_default` FROM `' . _DB_PREFIX_ . 'product` WHERE `id_product` = ' . $idProduct, false),
                ]);
            case ProductLinks::COMBINATION_IMAGES:
                $images = [];
                foreach (self::rows($db->executeS(
                    'SELECT pai.`id_product_attribute`, pai.`id_image` FROM `' . _DB_PREFIX_ . 'product_attribute_image` pai'
                    . ' INNER JOIN `' . _DB_PREFIX_ . 'product_attribute` pa ON (pa.`id_product_attribute` = pai.`id_product_attribute`)'
                    . ' WHERE pa.`id_product` = ' . $idProduct . ' AND pai.`id_image` > 0'
                )) as $row) {
                    $images[(int) $row['id_product_attribute']][] = (int) $row['id_image'];
                }

                return ProductLinks::normalize($kind, ['images' => $images]);

            case ProductLinks::OUT_OF_STOCK:
                // Every stock line of the product, as StockAvailable::setProductOutOfStock() writes them: the shop's,
                // or its group's when the group shares its stock. On the master.
                $lines = [];
                foreach (self::rows($db->executeS(
                    'SELECT `id_product_attribute`, `out_of_stock` FROM `' . _DB_PREFIX_ . 'stock_available`'
                    . ' WHERE `id_product` = ' . $idProduct
                    . (string) \StockAvailable::addSqlShopRestriction(null, $idShop),
                    true,
                    false
                )) as $row) {
                    $lines[(int) $row['id_product_attribute']] = (int) $row['out_of_stock'];
                }

                return ProductLinks::normalize($kind, ['lines' => $lines]);

            default:
                $values = [];
                $customIds = [];
                foreach (self::rows($db->executeS(
                    'SELECT fp.`id_feature`, fp.`id_feature_value`, fv.`custom` FROM `' . _DB_PREFIX_ . 'feature_product` fp'
                    . ' LEFT JOIN `' . _DB_PREFIX_ . 'feature_value` fv ON (fv.`id_feature_value` = fp.`id_feature_value`)'
                    . ' WHERE fp.`id_product` = ' . $idProduct
                )) as $row) {
                    $values[(int) $row['id_feature']][] = (int) $row['id_feature_value'];
                    if (!empty($row['custom'])) {
                        $customIds[] = (int) $row['id_feature_value'];
                    }
                }
                $custom = [];
                foreach ($customIds as $idValue) {
                    $custom[$idValue] = [];
                }
                if ([] !== $customIds) {
                    foreach (self::rows($db->executeS(
                        'SELECT `id_feature_value`, `id_lang`, `value` FROM `' . _DB_PREFIX_ . 'feature_value_lang`'
                        . ' WHERE `id_feature_value` IN (' . implode(',', array_map('intval', $customIds)) . ')'
                    )) as $row) {
                        $custom[(int) $row['id_feature_value']][(int) $row['id_lang']] = (string) $row['value'];
                    }
                }

                return ProductLinks::normalize($kind, ['values' => $values, 'custom' => $custom]);
        }
    }

    public function restoreProductLinks(int $idProduct, string $kind, array $links, int $idShop): bool
    {
        $current = $this->productLinks($idProduct, $kind, $idShop);
        if (null === $current) {
            return false;
        }
        $links = ProductLinks::normalize($kind, $links);
        // An older out_of_stock record compares on the product's own line only, but puts its value back on every line.
        if (ProductLinks::OUT_OF_STOCK === $kind ? [] === ProductLinks::outOfStockWrites($current, $links) : ProductLinks::equals($kind, $current, $links)) {
            return true;
        }
        $done = match ($kind) {
            ProductLinks::CATEGORIES => $this->restoreCategories($idProduct, $current, $links, $idShop),
            // The writer of product_create / product_update: only the links towards products of the shop.
            ProductLinks::ACCESSORIES => (new CatalogRepository(\Db::getInstance()))->replaceAccessories($idProduct, $links['ids'], $idShop),
            ProductLinks::TAGS => $this->restoreTags($idProduct, $current, $links),
            ProductLinks::CARRIERS => $this->restoreCarriers($idProduct, $links, $idShop),
            ProductLinks::COMBINATION_IMAGES => $this->restoreCombinationImages($idProduct, $current, $links),
            // As product_update writes it: every stock line of the product on the shop (or its group).
            ProductLinks::OUT_OF_STOCK => $this->restoreOutOfStock($idProduct, $current, $links, $idShop),
            ProductLinks::FEATURES => $this->restoreFeatures($idProduct, $current, $links),
            ProductLinks::SHOPS => $this->restoreShops($idProduct, $current, $links),
            default => false,
        };
        if ($done) {
            $this->productSaved($idProduct, $kind);
        }

        return $done;
    }

    public function shopRemovalRefusal(int $idProduct, int $idShop): ?string
    {
        return ProductShopGateway::create($this->logger)->removalRefusal($idProduct, $idShop);
    }

    public function missingLinkTargets(string $kind, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if (ProductLinks::CARRIERS === $kind) {
            // A reference whose carriers were all deleted since: ticking it again would offer nothing.
            return array_values(array_diff($ids, $this->carriers->liveReferences($ids)));
        }
        [$table, $column] = match ($kind) {
            ProductLinks::CATEGORIES => ['category', 'id_category'],
            ProductLinks::ACCESSORIES => ['product', 'id_product'],
            ProductLinks::FEATURES => ['feature_value', 'id_feature_value'],
            ProductLinks::COMBINATION_IMAGES => ['image', 'id_image'],
            ProductLinks::SHOPS => ['shop', 'id_shop'],
            default => [null, null],
        };
        if (null === $table || [] === $ids) {
            return [];
        }
        $found = array_map('intval', array_column(self::rows(\Db::getInstance()->executeS(
            'SELECT `' . $column . '` FROM `' . _DB_PREFIX_ . $table . '` WHERE `' . $column . '` IN (' . implode(',', $ids) . ')'
        )), $column));

        return array_values(array_diff($ids, $found));
    }

    public function productName(int $idProduct, int $idShop, int $idLang): string
    {
        $name = \Db::getInstance()->getValue(
            'SELECT `name` FROM `' . _DB_PREFIX_ . 'product_lang`'
            . ' WHERE `id_product` = ' . $idProduct . ' AND `id_shop` = ' . $idShop . ' AND `id_lang` = ' . $idLang,
            false
        );

        return is_scalar($name) ? mb_substr(trim(strip_tags((string) $name)), 0, 120) : '';
    }

    /**
     * Through the core helpers product_update uses (Product::updateCategories() is not used as is:
     * it only removes the categories of the context shop). The categories put back go back to
     * their former position when it is known.
     *
     * @param array<string, mixed> $current normalized
     * @param array<string, mixed> $links normalized
     */
    private function restoreCategories(int $idProduct, array $current, array $links, int $idShop): bool
    {
        $remove = array_values(array_diff($current['ids'], $links['ids']));
        $add = array_values(array_diff($links['ids'], $current['ids']));
        $product = new \Product($idProduct, false, null, $idShop);
        if (!\Validate::isLoadedObject($product)) {
            return false;
        }
        foreach ($remove as $idCategory) {
            // Renumbers the positions of the category and applies the catalog price rules again.
            if (!$product->deleteCategory($idCategory)) {
                return false;
            }
        }
        if ([] === $add) {
            return true;
        }
        if (!$product->addToCategories($add)) {
            return false;
        }
        $db = \Db::getInstance();
        foreach ($add as $idCategory) {
            $position = $links['positions'][$idCategory] ?? null;
            if (null === $position) {
                continue;
            }
            $where = '`id_category` = ' . (int) $idCategory;
            // The reverse of the renumbering done when the product left the category.
            if (!$db->execute('UPDATE `' . _DB_PREFIX_ . 'category_product` SET `position` = `position` + 1 WHERE ' . $where
                    . ' AND `position` >= ' . (int) $position . ' AND `id_product` <> ' . $idProduct)
                || !$db->update('category_product', ['position' => (int) $position], $where . ' AND `id_product` = ' . $idProduct)
            ) {
                return false;
            }
        }
        \SpecificPriceRule::applyAllRules([$idProduct]);
        \Cache::clean('Product::getProductCategories_' . $idProduct);

        return true;
    }

    /**
     * Line by line, existing lines only: StockAvailable::setProductOutOfStock() would create a missing
     * line and, for the product's own line, set every combination at once.
     *
     * @param array<string, mixed> $current normalized
     * @param array<string, mixed> $links normalized
     */
    private function restoreOutOfStock(int $idProduct, array $current, array $links, int $idShop): bool
    {
        $writes = ProductLinks::outOfStockWrites($current, $links);
        $db = \Db::getInstance();
        foreach ($writes as $idCombination => $value) {
            $db->update(
                'stock_available',
                ['out_of_stock' => $value],
                'id_product = ' . $idProduct . ' AND id_product_attribute = ' . (int) $idCombination
                . (string) \StockAvailable::addSqlShopRestriction(null, $idShop)
            );
        }
        $now = $this->productLinks($idProduct, ProductLinks::OUT_OF_STOCK, $idShop);

        return null !== $now && [] === ProductLinks::outOfStockWrites($now, $links);
    }

    /**
     * Through the writer of catalog_update_products, on the shop of the change only.
     *
     * @param array<string, mixed> $links normalized
     */
    private function restoreCarriers(int $idProduct, array $links, int $idShop): bool
    {
        try {
            $this->carriers->set($idShop, [$idProduct], $links['ids']);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('History: the carriers of product %d could not be put back: %s', $idProduct, $e->getMessage()), ['id_shop' => $idShop]);

            return false;
        }

        return true;
    }

    /**
     * As product_update writes them: the tags of a language are replaced as a whole.
     *
     * @param array<string, mixed> $current normalized
     * @param array<string, mixed> $links normalized
     */
    private function restoreTags(int $idProduct, array $current, array $links): bool
    {
        $languages = array_unique(array_merge(array_keys($current['lang']), array_keys($links['lang'])));
        foreach ($languages as $idLang) {
            $names = $links['lang'][$idLang] ?? [];
            if (($current['lang'][$idLang] ?? []) === $names) {
                continue;
            }
            \Tag::deleteProductTagsInLang($idProduct, (int) $idLang);
            if ([] !== $names && !\Tag::addTags((int) $idLang, $idProduct, $names)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Through FeatureWriter, as catalog_set_product_features: feature by feature. A custom value
     * deleted by the change is created again with the same texts (under a new id).
     *
     * @param array<string, mixed> $current normalized
     * @param array<string, mixed> $links normalized
     */
    private function restoreFeatures(int $idProduct, array $current, array $links): bool
    {
        $writer = new FeatureWriter();
        foreach (ProductLinks::featureWrites($current, $links) as $idFeature => $values) {
            $ids = [];
            foreach ($values as $value) {
                $ids[] = is_array($value)
                    ? $writer->createCustomValue($idFeature, (string) (reset($value) ?: ''), $value)
                    : $value;
            }
            // Throws when a row cannot be written: the reverter stops and logs it.
            $writer->set($idProduct, $idFeature, $ids);
        }

        return true;
    }

    /**
     * As combination_update writes them: the images of a combination are replaced as a whole.
     * Only the combinations of this product that still exist are written (a deleted combination
     * has no image left to put back).
     *
     * @param array<string, mixed> $current normalized
     * @param array<string, mixed> $links normalized
     */
    private function restoreCombinationImages(int $idProduct, array $current, array $links): bool
    {
        foreach (ProductLinks::combinationImageWrites($current, $links) as $idCombination => $images) {
            $combination = new \Combination($idCombination);
            if (!\Validate::isLoadedObject($combination) || (int) $combination->id_product !== $idProduct) {
                continue;
            }
            if (!$combination->setImages($images)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The product added again to the shops it was taken off, with the values of the shop
     * ProductLinks::shopSource() picks (whose rights the preview checked) and no stock, which the
     * removal did not keep; then taken off the shops it was added to: never off its last shop.
     *
     * @param array<string, mixed> $current normalized
     * @param array<string, mixed> $links normalized
     */
    private function restoreShops(int $idProduct, array $current, array $links): bool
    {
        $writes = ProductLinks::shopWrites($current, $links);
        $gateway = ProductShopGateway::create($this->logger);
        if ([] !== $writes['remove'] && !$gateway->multistoreActive()) {
            throw new \RuntimeException(sprintf('The multistore feature is off: PrestaShop would delete product %d instead of taking it off a shop.', $idProduct));
        }
        $source = ProductLinks::shopSource($current);
        $employee = \Context::getContext()->employee;
        $employee = $employee instanceof \Employee ? $employee : new \Employee();
        foreach ($writes['add'] as $toShop) {
            $gateway->addToShop($idProduct, $source, $toShop, $employee, withQuantities: false);
        }
        foreach ($writes['remove'] as $fromShop) {
            $gateway->removeFromShop($idProduct, $fromShop);
        }

        return true;
    }

    /**
     * The same signals as the tools after their writes: "product saved" for search and filter
     * caches, and the search index (tags, features and categories are indexed). Logged, not thrown:
     * the links are already back.
     */
    private function productSaved(int $idProduct, string $kind): void
    {
        try {
            (new CatalogWriter())->notify([$idProduct]);
            // Not Search::indexation() alone: in a shop context, it wipes the words of the product's other shops.
            (new ProductSearchIndex())->refresh($idProduct, evenIfManual: true);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('History: the %s of product %d are back, but a module failed on the "product saved" signal: %s', $kind, $idProduct, $e->getMessage()), [
                'id_product' => $idProduct,
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rows(mixed $rows): array
    {
        return is_array($rows) ? array_values($rows) : [];
    }

    // ---- end of product links ----

    // --- Deletions that can be undone (phase 2) ---

    public function snapshot(object $object, int $idShop): array
    {
        $class = get_class($object);
        if (!$object instanceof \ObjectModel || !DeletionPolicy::isRestorable($class) || null === $this->fields($class)) {
            return ['snapshot' => null, 'reason' => DeletionPolicy::REASON_NOT_LIGHT];
        }
        $id = (int) $object->id;
        try {
            $conditionType = DeletionPolicy::CART_RULE_CONDITION_TYPES[$class] ?? null;
            if (null !== $conditionType && $this->deletedRows()->cartRuleConditionCount($conditionType, $id) > 0) {
                return ['snapshot' => null, 'reason' => DeletionPolicy::REASON_CART_RULE_CONDITIONS];
            }
            $definition = \ObjectModel::getDefinition($class);
            $fields = (array) $this->fields($class);
            $shops = $this->shopsOf($class, $id);
            $langPerShop = !empty($definition['multilang']) && !empty($definition['multilang_shop']);
            // Texts per shop without a shop table (SEO pages): every shop has its own.
            $stateShops = [] !== $shops ? $shops : ($langPerShop ? array_map('intval', \Shop::getCompleteListOfShopsID()) : [0]);
            $states = [];
            $dateAdd = null;
            foreach ($stateShops as $shop) {
                $loaded = $this->load($class, $id, 0 === $shop ? $idShop : $shop);
                if (null === $loaded) {
                    continue;
                }
                $states[$shop] = ObjectDiff::read($loaded, $fields);
                if (null === $dateAdd && property_exists($loaded, 'date_add') && is_string($loaded->date_add) && '' !== $loaded->date_add) {
                    $dateAdd = $loaded->date_add;
                }
            }
            if ([] === $states) {
                return ['snapshot' => null, 'reason' => DeletionPolicy::REASON_SNAPSHOT_FAILED];
            }
            if (DeletionPolicy::isHeavyObject($class, (array) reset($states)['fields'])) {
                return ['snapshot' => null, 'reason' => DeletionPolicy::REASON_NOT_LIGHT];
            }

            $rows = $this->deletedRows()->linkedRows($class, $id);
            if (null === $rows) {
                return ['snapshot' => null, 'reason' => DeletionPolicy::REASON_TOO_MANY_LINKS];
            }

            return ['snapshot' => [
                'shops' => $shops,
                'lang_per_shop' => $langPerShop,
                'states' => $states,
                'date_add' => $dateAdd,
                'rows' => $rows,
                'link_blocks' => 'CMS' === $class ? $this->linkBlocksOf($id) : [],
                'not_restored' => $this->notRestored($class, $id),
            ], 'reason' => null];
        } catch (\Throwable $e) {
            // The delete goes on: it is only recorded as not restorable.
            $this->logger->error(sprintf('History: the state of %s %d could not be read before its deletion: %s', $class, $id, $e->getMessage()), [
                'id_shop' => $idShop,
                'object_type' => $class,
                'object_id' => $id,
            ]);

            return ['snapshot' => null, 'reason' => DeletionPolicy::REASON_SNAPSHOT_FAILED];
        }
    }

    public function exists(string $class, int $id): bool
    {
        if ($id <= 0 || null === $this->fields($class)) {
            return false;
        }
        $definition = \ObjectModel::getDefinition($class);

        return $this->deletedRows()->exists((string) $definition['table'], (string) $definition['primary'], $id);
    }

    public function shopsOf(string $class, int $id): array
    {
        if ($id <= 0 || null === $this->fields($class)) {
            return [];
        }
        $definition = \ObjectModel::getDefinition($class);
        if (!\Shop::isTableAssociated((string) $definition['table'])) {
            return [];
        }

        return $this->deletedRows()->shopsOf((string) $definition['table'], (string) $definition['primary'], $id);
    }

    public function recreateConflicts(string $class, int $id, array $snapshot): array
    {
        $conflicts = [];
        if ($this->exists($class, $id)) {
            $conflicts[] = ['reason' => DeletionPolicy::CONFLICT_EXISTS_AGAIN];
        }
        $state = DeletionSnapshot::stateFor($snapshot, 0);
        foreach (DeletionPolicy::OWNERS[$class] ?? [] as $field => $owner) {
            $idOwner = (int) ($state['fields'][$field] ?? 0);
            if ($idOwner > 0 && !$this->exists($owner, $idOwner)) {
                $conflicts[] = ['reason' => DeletionPolicy::CONFLICT_OWNER_DELETED, 'field' => $field];
            }
        }
        if ($this->deletedRows()->linkedRowIdsTaken(self::linkedRowsOf($class, $snapshot))) {
            $conflicts[] = ['reason' => DeletionPolicy::CONFLICT_LINKED_ROWS_EXIST];
        }
        foreach (self::linkBlocksIn($snapshot) as $block) {
            if (null === $this->linkBlockToRestore($block, $id) && !$this->linkBlockNeedsNothing($block, $id)) {
                $conflicts[] = ['reason' => DeletionPolicy::CONFLICT_LINK_BLOCK_CHANGED, 'field' => 'link_block ' . $block['id']];
            }
        }
        $clashes = $this->clashingObjects($class, $id, $state['fields']);
        if ([] !== $clashes) {
            $conflicts[] = ['reason' => DeletionPolicy::CONFLICT_OVERLAPPING_PRICE, 'ids' => $clashes];
        }

        return $conflicts;
    }

    public function recreate(string $class, int $id, array $snapshot, int $idShop): void
    {
        if (!DeletionPolicy::isRestorable($class) || null === $this->fields($class)) {
            throw new \RuntimeException(sprintf('%s cannot be recreated.', $class));
        }
        if ([] !== $this->recreateConflicts($class, $id, $snapshot)) {
            throw new \RuntimeException(sprintf('%s %d changed since it was deleted.', $class, $id));
        }
        $states = DeletionSnapshot::states($snapshot);
        if ([] === $states) {
            throw new \RuntimeException(sprintf('The state of %s %d was not kept.', $class, $id));
        }
        $definition = \ObjectModel::getDefinition($class);
        $existingShops = array_map('intval', \Shop::getCompleteListOfShopsID());
        // A shop deleted since is left out.
        $shops = array_values(array_intersect(DeletionSnapshot::shops($snapshot), $existingShops));
        $base = DeletionSnapshot::baseShop($snapshot, $idShop);

        /** @var \ObjectModel $object */
        $object = new $class(null, null, 0 === $base ? null : $base);
        $fields = is_array($definition['fields'] ?? null) ? $definition['fields'] : [];
        DeletionSnapshot::applyState($object, $states[$base], $fields);
        $object->force_id = true;
        $object->id = $id;
        if (property_exists($object, 'date_add')) {
            $object->date_add = is_string($snapshot['date_add'] ?? null) ? $snapshot['date_add'] : date('Y-m-d H:i:s');
        }
        if (property_exists($object, 'date_upd')) {
            $object->date_upd = date('Y-m-d H:i:s');
        }
        if ([] !== $shops) {
            $object->id_shop_list = $shops;
        }
        // auto_date false: the creation date stays the original one. Runs actionObjectAddAfter.
        if (!$object->add(false)) {
            throw new \RuntimeException(sprintf('%s %d could not be recreated.', $class, $id));
        }

        // The other shops get their own values back (add() wrote those of $base everywhere).
        foreach ($states as $shop => $state) {
            if ($shop === $base || 0 === $shop || !in_array($shop, $existingShops, true)) {
                continue;
            }
            /** @var \ObjectModel $copy */
            $copy = new $class($id, null, $shop);
            DeletionSnapshot::applyState($copy, $state, $fields);
            $copy->id_shop_list = [$shop];
            if (!$copy->update()) {
                throw new \RuntimeException(sprintf('The values of %s %d on shop %d could not be put back.', $class, $id, $shop));
            }
        }

        $scope = DeletionPolicy::POSITION_SCOPES[$class] ?? null;
        $position = $states[$base]['fields']['position'] ?? null;
        if (null !== $scope && null !== $position) {
            $this->deletedRows()->putAtPosition((string) $definition['table'], (string) $definition['primary'], $scope, (int) ($states[$base]['fields'][$scope] ?? 0), $id, (int) $position);
        }
        $this->deletedRows()->insertLinkedRows(self::linkedRowsOf($class, $snapshot));
        $this->restoreLinkBlocks($snapshot, $id);
        if ('Meta' === $class && !\Tools::generateHtaccess()) {
            $this->logger->warning(sprintf('History: SEO page %d is recreated, but the .htaccess file could not be written again.', $id));
        }
    }

    public function deleteFromShops(object $object, array $shops, int $idShop): bool
    {
        if (!$object instanceof \ObjectModel) {
            return false;
        }
        $all = $this->shopsOf(get_class($object), (int) $object->id);
        $object->id_shop_list = $shops;
        if ([] !== $all && [] === array_diff($all, $shops)) {
            // The whole object, as the back office deletes it in the "all shops" context.
            return (bool) AllShopsContext::run($idShop, fn (): bool => $this->deleteOne($object));
        }

        return $this->deleteOne($object);
    }

    private function deleteOne(\ObjectModel $object): bool
    {
        return $object instanceof \Image
            ? (new ImageRemover(\Db::getInstance(), $this->logger))->remove($object)
            : (bool) $object->delete();
    }

    private function deletedRows(): DeletedObjectRepository
    {
        return $this->deletedRows ??= new DeletedObjectRepository(\Db::getInstance());
    }

    /**
     * @return list<string>
     */
    private function notRestored(string $class, int $id): array
    {
        $notes = DeletionPolicy::ALWAYS_NOT_RESTORED[$class] ?? [];
        $directory = DeletionPolicy::LOGO_DIRECTORIES[$class] ?? null;
        if (null !== $directory && defined($directory) && is_file((string) constant($directory) . $id . '.jpg')) {
            $notes[] = DeletionPolicy::NOT_RESTORED_LOGO;
        }

        return $notes;
    }

    /**
     * @return list<array{id: int, content: string}>
     */
    private function linkBlocksOf(int $idPage): array
    {
        return array_map(
            static fn (array $block): array => ['id' => (int) $block['id'], 'content' => (string) $block['content']],
            (new CmsReader(\Db::getInstance()))->linkBlocksListing($idPage)
        );
    }

    /**
     * The content to write back into a link block, or null when there is nothing to write.
     *
     * @param array{id: int, content: string} $block
     */
    private function linkBlockToRestore(array $block, int $idPage): ?string
    {
        $current = $this->deletedRows()->linkBlockContent($block['id']);
        // Only when the block is exactly what the page's removal left: anything else is someone's work.
        if (null !== $current && $current === LinkBlockContent::withoutPage($block['content'], $idPage)) {
            return $block['content'];
        }

        return null;
    }

    /**
     * @param array{id: int, content: string} $block
     */
    private function linkBlockNeedsNothing(array $block, int $idPage): bool
    {
        $current = $this->deletedRows()->linkBlockContent($block['id']);

        // Block deleted since, or it still lists the page (the page was not taken out of it).
        return null === $current || in_array($idPage, LinkBlockContent::pages($current), true);
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function restoreLinkBlocks(array $snapshot, int $idPage): void
    {
        $contents = [];
        foreach (self::linkBlocksIn($snapshot) as $block) {
            $content = $this->linkBlockToRestore($block, $idPage);
            if (null !== $content) {
                $contents[$block['id']] = $content;
            }
        }
        if ([] !== $contents) {
            (new CmsWriter(\Db::getInstance(), $this->logger))->rewriteLinkBlocks($contents);
        }
    }

    /**
     * @param array<string, mixed> $snapshot
     *
     * @return list<array{id: int, content: string}>
     */
    private static function linkBlocksIn(array $snapshot): array
    {
        $blocks = [];
        foreach (is_array($snapshot['link_blocks'] ?? null) ? $snapshot['link_blocks'] : [] as $block) {
            if (is_array($block) && (int) ($block['id'] ?? 0) > 0 && is_string($block['content'] ?? null)) {
                $blocks[] = ['id' => (int) $block['id'], 'content' => $block['content']];
            }
        }

        return $blocks;
    }

    /**
     * The linked rows kept with the object, only from the tables its class declares.
     *
     * @param array<string, mixed> $snapshot
     *
     * @return array<string, list<array<string, string|null>>>
     */
    private static function linkedRowsOf(string $class, array $snapshot): array
    {
        $rows = [];
        foreach (is_array($snapshot['rows'] ?? null) ? $snapshot['rows'] : [] as $table => $list) {
            if (!isset(DeletionPolicy::LINKED_ROWS[$class][(string) $table])) {
                continue;
            }
            foreach (is_array($list) ? $list : [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $clean = [];
                foreach ($row as $column => $value) {
                    $clean[(string) $column] = null === $value ? null : (is_scalar($value) ? (string) $value : null);
                }
                $rows[(string) $table][] = $clean;
            }
        }

        return $rows;
    }

    // ---- Carriers ----

    public function carrierState(int $idReference, int $idShop): ?array
    {
        $reader = new CarrierReader(\Db::getInstance());
        $id = $reader->liveVersion($idReference);

        return null === $id ? null : $reader->state($id, $idShop);
    }

    public function restoreCarrier(int $idReference, array $state, array $keys, int $idShop): void
    {
        if (null === $this->carrierEditor) {
            $reader = new CarrierReader(\Db::getInstance());
            $this->carrierEditor = new CarrierEditor($reader, new CarrierWriter($reader));
        }
        $this->carrierEditor->restore($idReference, $state, $keys, $idShop);
    }

    public function carrierRestoreCopies(int $idReference, array $changedKeys): bool
    {
        $reader = new CarrierReader(\Db::getInstance());
        $id = $reader->liveVersion($idReference);

        return null !== $id && CarrierVersioning::copies(
            CarrierVersioning::rule($reader->psVersion(), $reader->migratedCarrierPage()),
            $changedKeys,
            (int) $reader->hasOrders($id)
        );
    }

    // ---- end of carriers ----
}
