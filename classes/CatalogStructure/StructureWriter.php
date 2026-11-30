<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

use Mintfull\MintyMcpServer\Cms\SiblingOrder;
use Mintfull\MintyMcpServer\Support\ObjectValidator;

/**
 * Write steps shared by the services of the catalog structure: validation with the core rules,
 * add / update / delete through the ObjectModel (so its hooks run), and positions.
 */
abstract class StructureWriter
{
    private const POSITION_CHUNK = 500;

    public function __construct(protected readonly \Db $db)
    {
    }

    /**
     * @param array<string, string> $argumentNames ObjectModel property => tool argument
     */
    protected function save(\ObjectModel $object, array $argumentNames, string $what): void
    {
        ObjectValidator::assertValid($object, $argumentNames);
        $saved = $object->id ? $object->update() : $object->add();
        if (!$saved) {
            throw new \RuntimeException(sprintf('The %s could not be saved.', $what));
        }
    }

    /**
     * @param array<int, string>|null $values
     */
    protected static function setLang(\ObjectModel $object, string $property, ?array $values): void
    {
        if (null === $values) {
            return;
        }
        $current = is_array($object->{$property} ?? null) ? $object->{$property} : [];
        foreach ($values as $idLang => $value) {
            $current[(int) $idLang] = $value;
        }
        $object->{$property} = $current;
    }

    /**
     * Puts an item at a 1-based place among the items of the shop, and writes the new order.
     * Positions are shared by every shop, as in the back office (0-based in the tables).
     *
     * @param array{all: list<int>, on_shop: list<int>} $order
     */
    protected function writePosition(string $table, string $key, string $where, array $order, int $id, int $position): void
    {
        // One UPDATE per chunk of siblings (not one per sibling: a feature can hold thousands of values).
        $column = '`' . bqSQL($key) . '`';
        foreach (array_chunk(SiblingOrder::place($order['all'], $order['on_shop'], $id, $position), self::POSITION_CHUNK, true) as $chunk) {
            $cases = '';
            foreach ($chunk as $index => $sibling) {
                $cases .= ' WHEN ' . (int) $sibling . ' THEN ' . (int) $index;
            }
            $this->db->execute(
                'UPDATE `' . _DB_PREFIX_ . bqSQL($table) . '` SET `position` = CASE ' . $column . $cases . ' END'
                . ' WHERE ' . $column . ' IN (' . implode(',', array_map('intval', $chunk)) . ')' . ('' === $where ? '' : ' AND ' . $where)
            );
        }
    }

    /**
     * Positions are written in SQL, as the core does: send the hooks update() would.
     */
    protected static function notifyUpdate(\ObjectModel $object): void
    {
        \Hook::exec('actionObjectUpdateAfter', ['object' => $object]);
        \Hook::exec('actionObject' . get_class($object) . 'UpdateAfter', ['object' => $object]);
    }
}
