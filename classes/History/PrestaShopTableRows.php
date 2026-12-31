<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * TableRows on the PrestaShop database. Table and column names are checked against TableRow
 * patterns before they reach a query, values are escaped.
 */
final class PrestaShopTableRows implements TableRows
{
    /** @var array<string, list<string>|null> primary keys read during this request, by table */
    private array $keys = [];

    /** @var array<string, list<list<string>>> other unique indexes read during this request, by table */
    private array $uniqueKeys = [];

    /** @var array<string, list<string>> columns the database writes itself, by table */
    private array $skipped = [];

    public function __construct(private readonly \Db $db)
    {
    }

    public function primaryKey(string $table): ?array
    {
        if (!TableRow::isTableName($table)) {
            return null;
        }
        if (!array_key_exists($table, $this->keys)) {
            $this->keys[$table] = $this->readKeys($table);
            if (null !== $this->keys[$table]) {
                $this->skipped[$table] = $this->readSkippedColumns($table, $this->keys[$table]);
            }
        }

        return $this->keys[$table];
    }

    public function uniqueKeys(string $table): array
    {
        if (null === $this->primaryKey($table)) {
            return [];
        }

        return $this->uniqueKeys[$table] ?? [];
    }

    public function keyOf(string $table, array $values): ?array
    {
        $primary = $this->primaryKey($table);
        if (null === $primary || [] === $values) {
            return null;
        }
        $conditions = [];
        foreach ($values as $column => $value) {
            if (!TableRow::isColumnName($column)) {
                return null;
            }
            $conditions[] = '`' . $column . '` = \'' . pSQL($value, true) . '\'';
        }
        $row = $this->db->getRow('SELECT `' . implode('`, `', $primary) . '` FROM `' . _DB_PREFIX_ . $table . '` WHERE ' . implode(' AND ', $conditions), false);
        if (!is_array($row) || [] === $row) {
            return null;
        }
        $key = [];
        foreach ($primary as $column) {
            $key[$column] = (string) ($row[$column] ?? '');
        }

        return $key;
    }

    public function read(string $table, array $key): ?array
    {
        $where = $this->where($table, $key);
        if (null === $where) {
            return null;
        }
        // No query cache: the row is read before and after a write of the same request.
        $row = $this->db->getRow('SELECT * FROM `' . _DB_PREFIX_ . $table . '` WHERE ' . $where, false);
        if (!is_array($row) || [] === $row) {
            return null;
        }
        $values = [];
        $skipped = $this->skipped[$table] ?? [];
        foreach ($row as $column => $value) {
            if (!in_array((string) $column, $skipped, true)) {
                $values[(string) $column] = null === $value ? null : (is_scalar($value) ? (string) $value : null);
            }
        }

        return $values;
    }

    public function update(string $table, array $key, array $values): bool
    {
        $where = $this->where($table, $key);
        if (null === $where || [] === $values) {
            return false;
        }
        $data = $this->data($values);
        if (null === $data) {
            return false;
        }
        // use_cache on for the writes: it is what makes Db drop the cached reads of the table.
        $done = $this->db->update($table, $data, $where, 1, false, true);
        $this->forgetObjects();

        return $done;
    }

    public function insert(string $table, array $row): bool
    {
        $data = TableRow::isTableName($table) ? $this->data($row) : null;
        if (null === $data || [] === $data) {
            return false;
        }
        $done = $this->db->insert($table, $data, false, true);
        $this->forgetObjects();

        return $done;
    }

    public function delete(string $table, array $key): bool
    {
        $where = $this->where($table, $key);
        if (null === $where) {
            return false;
        }
        $done = $this->db->delete($table, $where, 1, true);
        $this->forgetObjects();

        return $done;
    }

    /**
     * Reads the primary key, and keeps the other unique indexes for uniqueKeys().
     *
     * @return list<string>|null
     */
    private function readKeys(string $table): ?array
    {
        try {
            $rows = $this->db->executeS('SHOW KEYS FROM `' . _DB_PREFIX_ . $table . '` WHERE `Non_unique` = 0', true, false);
        } catch (\Throwable) {
            // The table does not exist (PrestaShop throws in debug mode, returns false otherwise).
            return null;
        }
        if (!is_array($rows) || [] === $rows) {
            return null;
        }
        usort($rows, static fn (array $a, array $b): int => (int) ($a['Seq_in_index'] ?? 0) <=> (int) ($b['Seq_in_index'] ?? 0));
        $indexes = [];
        foreach ($rows as $row) {
            $column = (string) ($row['Column_name'] ?? '');
            if (!TableRow::isColumnName($column)) {
                return null;
            }
            $indexes[(string) ($row['Key_name'] ?? '')][] = $column;
        }
        $primary = $indexes['PRIMARY'] ?? null;
        unset($indexes['PRIMARY']);
        $this->uniqueKeys[$table] = array_values($indexes);

        return $primary;
    }

    /**
     * Generated columns, and columns the database sets itself on update: an undo cannot write them.
     *
     * @param list<string> $primary kept in any case
     *
     * @return list<string>
     */
    private function readSkippedColumns(string $table, array $primary): array
    {
        try {
            $columns = $this->db->executeS('SHOW COLUMNS FROM `' . _DB_PREFIX_ . $table . '`', true, false);
        } catch (\Throwable) {
            return [];
        }
        $skipped = [];
        foreach (is_array($columns) ? $columns : [] as $column) {
            $name = (string) ($column['Field'] ?? '');
            // "VIRTUAL GENERATED", "STORED GENERATED" (MySQL), "PERSISTENT GENERATED" (MariaDB), not
            // MySQL's "DEFAULT_GENERATED" of a default value; "on update current_timestamp()".
            if (!in_array($name, $primary, true) && 1 === preg_match('/\b(VIRTUAL|STORED|PERSISTENT) GENERATED\b|\bon update\b/i', (string) ($column['Extra'] ?? ''))) {
                $skipped[] = $name;
            }
        }

        return $skipped;
    }

    /**
     * @param array<string, string> $key
     */
    private function where(string $table, array $key): ?string
    {
        $primary = $this->primaryKey($table);
        if (null === $primary || null === TableRow::key($key, $primary)) {
            return null;
        }
        $conditions = [];
        foreach ($primary as $column) {
            $conditions[] = '`' . $column . '` = \'' . pSQL($key[$column], true) . '\'';
        }

        return implode(' AND ', $conditions);
    }

    /**
     * Values as SQL literals: with its null_values flag, Db would also turn every '' into NULL,
     * and without it every NULL into ''. Both sides must come back exactly as they were.
     *
     * @param array<string, string|null> $values
     *
     * @return array<string, array{type: string, value: string}>|null
     */
    private function data(array $values): ?array
    {
        $data = [];
        foreach ($values as $column => $value) {
            if (!TableRow::isColumnName($column)) {
                return null;
            }
            $data[$column] = ['type' => 'sql', 'value' => null === $value ? 'NULL' : '\'' . pSQL($value, true) . '\''];
        }

        return $data;
    }

    /**
     * An ObjectModel of the module may read the same table: the copies PrestaShop keeps of loaded
     * objects would hide the row put back until the end of the request.
     */
    private function forgetObjects(): void
    {
        \Cache::clean('objectmodel_*');
    }
}
