<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

/**
 * Reads a ps_prettyblocks row against the definition of its block type.
 *
 * @phpstan-type Row array{id_prettyblocks: int|string, code: string, zone_name: string, position: int|string, template?: ?string, id_lang: int|string, config?: ?string, state?: ?string}
 * @phpstan-type Entry array{path: string, name: string, declaration: array<string, mixed>, stored: mixed}
 */
final class BlockReader
{
    public function __construct(private readonly FieldValueReader $values = new FieldValueReader())
    {
    }

    /**
     * @param Row $row
     * @param array<string, mixed> $definition empty when the block type is no longer registered
     *
     * @return array<string, mixed>
     */
    public function present(array $row, array $definition): array
    {
        $fields = [];
        foreach ($this->fieldEntries($row, $definition) as $entry) {
            $fields[$entry['name']] = $this->values->read($entry['declaration'], $entry['stored']);
        }

        $items = [];
        foreach ($this->itemEntries($row, $definition) as $key => $entries) {
            $itemFields = [];
            foreach ($entries as $entry) {
                $itemFields[$entry['name']] = $this->values->read($entry['declaration'], $entry['stored']);
            }
            $items[] = ['key' => $key, 'fields' => $itemFields];
        }

        return [
            'id' => (int) $row['id_prettyblocks'],
            'type' => $row['code'],
            'type_name' => is_string($definition['name'] ?? null) ? $definition['name'] : $row['code'],
            'type_registered' => [] !== $definition,
            'zone' => $row['zone_name'],
            'position' => (int) $row['position'],
            'template' => (string) ($row['template'] ?? ''),
            'fields' => $fields,
            'items' => $items,
        ];
    }

    /**
     * @param Row $row
     * @param array<string, mixed> $definition
     *
     * @return list<array{block_id: int, path: string, label: string, type: string, text: string}>
     */
    public function texts(array $row, array $definition): array
    {
        $entries = $this->fieldEntries($row, $definition);
        foreach ($this->itemEntries($row, $definition) as $itemEntries) {
            $entries = array_merge($entries, $itemEntries);
        }

        $texts = [];
        foreach ($entries as $entry) {
            $type = FieldValueReader::normaliseType($entry['declaration']['type'] ?? null);
            if (!$this->values->isText($type)) {
                continue;
            }
            $text = $this->values->readText($entry['declaration'], $entry['stored']);
            if ('' === $text) {
                continue;
            }
            $label = $entry['declaration']['label'] ?? '';
            $texts[] = [
                'block_id' => (int) $row['id_prettyblocks'],
                'path' => $entry['path'],
                'label' => is_string($label) ? $label : '',
                'type' => $type,
                'text' => $text,
            ];
        }

        return $texts;
    }

    /**
     * @param Row $row
     * @param array<string, mixed> $definition
     *
     * @return list<Entry>
     */
    private function fieldEntries(array $row, array $definition): array
    {
        $stored = $this->decode($row['config'] ?? null);
        $declared = $definition['config']['fields'] ?? null;
        // Unregistered block type: fall back on the declarations the editor stored.
        $declarations = is_array($declared) ? $declared : $stored;

        return $this->entries($declarations, $stored, 'fields');
    }

    /**
     * @param Row $row
     * @param array<string, mixed> $definition
     *
     * @return array<int, list<Entry>>
     */
    private function itemEntries(array $row, array $definition): array
    {
        $declared = $definition['repeater']['groups'] ?? null;

        $items = [];
        foreach ($this->decode($row['state'] ?? null) as $key => $item) {
            if (!is_array($item) || [] === $item) {
                continue;
            }
            $items[(int) $key] = $this->entries(is_array($declared) ? $declared : $item, $item, 'items.' . $key);
        }

        return $items;
    }

    /**
     * @param array<array-key, mixed> $declarations
     * @param array<array-key, mixed> $stored
     *
     * @return list<Entry>
     */
    private function entries(array $declarations, array $stored, string $prefix): array
    {
        $entries = [];
        foreach ($declarations as $name => $declaration) {
            if (!is_array($declaration)) {
                continue;
            }
            if (!$this->values->isContent(FieldValueReader::normaliseType($declaration['type'] ?? null))) {
                continue;
            }
            $entry = $stored[$name] ?? null;
            $entries[] = [
                'path' => $prefix . '.' . $name,
                'name' => (string) $name,
                'declaration' => $declaration,
                'stored' => is_array($entry) ? ($entry['value'] ?? null) : null,
            ];
        }

        return $entries;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decode(?string $json): array
    {
        if (null === $json || '' === $json) {
            return [];
        }
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Value at a field path ("fields.title", "items.2.text") of a presented block, null when absent.
     *
     * @param array<string, mixed> $block a block as returned by present()
     */
    public function valueAt(array $block, string $path): mixed
    {
        $parts = explode('.', $path);
        if (2 === count($parts) && 'fields' === $parts[0]) {
            return $block['fields'][$parts[1]] ?? null;
        }
        if (3 === count($parts) && 'items' === $parts[0]) {
            return array_column($block['items'] ?? [], 'fields', 'key')[(int) $parts[1]][$parts[2]] ?? null;
        }

        return null;
    }
}
