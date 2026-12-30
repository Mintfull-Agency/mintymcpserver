<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * Which deletions the history can undo, read from what each core delete() does (PrestaShop 9.0).
 *
 * A class is light when recreating its own rows (main, _lang, _shop) with the same id, plus the
 * rows listed in LINKED_ROWS, gives back what the merchant had. The others take data with them that
 * the hook actionObjectDeleteBefore comes too late to read, or that the history does not keep:
 * - Product, Combination, Category, Customer: images, stock, combinations, carts, child categories...
 * - FeatureValue, Feature: the product links (feature_product) and the values are deleted by SQL
 *   before parent::delete() runs the hook (FeatureValue::delete(), Feature::delete()).
 * - ProductAttribute, AttributeGroup: the combinations are deleted before the hook
 *   (ProductAttribute::delete(), AttributeGroup::delete()).
 * - SpecificPriceRule: its conditions and the prices it generated are deleted before the hook
 *   (SpecificPriceRule::delete() calls deleteConditions() first).
 *
 * Pure data and pure functions: PrestaShopObjects applies them, the rules are unit tested.
 */
final class DeletionPolicy
{
    /**
     * Light classes, by exact class name (a core override keeps the name; a module subclass is
     * not checked, so not allowed):
     * - Manufacturer, Supplier: products keep their id_manufacturer / product_supplier rows (the
     *   core delete does not touch them), so the same id links them again. Not light when a cart
     *   rule condition names them (CartRule::cleanProductRuleIntegrity() rewrites the conditions of
     *   every cart rule after the delete). The logo file is removed by deleteImage(): not restored.
     *   The addresses of a brand are deleted one by one (Address), each restorable.
     * - Address: reaches parent::delete() only when no order uses it (otherwise it is flagged
     *   deleted, an update). Carts not yet ordered lose it before the hook (deleteCartAddress()).
     * - CartRule: parent::delete() runs first, then its restriction rows are deleted by SQL: they are
     *   read at the hook and recreated (LINKED_ROWS).
     * - CMS: parent::delete() then cleanPositions(): the position is put back. The footer link
     *   blocks the page was in are put back too, when nobody changed them since.
     * - CMSCategory: only when empty (CMSCategory::delete() deletes its pages and sub-categories
     *   first, each one reported here: see parentsLosingChildren()).
     * - Meta: parent::delete() then Tools::generateHtaccess(), run again after the recreation.
     * - SpecificPrice: one row, no language or shop table; delete() only flushes the price caches and
     *   refreshes PS_SPECIFIC_PRICE_FEATURE_ACTIVE, which add() sets again. Only a price written by hand
     *   (see HEAVY_WHEN_SET): one a catalog price rule generated is written again by the rule, and one
     *   of a cart belongs to that cart. Its product, combination and customer must still exist (OWNERS).
     */
    public const RESTORABLE = ['Address', 'CartRule', 'CMS', 'CMSCategory', 'Manufacturer', 'Meta', 'SpecificPrice', 'Supplier'];

    /**
     * Fields that make one object of a light class heavy when they hold anything but 0 or "".
     */
    public const HEAVY_WHEN_SET = [
        'SpecificPrice' => ['id_specific_price_rule', 'id_cart'],
    ];

    /** Why a deletion cannot be undone (DELETE payload). */
    public const REASON_NOT_LIGHT = 'not_light';
    public const REASON_CART_RULE_CONDITIONS = 'cart_rule_conditions';
    public const REASON_NOT_EMPTY = 'not_empty';
    public const REASON_PARTIAL = 'removed_from_some_shops';
    public const REASON_SNAPSHOT_FAILED = 'snapshot_failed';
    /** A customer deleted by the call: nothing of them is kept (GDPR). */
    public const REASON_ERASED = 'personal_data_erased';
    /** Too many rows linked to it (carts of a cart rule) to keep them in the history. */
    public const REASON_TOO_MANY_LINKS = 'too_many_links';
    /** A row of a module table holding a credential (token, key...), which the history never keeps. */
    public const REASON_CREDENTIALS = 'holds_credentials';

    /** What a recreation does not give back (shown in the preview). */
    public const NOT_RESTORED_LOGO = 'logo';
    public const NOT_RESTORED_OPEN_CARTS = 'open_carts';

    /** What stands in the way of a recreation (preview conflicts). */
    public const CONFLICT_EXISTS_AGAIN = 'exists_again';
    public const CONFLICT_OWNER_DELETED = 'owner_deleted_since';
    public const CONFLICT_LINKED_ROWS_EXIST = 'linked_rows_exist';
    public const CONFLICT_LINK_BLOCK_CHANGED = 'link_block_changed_since';
    /** Another specific price for the same buyers, quantity and dates was written since (also checked on an update undo). */
    public const CONFLICT_OVERLAPPING_PRICE = 'overlapping_price_since';

    /**
     * Cart rule conditions that make a brand or supplier not light: the "type" of
     * cart_rule_product_rule that CartRule::cleanProductRuleIntegrity() cleans for that class.
     */
    public const CART_RULE_CONDITION_TYPES = [
        'Manufacturer' => 'manufacturers',
        'Supplier' => 'suppliers',
    ];

    /** Logo files removed by deleteImage(), by class: constant name of the image directory. */
    public const LOGO_DIRECTORIES = [
        'Manufacturer' => '_PS_MANU_IMG_DIR_',
        'Supplier' => '_PS_SUPP_IMG_DIR_',
    ];

    /** Always shown for these classes: lost before the hook, so not known. */
    public const ALWAYS_NOT_RESTORED = [
        'Address' => [self::NOT_RESTORED_OPEN_CARTS],
    ];

    /**
     * Rows deleted by SQL after the hook, read at the hook and recreated with the object, in this
     * order. {prefix} and {id} are replaced (the id is an int).
     */
    public const LINKED_ROWS = [
        'CartRule' => [
            'cart_rule_shop' => 'SELECT * FROM `{prefix}cart_rule_shop` WHERE `id_cart_rule` = {id}',
            'cart_rule_carrier' => 'SELECT * FROM `{prefix}cart_rule_carrier` WHERE `id_cart_rule` = {id}',
            'cart_rule_group' => 'SELECT * FROM `{prefix}cart_rule_group` WHERE `id_cart_rule` = {id}',
            'cart_rule_country' => 'SELECT * FROM `{prefix}cart_rule_country` WHERE `id_cart_rule` = {id}',
            'cart_rule_combination' => 'SELECT * FROM `{prefix}cart_rule_combination` WHERE `id_cart_rule_1` = {id} OR `id_cart_rule_2` = {id}',
            'cart_rule_product_rule_group' => 'SELECT * FROM `{prefix}cart_rule_product_rule_group` WHERE `id_cart_rule` = {id}',
            'cart_rule_product_rule' => 'SELECT r.* FROM `{prefix}cart_rule_product_rule` r'
                . ' INNER JOIN `{prefix}cart_rule_product_rule_group` g ON g.`id_product_rule_group` = r.`id_product_rule_group`'
                . ' WHERE g.`id_cart_rule` = {id}',
            'cart_rule_product_rule_value' => 'SELECT v.* FROM `{prefix}cart_rule_product_rule_value` v'
                . ' INNER JOIN `{prefix}cart_rule_product_rule` r ON r.`id_product_rule` = v.`id_product_rule`'
                . ' INNER JOIN `{prefix}cart_rule_product_rule_group` g ON g.`id_product_rule_group` = r.`id_product_rule_group`'
                . ' WHERE g.`id_cart_rule` = {id}',
            // Carts (ordered or not) that held the code.
            'cart_cart_rule' => 'SELECT * FROM `{prefix}cart_cart_rule` WHERE `id_cart_rule` = {id}',
        ],
    ];

    /** Linked rows with an id of their own: refused when that id is taken again. */
    public const LINKED_ROW_IDS = [
        'cart_rule_product_rule_group' => 'id_product_rule_group',
        'cart_rule_product_rule' => 'id_product_rule',
    ];

    /** Field => class it belongs to: the recreation is refused when that object is gone. */
    public const OWNERS = [
        'Address' => ['id_customer' => 'Customer'],
        'CartRule' => ['id_customer' => 'Customer'],
        'CMS' => ['id_cms_category' => 'CMSCategory'],
        'CMSCategory' => ['id_parent' => 'CMSCategory'],
        'SpecificPrice' => ['id_product' => 'Product', 'id_product_attribute' => 'Combination', 'id_customer' => 'Customer'],
    ];

    /** Field => container class: a container deleted with what it holds is not light. */
    public const CONTAINERS = [
        'CMS' => ['id_cms_category' => 'CMSCategory'],
        'CMSCategory' => ['id_parent' => 'CMSCategory'],
    ];

    /** Classes whose position the core renumbers on delete: field that groups the siblings. */
    public const POSITION_SCOPES = [
        'CMS' => 'id_cms_category',
        'CMSCategory' => 'id_parent',
    ];

    public static function isRestorable(string $class): bool
    {
        return in_array($class, self::RESTORABLE, true);
    }

    /**
     * Whether this object of a light class is heavy all the same, from its values read at the hook.
     *
     * @param array<string, string|null> $fields
     */
    public static function isHeavyObject(string $class, array $fields): bool
    {
        foreach (self::HEAVY_WHEN_SET[$class] ?? [] as $field) {
            $value = trim((string) ($fields[$field] ?? ''));
            if ('' !== $value && '0' !== $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * Containers deleted in the same call as something they held (a CMS category deleted with its
     * pages): "Class:id" references.
     *
     * @param list<array{class: string, id: int, state: array{fields: array<string, string|null>, lang: array<string, array<int, string|null>>}|null}> $deleted
     *
     * @return list<string>
     */
    public static function parentsLosingChildren(array $deleted): array
    {
        $refs = [];
        foreach ($deleted as $object) {
            $refs[$object['class'] . ':' . $object['id']] = true;
        }
        $parents = [];
        foreach ($deleted as $object) {
            foreach (self::CONTAINERS[$object['class']] ?? [] as $field => $containerClass) {
                $idParent = (int) ($object['state']['fields'][$field] ?? 0);
                $ref = $containerClass . ':' . $idParent;
                if ($idParent > 0 && isset($refs[$ref]) && $ref !== $object['class'] . ':' . $object['id']) {
                    $parents[$ref] = true;
                }
            }
        }

        return array_keys($parents);
    }
}
