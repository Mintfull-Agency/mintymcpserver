<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

use Context;
use Db;
use DbQuery;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use ObjectModel;
use Shop;
use Validate;

/**
 * Products, categories, CMS pages and brands a block can point to, on one shop.
 */
class EntityLookup
{
    public const KINDS = ['product', 'category', 'cms', 'manufacturer'];

    /**
     * Name of the entity a selector field points to, null when it is not on the shop.
     */
    public function name(string $collection, int $id, int $idLang, int $idShop): ?string
    {
        if (!class_exists($collection) || !is_subclass_of($collection, ObjectModel::class)) {
            return null;
        }
        // Product takes ($id, $full, $id_lang, $id_shop); the other ObjectModels ($id, $id_lang, $id_shop).
        $object = is_a($collection, \Product::class, true)
            ? new $collection($id, false, $idLang, $idShop)
            : new $collection($id, $idLang, $idShop);
        if (!Validate::isLoadedObject($object)) {
            return null;
        }
        if (Shop::isTableAssociated((string) $collection::$definition['table']) && !$object->isAssociatedToShop($idShop)) {
            return null;
        }
        $name = $object->name ?? $object->meta_title ?? '';
        if (is_array($name)) {
            $name = $name[$idLang] ?? reset($name);
        }

        return is_scalar($name) && '' !== (string) $name ? (string) $name : '#' . $id;
    }

    /**
     * @return list<array{id: int, label: string, url: string, active: bool}>
     */
    public function search(string $kind, string $query, int $idLang, int $idShop, int $limit): array
    {
        $query = trim($query);
        $id = ctype_digit($query) ? (int) $query : 0;
        $like = '"%' . pSQL(str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query)) . '%"';

        $sql = new DbQuery();
        switch ($kind) {
            case 'product':
                $sql->select('p.id_product AS id, pl.name AS label, p.reference, ps.active')
                    ->from('product', 'p')
                    ->innerJoin('product_shop', 'ps', 'ps.id_product = p.id_product AND ps.id_shop = ' . $idShop)
                    ->innerJoin('product_lang', 'pl', 'pl.id_product = p.id_product AND pl.id_shop = ' . $idShop . ' AND pl.id_lang = ' . $idLang)
                    ->where($id > 0 ? 'p.id_product = ' . $id : '(pl.name LIKE ' . $like . ' OR p.reference LIKE ' . $like . ')')
                    ->orderBy('ps.active DESC, pl.name ASC');
                break;
            case 'category':
                $sql->select('c.id_category AS id, cl.name AS label, c.active')
                    ->from('category', 'c')
                    ->innerJoin('category_shop', 'cs', 'cs.id_category = c.id_category AND cs.id_shop = ' . $idShop)
                    ->innerJoin('category_lang', 'cl', 'cl.id_category = c.id_category AND cl.id_shop = ' . $idShop . ' AND cl.id_lang = ' . $idLang)
                    ->where('c.is_root_category = 0 AND c.id_parent > 0')
                    ->where($id > 0 ? 'c.id_category = ' . $id : 'cl.name LIKE ' . $like)
                    ->orderBy('c.active DESC, cl.name ASC');
                break;
            case 'cms':
                $sql->select('c.id_cms AS id, cl.meta_title AS label, c.active')
                    ->from('cms', 'c')
                    ->innerJoin('cms_shop', 'cs', 'cs.id_cms = c.id_cms AND cs.id_shop = ' . $idShop)
                    ->innerJoin('cms_lang', 'cl', 'cl.id_cms = c.id_cms AND cl.id_shop = ' . $idShop . ' AND cl.id_lang = ' . $idLang)
                    ->where($id > 0 ? 'c.id_cms = ' . $id : 'cl.meta_title LIKE ' . $like)
                    ->orderBy('c.active DESC, cl.meta_title ASC');
                break;
            case 'manufacturer':
                $sql->select('m.id_manufacturer AS id, m.name AS label, m.active')
                    ->from('manufacturer', 'm')
                    ->innerJoin('manufacturer_shop', 'ms', 'ms.id_manufacturer = m.id_manufacturer AND ms.id_shop = ' . $idShop)
                    ->where($id > 0 ? 'm.id_manufacturer = ' . $id : 'm.name LIKE ' . $like)
                    ->orderBy('m.active DESC, m.name ASC');
                break;
            default:
                throw new InvalidArgumentsException(sprintf('Unknown kind "%s". Kinds: %s.', $kind, implode(', ', self::KINDS)));
        }
        $sql->limit($limit);

        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($sql);
        $link = Context::getContext()->link;
        $results = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $entityId = (int) $row['id'];
            $label = (string) $row['label'] . (empty($row['reference']) ? '' : ' (' . $row['reference'] . ')');
            $url = match ($kind) {
                'product' => $link->getProductLink($entityId, null, null, null, $idLang, $idShop),
                'category' => $link->getCategoryLink($entityId, null, $idLang, null, $idShop),
                'cms' => $link->getCMSLink($entityId, null, null, $idLang, $idShop),
                default => $link->getManufacturerLink($entityId, null, $idLang, $idShop),
            };
            $results[] = ['id' => $entityId, 'label' => $label, 'url' => $url, 'active' => (bool) $row['active']];
        }

        return $results;
    }
}
