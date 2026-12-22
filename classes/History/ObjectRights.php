<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\RightInterface;

/**
 * The rights an undo needs beyond those of the tool that made the change.
 *
 * Undoing a creation deletes the object, and undoing a deletion creates it again: the caller must
 * hold that right too, as if they called the matching delete or create tool. A class missing from
 * these maps has no tool right to check against, unless the tool that made the change declares one
 * for that class (ToolDefinition::$objectRights): otherwise only a super administrator, in the back
 * office, can undo such a creation or deletion.
 */
final class ObjectRights
{
    /** Class => right to delete it. */
    private const DELETE = [
        'Product' => Capability::PRODUCTS_DELETE,
        'Pack' => Capability::PRODUCTS_DELETE,
        'Combination' => Capability::PRODUCTS_UPDATE,
        // The reference a supplier gives a combination, created by combination_update.
        'ProductSupplier' => Capability::PRODUCTS_UPDATE,
        // As catalog_delete_product_images, which also needs the right to delete products.
        'Image' => Capability::PRODUCTS_DELETE,
        'SpecificPrice' => Capability::PRODUCTS_UPDATE,
        'Category' => Capability::CATEGORIES_DELETE,
        'Address' => Capability::ADDRESSES_DELETE,
        'CartRule' => Capability::CART_RULES_DELETE,
        'CMS' => Capability::CMS_DELETE,
        'CMSCategory' => Capability::CMS_DELETE,
        'Feature' => Capability::FEATURES_DELETE,
        'FeatureValue' => Capability::FEATURES_DELETE,
        'AttributeGroup' => Capability::ATTRIBUTES_DELETE,
        'ProductAttribute' => Capability::ATTRIBUTES_DELETE,
        'Manufacturer' => Capability::BRANDS_DELETE,
        'Supplier' => Capability::SUPPLIERS_DELETE,
        'SpecificPriceRule' => Capability::PRICE_RULES_DELETE,
        'OrderState' => Capability::ORDER_STATUSES_DELETE,
        'OrderReturnState' => Capability::ORDER_STATUSES_DELETE,
        'Meta' => Capability::SEO_UPDATE,
    ];

    /** Class => right to create it. */
    private const CREATE = [
        'Product' => Capability::PRODUCTS_CREATE,
        'Pack' => Capability::PRODUCTS_CREATE,
        'Combination' => Capability::PRODUCTS_UPDATE,
        'Image' => Capability::PRODUCTS_UPDATE,
        'SpecificPrice' => Capability::PRODUCTS_UPDATE,
        'Category' => Capability::CATEGORIES_CREATE,
        'Customer' => Capability::CUSTOMERS_CREATE,
        'Address' => Capability::ADDRESSES_CREATE,
        'CartRule' => Capability::CART_RULES_CREATE,
        'CMS' => Capability::CMS_CREATE,
        'CMSCategory' => Capability::CMS_CREATE,
        'Feature' => Capability::FEATURES_CREATE,
        'FeatureValue' => Capability::FEATURES_CREATE,
        'AttributeGroup' => Capability::ATTRIBUTES_CREATE,
        'ProductAttribute' => Capability::ATTRIBUTES_CREATE,
        'Manufacturer' => Capability::BRANDS_CREATE,
        'Supplier' => Capability::SUPPLIERS_CREATE,
        'SpecificPriceRule' => Capability::PRICE_RULES_CREATE,
        'OrderState' => Capability::ORDER_STATUSES_CREATE,
        'OrderReturnState' => Capability::ORDER_STATUSES_CREATE,
        'Meta' => Capability::SEO_UPDATE,
    ];

    /**
     * Accounts and documents of real people: an undo never removes them (the customer may already
     * use the account), the delete tools do, with their own checks.
     */
    private const NEVER_REMOVED = ['Customer'];

    /**
     * The extra right an undo of this record needs, false when no tool right covers it, null when
     * none is needed.
     *
     * @param ToolDefinition|null $tool the tool that made the change: its objectRights cover the classes of its module
     */
    public static function extraRightFor(ChangeRecord $record, ?ToolDefinition $tool = null): RightInterface|false|null
    {
        // The maps name core classes, which are global: a namespaced class of a module that happens
        // to share a short name (Meta, Combination) is not covered by them.
        $class = str_contains($record->objectType, '\\') ? '' : $record->objectType;

        return match ($record->operation) {
            // ToolRegistry refuses objectRights on a class of these maps, a core class or a class of another
            // module than the tool's: a module never lowers a right it does not own. The declared right covers
            // every object of its class the call creates, whatever code of the module created it.
            ChangeOperation::CREATE => self::DELETE[$class] ?? $tool?->objectRights[$record->objectType]['delete'] ?? false,
            // A deletion that cannot be undone needs nothing: the undo is refused anyway, with its reason.
            ChangeOperation::DELETE_UNDOABLE => self::CREATE[$class] ?? false,
            default => null,
        };
    }

    /**
     * Whether the server sets the undo rights of this class itself (core class of the maps, or never removed).
     */
    public static function isCovered(string $class): bool
    {
        return isset(self::DELETE[$class]) || isset(self::CREATE[$class]) || self::isNeverRemoved($class);
    }

    public static function isNeverRemoved(string $class): bool
    {
        if (in_array(self::shortName($class), self::NEVER_REMOVED, true)) {
            return true;
        }
        // A subclass (MyCustomer extends Customer) is still a customer account.
        foreach (self::NEVER_REMOVED as $neverRemoved) {
            if (is_a($class, $neverRemoved, true)) {
                return true;
            }
        }

        return false;
    }

    private static function shortName(string $class): string
    {
        return substr((string) strrchr('\\' . $class, '\\'), 1);
    }
}
