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

    public function __construct(private readonly \Db $db)
    {
    }

    public function primaryKey(string $table): ?array
    {
        if (!TableRow::isTableName($table)) {
            return null;
        }
        if (!array_key_exists($table, $this->keys)) {
            $this->keys[$table] = $this->readPrimaryKey($table);
        }

        return $this->keys[$table];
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
        foreach ($row as $column => $value) {
            $values[(string) $column] = null === $value ? null : (is_scalar($value) ? (string) $value : null);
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
        $done = $this->db->update($table, $data, $where, 1, false, false);
        $this->forgetObjects();

        return $done;
    }

    public function insert(string $table, array $row): bool
    {
        $data = TableRow::isTableName($table) ? $this->data($row) : null;
        if (null === $data || [] === $data) {
            return false;
        }
        $done = $this->db->insert($table, $data, false, false);
        $this->forgetObjects();

        return $done;
    }

    public function delete(string $table, array $key): bool
    {
        $where = $this->where($table, $key);
        if (null === $where) {
            return false;
        }
        $done = $this->db->delete($table, $where, 1, false);
        $this->forgetObjects();

        return $done;
    }

    /**
     * @return list<string>|null
     */
    private function readPrimaryKey(string $table): ?array
    {
        try {
            $rows = $this->db->executeS('SHOW KEYS FROM `' . _DB_PREFIX_ . $table . '` WHERE `Key_name` = \'PRIMARY\'', true, false);
        } catch (\Throwable) {
            // The table does not exist (PrestaShop throws in debug mode, returns false otherwise).
            return null;
        }
        if (!is_array($rows) || [] === $rows) {
            return null;
        }
        usort($rows, static fn (array $a, array $b): int => (int) ($a['Seq_in_index'] ?? 0) <=> (int) ($b['Seq_in_index'] ?? 0));
        $columns = [];
        foreach ($rows as $row) {
            $column = (string) ($row['Column_name'] ?? '');
            if (!TableRow::isColumnName($column)) {
                return null;
            }
            $columns[] = $column;
        }

        return $columns;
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
