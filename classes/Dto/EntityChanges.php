<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Dto;

/**
 * Normalised changes for an ObjectModel coming from a tool call.
 */
final class EntityChanges
{
    /**
     * @param array<string, scalar|null> $scalarFields ObjectModel property => value
     * @param array<string, array<int, string>> $langFields ObjectModel property => [id_lang => value]
     * @param array<string, mixed> $extra values that are not plain properties (group ids, ISO codes...)
     */
    public function __construct(
        public readonly array $scalarFields,
        public readonly array $langFields = [],
        public readonly array $extra = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return [] === $this->scalarFields && [] === $this->langFields && [] === $this->extra;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->scalarFields) || array_key_exists($key, $this->langFields) || array_key_exists($key, $this->extra);
    }

    /**
     * Applies scalar and multilingual values to the object (language values are merged).
     */
    public function applyTo(\ObjectModel $object): void
    {
        foreach ($this->scalarFields as $property => $value) {
            $object->{$property} = $value;
        }
        foreach ($this->langFields as $property => $values) {
            $current = is_array($object->{$property} ?? null) ? $object->{$property} : [];
            foreach ($values as $idLang => $value) {
                $current[$idLang] = $value;
            }
            $object->{$property} = $current;
        }
    }
}
