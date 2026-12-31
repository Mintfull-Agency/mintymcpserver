<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * Rows of module tables written by SQL (SqlWrites): read them, and put them back on undo. Kept
 * behind an interface so the recording and revert rules are unit tested.
 *
 * Tables are named without the prefix, keys as TableRow::key() gives them.
 */
interface TableRows
{
    /**
     * Columns of the primary key of the table, in index order; null when the table does not exist
     * or has no primary key.
     *
     * @return list<string>|null
     */
    public function primaryKey(string $table): ?array;

    /**
     * Unique indexes of the table other than the primary key, each as its columns in index order.
     *
     * @return list<list<string>>
     */
    public function uniqueKeys(string $table): array;

    /**
     * The key of a row holding these values in these columns, or null when there is none.
     *
     * @param array<string, string> $values
     *
     * @return array<string, string>|null
     */
    public function keyOf(string $table, array $values): ?array;

    /**
     * The row as stored now, read past every cache, or null when there is none with this key. Only
     * the columns the history may write back: not the generated columns, nor the columns the
     * database sets itself on update (ON UPDATE CURRENT_TIMESTAMP).
     *
     * @param array<string, string> $key
     *
     * @return array<string, string|null>|null
     */
    public function read(string $table, array $key): ?array;

    /**
     * Writes these columns of the row, the others keep their values.
     *
     * @param array<string, string> $key
     * @param array<string, string|null> $values
     */
    public function update(string $table, array $key, array $values): bool;

    /**
     * @param array<string, string|null> $row every column, key included
     */
    public function insert(string $table, array $row): bool;

    /**
     * @param array<string, string> $key
     */
    public function delete(string $table, array $key): bool;
}
