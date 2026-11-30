<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * The SQL around a deletion the history can undo: what the core deletes by SQL next to the object
 * (DeletionPolicy::LINKED_ROWS, positions), read before and written back after the recreation.
 */
class DeletedObjectRepository
{
    /** Above this many linked rows of one kind, the deletion is not kept as undoable. */
    public const MAX_LINKED_ROWS = 2000;

    public function __construct(private readonly \Db $db)
    {
    }

    public function exists(string $table, string $primary, int $id): bool
    {
        return false !== $this->db->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . bqSQL($table) . '` WHERE `' . bqSQL($primary) . '` = ' . $id,
            false
        );
    }

    /**
     * @return list<int>
     */
    public function shopsOf(string $table, string $primary, int $id): array
    {
        $rows = $this->db->executeS(
            'SELECT `id_shop` FROM `' . _DB_PREFIX_ . bqSQL($table) . '_shop` WHERE `' . bqSQL($primary) . '` = ' . $id . ' ORDER BY `id_shop`',
            true,
            false
        );

        return array_map(static fn (array $row): int => (int) $row['id_shop'], is_array($rows) ? $rows : []);
    }

    /**
     * Cart rule conditions naming the object (CartRule::cleanProductRuleIntegrity() removes them).
     */
    public function cartRuleConditionCount(string $type, int $id): int
    {
        return (int) $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'cart_rule_product_rule_value` v'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'cart_rule_product_rule` r ON r.`id_product_rule` = v.`id_product_rule`'
            . ' WHERE r.`type` = \'' . pSQL($type) . '\' AND v.`id_item` = ' . $id,
            false
        );
    }

    /**
     * @return array<string, list<array<string, string|null>>>|null rows by table, in the order of DeletionPolicy::LINKED_ROWS; null when one kind holds more than MAX_LINKED_ROWS rows
     */
    public function linkedRows(string $class, int $id): ?array
    {
        $rows = [];
        foreach (DeletionPolicy::LINKED_ROWS[$class] ?? [] as $table => $query) {
            // Counted first: a cart rule used by thousands of carts would be read whole otherwise.
            $count = (int) $this->db->getValue(strtr(preg_replace('/^SELECT \*/', 'SELECT COUNT(*)', $query) ?? $query, ['{prefix}' => _DB_PREFIX_, '{id}' => (string) $id]), false);
            if ($count > self::MAX_LINKED_ROWS) {
                return null;
            }
            $found = $this->db->executeS(strtr($query, ['{prefix}' => _DB_PREFIX_, '{id}' => (string) $id]), true, false);
            $rows[$table] = [];
            foreach (is_array($found) ? $found : [] as $row) {
                $rows[$table][] = array_map(static fn (mixed $value): ?string => null === $value ? null : (string) $value, $row);
            }
        }

        return $rows;
    }

    /**
     * Whether a linked row with an id of its own (a cart rule condition group) has that id again.
     *
     * @param array<string, list<array<string, string|null>>> $rows
     */
    public function linkedRowIdsTaken(array $rows): bool
    {
        foreach (DeletionPolicy::LINKED_ROW_IDS as $table => $primary) {
            $ids = array_map(static fn (array $row): int => (int) ($row[$primary] ?? 0), $rows[$table] ?? []);
            $ids = array_filter($ids, static fn (int $id): bool => $id > 0);
            if ([] !== $ids && (int) $this->db->getValue(
                'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . bqSQL($table) . '` WHERE `' . bqSQL($primary) . '` IN (' . implode(', ', $ids) . ')',
                false
            ) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Writes the rows back, one by one (a column named "type" would make Db::insert() read a list
     * of rows as one row). A row already there is left as it is.
     *
     * @param array<string, list<array<string, string|null>>> $rows
     *
     * @throws \RuntimeException
     */
    public function insertLinkedRows(array $rows): void
    {
        foreach ($rows as $table => $list) {
            if (!is_string($table) || !\Validate::isTableOrIdentifier($table)) {
                continue;
            }
            foreach ($list as $row) {
                $values = [];
                foreach ($row as $column => $value) {
                    if (\Validate::isTableOrIdentifier((string) $column)) {
                        $values[(string) $column] = pSQL((string) $value);
                    }
                }
                if ([] !== $values && !$this->db->insert($table, $values, false, false, \Db::INSERT_IGNORE)) {
                    throw new \RuntimeException(sprintf('A row of %s could not be written back.', $table));
                }
            }
        }
    }

    public function linkBlockContent(int $idBlock): ?string
    {
        if (!$this->db->executeS('SHOW TABLES LIKE "' . pSQL(_DB_PREFIX_ . 'link_block') . '"', true, false)) {
            return null;
        }
        $content = $this->db->getValue('SELECT `content` FROM `' . _DB_PREFIX_ . 'link_block` WHERE `id_link_block` = ' . $idBlock, false);

        return false === $content || null === $content ? null : (string) $content;
    }

    /**
     * Puts the object back at its place among its siblings: the core delete renumbered them
     * (cleanPositions), the core add() put it last.
     */
    public function putAtPosition(string $table, string $primary, string $scopeField, int $scopeValue, int $id, int $position): void
    {
        $prefixed = '`' . _DB_PREFIX_ . bqSQL($table) . '`';
        $this->db->execute(
            'UPDATE ' . $prefixed . ' SET `position` = `position` + 1'
            . ' WHERE `' . bqSQL($scopeField) . '` = ' . $scopeValue . ' AND `position` >= ' . $position . ' AND `' . bqSQL($primary) . '` != ' . $id
        );
        $this->db->update($table, ['position' => $position], '`' . bqSQL($primary) . '` = ' . $id);
    }
}
