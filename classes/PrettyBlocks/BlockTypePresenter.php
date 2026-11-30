<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

/**
 * Describes a block type (the array returned by the ActionRegisterBlock hook).
 */
final class BlockTypePresenter
{
    /**
     * @param array<string, mixed> $definition
     *
     * @return array<string, mixed>
     */
    public function summary(array $definition): array
    {
        return [
            'type' => (string) ($definition['code'] ?? ''),
            'name' => $this->string($definition['name'] ?? ''),
            'description' => $this->string($definition['description'] ?? ''),
            'tab' => $this->string($definition['tab'] ?? 'general'),
            'has_items' => is_array($definition['repeater']['groups'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $definition
     *
     * @return array<string, mixed>
     */
    public function detail(array $definition): array
    {
        $templates = $definition['templates'] ?? [];
        $repeater = $definition['repeater'] ?? [];

        return $this->summary($definition) + [
            'templates' => is_array($templates) ? array_map('strval', array_keys($templates)) : [],
            'fields' => $this->fields($definition['config']['fields'] ?? []),
            'items_name' => $this->string(is_array($repeater) ? ($repeater['name'] ?? '') : ''),
            'item_fields' => $this->fields(is_array($repeater) ? ($repeater['groups'] ?? []) : []),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function fields(mixed $declarations): array
    {
        $fields = [];
        foreach (is_array($declarations) ? $declarations : [] as $name => $declaration) {
            if (!is_array($declaration)) {
                continue;
            }
            $type = FieldValueReader::normaliseType($declaration['type'] ?? null);
            if ('heading' === $type || '' === $type) {
                continue;
            }
            $field = ['type' => $type, 'label' => $this->string($declaration['label'] ?? '')];
            if (is_array($declaration['choices'] ?? null)) {
                $field['choices'] = $declaration['choices'];
            }
            if (is_string($declaration['collection'] ?? null)) {
                $field['links_to'] = $declaration['collection'];
            }
            if (is_string($declaration['legend'] ?? null) && '' !== $declaration['legend']) {
                $field['help'] = $declaration['legend'];
            }
            $fields[(string) $name] = $field;
        }

        return $fields;
    }

    private function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
