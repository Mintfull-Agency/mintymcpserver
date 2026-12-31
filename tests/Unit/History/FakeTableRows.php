<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\TableRow;
use Mintfull\MintyMcpServer\History\TableRows;

/**
 * In-memory module tables: rows by table, then by key.
 */
final class FakeTableRows implements TableRows
{
    /** @var array<string, list<string>> primary key of each table */
    public array $keys = [
        'cpl_video' => ['id_video'],
        'cpl_video_product' => ['id_video', 'id_product'],
        'retractation_request' => ['id_request'],
        'cpl_token' => ['token'],
        'cpl_subscriber' => ['email'],
    ];

    /** @var array<string, list<list<string>>> unique indexes other than the primary key */
    public array $uniques = [
        'cpl_video' => [['code']],
    ];

    /** @var array<string, array<string, array<string, string|null>>> by table, then TableRow::keyText() */
    public array $rows = [];

    /** @var list<string> "update|insert|delete table key", in order */
    public array $writes = [];

    public bool $failWrites = false;

    /**
     * @param array<string, string|null> $row every column, key included
     */
    public function put(string $table, array $row): void
    {
        $this->rows[$table][$this->textKey($table, $row)] = $row;
    }

    /**
     * @param array<string, int|string> $key
     *
     * @return array<string, string|null>|null
     */
    public function row(string $table, array $key): ?array
    {
        return $this->rows[$table][TableRow::keyText(array_map('strval', $key))] ?? null;
    }

    public function primaryKey(string $table): ?array
    {
        return $this->keys[$table] ?? null;
    }

    public function uniqueKeys(string $table): array
    {
        return $this->uniques[$table] ?? [];
    }

    public function keyOf(string $table, array $values): ?array
    {
        foreach ($this->rows[$table] ?? [] as $row) {
            if ([] === array_diff_assoc($values, array_intersect_key($row, $values)) && count(array_intersect_key($row, $values)) === count($values)) {
                $key = [];
                foreach ($this->keys[$table] ?? [] as $column) {
                    $key[$column] = (string) ($row[$column] ?? '');
                }

                return $key;
            }
        }

        return null;
    }

    public function read(string $table, array $key): ?array
    {
        return $this->rows[$table][TableRow::keyText($key)] ?? null;
    }

    public function update(string $table, array $key, array $values): bool
    {
        $this->writes[] = 'update ' . $table . ' ' . TableRow::keyText($key);
        $current = $this->read($table, $key);
        if ($this->failWrites || null === $current) {
            return false;
        }
        $this->rows[$table][TableRow::keyText($key)] = array_merge($current, $values);

        return true;
    }

    public function insert(string $table, array $row): bool
    {
        $text = $this->textKey($table, $row);
        $this->writes[] = 'insert ' . $table . ' ' . $text;
        if ($this->failWrites || isset($this->rows[$table][$text])) {
            return false;
        }
        $this->rows[$table][$text] = $row;

        return true;
    }

    public function delete(string $table, array $key): bool
    {
        $this->writes[] = 'delete ' . $table . ' ' . TableRow::keyText($key);
        if ($this->failWrites) {
            return false;
        }
        unset($this->rows[$table][TableRow::keyText($key)]);

        return true;
    }

    /**
     * @param array<string, string|null> $row
     */
    private function textKey(string $table, array $row): string
    {
        $key = [];
        foreach ($this->keys[$table] ?? [] as $column) {
            $key[$column] = (string) ($row[$column] ?? '');
        }

        return TableRow::keyText($key);
    }
}
