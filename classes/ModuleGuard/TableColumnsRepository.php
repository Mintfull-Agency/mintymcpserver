<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ModuleGuard;

use Db;

/**
 * Columns of the shop's tables, read from information_schema.
 */
class TableColumnsRepository
{
    public function __construct(private readonly Db $db)
    {
    }

    /**
     * @param list<string> $tables table names without the shop prefix
     *
     * @return array<string, list<string>> lower-cased column names by table name (without prefix), for the tables that exist
     *
     * @throws \RuntimeException when information_schema cannot be read
     */
    public function columns(array $tables): array
    {
        if ([] === $tables) {
            return [];
        }
        $byFullName = [];
        $names = [];
        foreach ($tables as $table) {
            // Lower case only to map the rows back: the query compares the exact names.
            $byFullName[strtolower(_DB_PREFIX_ . $table)] = $table;
            $names[] = "'" . pSQL(_DB_PREFIX_ . $table) . "'";
        }
        // A plain TABLE_NAME comparison lets MySQL and MariaDB open only these tables, not every
        // table definition of the schema (as a function on TABLE_NAME would).
        $rows = $this->db->executeS(
            'SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode(',', $names) . ')',
            true,
            false
        );
        if (!is_array($rows)) {
            throw new \RuntimeException('information_schema.COLUMNS could not be read: ' . $this->db->getMsgError());
        }

        $columns = [];
        foreach ($rows as $row) {
            $table = $byFullName[strtolower((string) $row['table_name'])] ?? null;
            if (null !== $table) {
                $columns[$table][] = strtolower((string) $row['column_name']);
            }
        }

        return $columns;
    }
}
