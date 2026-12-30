<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * What a tool did to one object, as recorded in the history.
 */
enum ChangeOperation: string
{
    /** Fields of an existing object changed: put back the old values. */
    case UPDATE = 'update';
    /** The tool created the object: remove it, if nobody changed it since. */
    case CREATE = 'create';
    /**
     * The tool deleted an object that cannot be recreated (heavy class, or see the reason in the
     * payload): kept for traceability, and the whole change set is not undoable.
     */
    case DELETE = 'delete';
    /** A configuration value changed: put back the old value, or remove it if it did not exist. */
    case CONFIGURATION = 'configuration';

    // ---- Product links (categories, tags, related products, features) ----
    /** The links of a product of one kind (ProductLinks::KINDS) changed: put back the set as it was. */
    case PRODUCT_LINKS = 'product_links';
    // ---- end of product links ----
    // Stock (phase 2) -----------------------------------------------------------------------
    /**
     * The available quantity of a stock line moved: undone by the opposite stock movement (sales
     * may have happened since), never by writing the old quantity back.
     */
    case STOCK = 'stock';

    // Modules (phase 2) ---------------------------------------------------------------------
    /** A module was enabled or disabled on some shops: switched back on those shops. */
    case MODULE = 'module';

    // --- Deletions that can be undone (phase 2) ---
    /**
     * The tool deleted a light object (DeletionPolicy::RESTORABLE): its full state was kept, the
     * undo recreates it with the same id. DELETE stays for the others (and for older entries).
     * The value fits the operation column, VARCHAR(16).
     */
    case DELETE_UNDOABLE = 'delete_undoable';

    // ---- Carriers ----
    /**
     * The settings of a carrier changed (Shipping\CarrierState, by id_reference): an edit may have
     * copied it to a new id_carrier, as the back office does. Undone by applying the settings
     * before the change to the version in use, never by reviving the old version.
     */
    case CARRIER = 'carrier';

    // ---- Rows of module tables (SqlWrites) ----
    /** A tool inserted a row in a table of its module by SQL: the undo deletes it, if nobody changed it since. */
    case ROW_INSERT = 'row_insert';
    /** Columns of a row of a module table changed by SQL: put back the old values. */
    case ROW_UPDATE = 'row_update';
    /** A tool deleted a row of a module table by SQL: the undo inserts it again, with the same key. */
    case ROW_DELETE = 'row_delete';

    public function isUndoable(): bool
    {
        return self::DELETE !== $this;
    }
}
