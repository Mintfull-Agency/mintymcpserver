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
 * these maps has no tool right to check against: only a super administrator, in the back office,
 * can undo such a creation or deletion.
 *
 * A module covers the ObjectModel classes of its own that its tool creates with
 * ToolDefinition::$objectRights, read for the change sets of that tool only. Core classes keep
 * the rules below: a tool cannot declare rights for them (ToolRegistry refuses it).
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
     * @param ToolDefinition|null $tool the tool that made the change (HistoryAccess::rootTool()), whose
     *                                  objectRights cover the classes of its module
     */
    public static function extraRightFor(ChangeRecord $record, ?ToolDefinition $tool = null): RightInterface|false|null
    {
        // The maps name core classes, which are global: a namespaced class of a module that happens
        // to share a short name (Meta, Combination) is not covered by them.
        $class = str_contains($record->objectType, '\\') ? '' : $record->objectType;

        return match ($record->operation) {
            ChangeOperation::CREATE => self::DELETE[$class] ?? self::declaredBy($tool, $record->objectType) ?? false,
            // A deletion that cannot be undone needs nothing: the undo is refused anyway, with its reason.
            // A module class never gets here: its deletions are not restorable (DeletionPolicy::RESTORABLE).
            ChangeOperation::DELETE_UNDOABLE => self::CREATE[$class] ?? false,
            default => null,
        };
    }

    /**
     * Whether ObjectRights keeps the rule of this class, whatever a tool declares: the classes of its
     * maps and those an undo never removes. ToolRegistry refuses them in ToolDefinition::$objectRights,
     * as it refuses the other core classes.
     */
    public static function hasOwnRule(string $class): bool
    {
        $class = ltrim($class, '\\');

        return isset(self::DELETE[$class]) || isset(self::CREATE[$class]) || self::isNeverRemoved($class);
    }

    public static function isNeverRemoved(string $class): bool
    {
        return in_array(self::shortName($class), self::NEVER_REMOVED, true);
    }

    private static function declaredBy(?ToolDefinition $tool, string $class): ?RightInterface
    {
        // Checked again here: the rule of a core class never comes from a tool.
        if (null === $tool || self::hasOwnRule($class)) {
            return null;
        }

        return $tool->objectRights[$class]['delete'] ?? null;
    }

    private static function shortName(string $class): string
    {
        return substr((string) strrchr('\\' . $class, '\\'), 1);
    }
}
