<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * Writes values into the config / state JSON of a block, leaving everything else as stored.
 *
 * Config entries may stay in short form ({"value": ...}): the declaration comes from the
 * block type. Repeater entries are always written in full form: the front reads the
 * stored entry alone, and an entry without its "type" renders nothing.
 */
final class BlockPatcher
{
    private const TEXT_TYPES = ['text', 'textarea', 'editor', 'title'];

    private readonly FieldValueWriter $writer;

    public function __construct(private readonly TextSanitizer $sanitizer = new TextSanitizer(), ?FieldValueWriter $writer = null)
    {
        $this->writer = $writer ?? new FieldValueWriter($sanitizer);
    }

    /**
     * Any writable field, by path: "fields.<name>" or "items.<key>.<name>".
     *
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $values plain value by path
     *
     * @return array{config: string, state: string}
     *
     * @throws InvalidArgumentsException on the first value that cannot be written, prefixed with its path
     */
    public function patchValues(?string $config, ?string $state, array $definition, array $values): array
    {
        $this->assertKnownType($definition);
        $configData = $this->decode($config);
        $stateData = $this->decode($state);

        foreach ($values as $path => $value) {
            $parts = explode('.', (string) $path);
            if (2 === count($parts) && 'fields' === $parts[0]) {
                $declaration = $this->anyDeclaration($definition['config']['fields'] ?? null, $parts[1], (string) $path);
                $entry = is_array($configData[$parts[1]] ?? null) ? $configData[$parts[1]] : [];
                $configData[$parts[1]] = $this->withValue($entry, $declaration, $value, (string) $path);
            } elseif (3 === count($parts) && 'items' === $parts[0]) {
                $item = $stateData[$parts[1]] ?? null;
                if (!is_array($item) || [] === $item) {
                    throw new InvalidArgumentsException(sprintf('"%s": this block has no item %s.', $path, $parts[1]));
                }
                $declaration = $this->anyDeclaration($definition['repeater']['groups'] ?? null, $parts[2], (string) $path);
                $entry = is_array($item[$parts[2]] ?? null) ? $item[$parts[2]] + $declaration : $declaration;
                $stateData[$parts[1]][$parts[2]] = $this->withValue($entry, $declaration, $value, (string) $path);
            } else {
                throw new InvalidArgumentsException(sprintf('"%s" is not a field path. Expected "fields.<name>" or "items.<key>.<name>".', $path));
            }
        }

        return ['config' => $this->encode($configData, '{}'), 'state' => $this->encode($stateData, '[]')];
    }

    /**
     * Content of a new block: the type defaults when it asks for them, then the given values.
     *
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $fields plain value by config field name
     * @param list<array<string, mixed>>|null $items repeater items (plain value by field name); null keeps the type default
     *
     * @return array{config: string, state: string}
     */
    public function newBlock(array $definition, array $fields, ?array $items): array
    {
        $this->assertKnownType($definition);
        $withDefaults = true === ($definition['insert_default_values'] ?? false);

        $configData = [];
        $declarations = is_array($definition['config']['fields'] ?? null) ? $definition['config']['fields'] : [];
        foreach ($withDefaults ? $declarations : [] as $name => $declaration) {
            if (is_array($declaration)) {
                $configData[$name] = $declaration + ['value' => $declaration['default'] ?? null];
            }
        }
        foreach ($fields as $name => $value) {
            $declaration = $this->anyDeclaration($declarations, (string) $name, 'fields.' . $name);
            $entry = $configData[$name] ?? $declaration;
            $configData[$name] = $this->withValue($entry, $declaration, $value, 'fields.' . $name);
        }

        $stateData = [];
        if (null !== $items) {
            foreach (array_values($items) as $index => $values) {
                $stateData[(string) ($index + 1)] = $this->newItem($definition, $values, 'items.' . ($index + 1));
            }
        } elseif ($withDefaults && $this->hasRepeater($definition)) {
            $stateData['1'] = $this->newItem($definition, [], 'items.1');
        }

        return ['config' => $this->encode($configData, '[]'), 'state' => $this->encode($stateData, '[]')];
    }

    /**
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $values plain value by field name
     * @param int|null $position 1-based position among the items, at the end when null
     *
     * @return array{state: string, key: string}
     */
    public function addItem(?string $state, array $definition, array $values, ?int $position): array
    {
        $this->assertKnownType($definition);
        if (!$this->hasRepeater($definition)) {
            throw new InvalidArgumentsException('This block type has no repeatable items.');
        }
        $stateData = $this->decode($state);
        $keys = array_map('intval', array_keys($stateData));
        $key = (string) (([] === $keys ? 0 : max($keys)) + 1);
        $stateData[$key] = $this->newItem($definition, $values, 'items.new');
        if (null === $position) {
            return ['state' => $this->encode($stateData, '[]'), 'key' => $key];
        }

        return $this->reorder($stateData, $key, $position);
    }

    /**
     * @return array{state: string}
     */
    public function removeItem(?string $state, string $key): array
    {
        $stateData = $this->decode($state);
        if (!array_key_exists($key, $stateData)) {
            throw new InvalidArgumentsException(sprintf('This block has no item %s.', $key));
        }
        unset($stateData[$key]);

        return ['state' => $this->encode($stateData, '[]')];
    }

    /**
     * Moves an item, then numbers the items 1..n in their new order: the editor lists
     * them by key, the front by stored order, and both then agree.
     *
     * @return array{state: string, key: string}
     */
    public function moveItem(?string $state, string $key, int $position): array
    {
        $stateData = $this->decode($state);
        if (!array_key_exists($key, $stateData)) {
            throw new InvalidArgumentsException(sprintf('This block has no item %s.', $key));
        }

        return $this->reorder($stateData, $key, $position);
    }

    /**
     * @param array<string, mixed> $definition
     * @param array<string, string> $texts text by path ("fields.title", "items.2.text")
     *
     * @return array{config: string, state: string}
     *
     * @throws InvalidArgumentsException on the first path that cannot be written
     */
    public function patchTexts(?string $config, ?string $state, array $definition, array $texts): array
    {
        if ([] === $definition) {
            throw new InvalidArgumentsException('The type of this block is no longer registered on the shop: it cannot be edited.');
        }

        $configData = $this->decode($config);
        $stateData = $this->decode($state);

        foreach ($texts as $path => $text) {
            $parts = explode('.', (string) $path);
            if (2 === count($parts) && 'fields' === $parts[0]) {
                $declaration = $this->declaration($definition['config']['fields'] ?? null, $parts[1], (string) $path);
                // Short form is enough in config: the declaration comes from the block type.
                $entry = is_array($configData[$parts[1]] ?? null) ? $configData[$parts[1]] : [];
                $configData[$parts[1]] = $this->withText($entry, $declaration, $text, (string) $path);
            } elseif (3 === count($parts) && 'items' === $parts[0]) {
                $item = $stateData[$parts[1]] ?? null;
                if (!is_array($item) || [] === $item) {
                    throw new InvalidArgumentsException(sprintf('"%s": this block has no item %s.', $path, $parts[1]));
                }
                $declaration = $this->declaration($definition['repeater']['groups'] ?? null, $parts[2], (string) $path);
                // Full form required in state: the front reads the stored entry alone,
                // an entry without its "type" renders nothing.
                $entry = is_array($item[$parts[2]] ?? null) ? $item[$parts[2]] + $declaration : $declaration;
                $stateData[$parts[1]][$parts[2]] = $this->withText($entry, $declaration, $text, (string) $path);
            } else {
                throw new InvalidArgumentsException(sprintf('"%s" is not a field path. Expected "fields.<name>" or "items.<key>.<name>".', $path));
            }
        }

        return ['config' => $this->encode($configData, '{}'), 'state' => $this->encode($stateData, '[]')];
    }

    /**
     * @param array<array-key, mixed> $stateData
     *
     * @return array{state: string, key: string}
     */
    private function reorder(array $stateData, string $key, int $position): array
    {
        $item = $stateData[$key];
        unset($stateData[$key]);
        $others = array_values($stateData);
        $index = max(0, min(count($others), $position - 1));
        array_splice($others, $index, 0, [$item]);

        $renumbered = [];
        foreach ($others as $i => $entry) {
            $renumbered[(string) ($i + 1)] = $entry;
        }

        return ['state' => $this->encode($renumbered, '[]'), 'key' => (string) ($index + 1)];
    }

    /**
     * Every field of the repeater, in full form, with its default then the given value.
     *
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function newItem(array $definition, array $values, string $path): array
    {
        $item = [];
        foreach ($definition['repeater']['groups'] as $name => $declaration) {
            if (is_array($declaration)) {
                $item[$name] = $declaration + ['value' => $declaration['default'] ?? null];
            }
        }
        foreach ($values as $name => $value) {
            $declaration = $this->anyDeclaration($definition['repeater']['groups'], (string) $name, $path . '.' . $name);
            $item[$name] = $this->withValue($item[$name] ?? $declaration, $declaration, $value, $path . '.' . $name);
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function hasRepeater(array $definition): bool
    {
        return is_array($definition['repeater']['groups'] ?? null) && [] !== $definition['repeater']['groups'];
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function assertKnownType(array $definition): void
    {
        if ([] === $definition) {
            throw new InvalidArgumentsException('The type of this block is no longer registered on the shop: it cannot be edited.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function anyDeclaration(mixed $declarations, string $name, string $path): array
    {
        $declaration = is_array($declarations) ? ($declarations[$name] ?? null) : null;
        if (!is_array($declaration)) {
            throw new InvalidArgumentsException(sprintf('"%s": this block type has no such field.', $path));
        }

        return $declaration;
    }

    /**
     * @param array<array-key, mixed> $entry
     * @param array<string, mixed> $declaration
     *
     * @return array<array-key, mixed>
     */
    private function withValue(array $entry, array $declaration, mixed $value, string $path): array
    {
        try {
            $entry['value'] = $this->writer->write($declaration, $value, $entry['value'] ?? null);
        } catch (InvalidArgumentsException $e) {
            throw new InvalidArgumentsException(sprintf('"%s": %s', $path, $e->getMessage()), $e->hint(), [$path => $e->getMessage()]);
        }

        return $entry;
    }

    /**
     * @return array<string, mixed>
     */
    private function declaration(mixed $declarations, string $name, string $path): array
    {
        $declaration = is_array($declarations) ? ($declarations[$name] ?? null) : null;
        if (!is_array($declaration)) {
            throw new InvalidArgumentsException(sprintf('"%s": this block type has no such field.', $path));
        }
        $type = FieldValueReader::normaliseType($declaration['type'] ?? null);
        if (!in_array($type, self::TEXT_TYPES, true)) {
            throw new InvalidArgumentsException(sprintf('"%s" is a %s field, not a text.', $path, $type));
        }

        return $declaration;
    }

    /**
     * @param array<array-key, mixed> $entry
     * @param array<string, mixed> $declaration
     *
     * @return array<array-key, mixed>
     */
    private function withText(array $entry, array $declaration, string $text, string $path): array
    {
        try {
            return $this->textEntry($entry, $declaration, $text);
        } catch (InvalidArgumentsException $e) {
            throw new InvalidArgumentsException(sprintf('"%s": %s', $path, $e->getMessage()), $e->hint(), [$path => $e->getMessage()]);
        }
    }

    /**
     * @param array<array-key, mixed> $entry
     * @param array<string, mixed> $declaration
     *
     * @return array<array-key, mixed>
     */
    private function textEntry(array $entry, array $declaration, string $text): array
    {
        $type = FieldValueReader::normaliseType($declaration['type'] ?? null);
        if ('title' !== $type) {
            $entry['value'] = $this->sanitizer->clean($type, $text);

            return $entry;
        }

        // A title keeps its tag and formatting, only the wording changes.
        $title = is_array($entry['value'] ?? null) ? $entry['value'] : ['tag' => 'p', 'classes' => []];
        $title['value'] = $this->sanitizer->clean('text', $text);
        $entry['value'] = $title;

        return $entry;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decode(?string $json): array
    {
        $decoded = null === $json || '' === $json ? null : json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function encode(array $data, string $empty): string
    {
        // Never an empty string: PrettyBlocks iterates the decoded value unguarded.
        return [] === $data ? $empty : json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
