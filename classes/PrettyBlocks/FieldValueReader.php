<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

/**
 * Turns the value PrettyBlocks stores for a field into a plain one.
 */
final class FieldValueReader
{
    private const TEXT_TYPES = ['text', 'textarea', 'editor', 'title'];

    /**
     * PrettyBlocks accepts both spellings in PHP (radio_group, radioGroup).
     */
    public static function normaliseType(mixed $type): string
    {
        return is_string($type) ? strtolower(str_replace('_', '', $type)) : '';
    }

    public function isContent(string $type): bool
    {
        return 'heading' !== $type;
    }

    public function isText(string $type): bool
    {
        return in_array($type, self::TEXT_TYPES, true);
    }

    /**
     * @param array<string, mixed> $declaration
     */
    public function read(array $declaration, mixed $stored): mixed
    {
        $type = self::normaliseType($declaration['type'] ?? null);
        $value = $stored ?? ($declaration['default'] ?? null);

        return match ($type) {
            'text', 'textarea', 'editor', 'color', 'datepicker', 'select', 'radiogroup' => $this->toString($value),
            'checkbox' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'slider' => is_numeric($value) ? (int) $value : 0,
            'multiselect' => is_array($value) ? array_values(array_map('strval', array_filter($value, 'is_scalar'))) : [],
            'fileupload' => is_array($value) ? $this->toString($value['url'] ?? '') : '',
            'selector' => $this->readSelector($value),
            'title' => $this->readTitle($value),
            default => $value,
        };
    }

    /**
     * The translatable string of a text field, '' when there is nothing to translate.
     *
     * @param array<string, mixed> $declaration
     */
    public function readText(array $declaration, mixed $stored): string
    {
        $value = $this->read($declaration, $stored);
        if (is_array($value)) {
            $value = $value['text'] ?? '';
        }
        $text = trim($this->toString($value));

        return $this->looksLikeReference($text) ? '' : $text;
    }

    private function toString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @return array{id: int, label: string}|null
     */
    private function readSelector(mixed $value): ?array
    {
        $show = is_array($value) ? ($value['show'] ?? null) : null;
        if (!is_array($show) || !isset($show['id']) || (int) $show['id'] <= 0) {
            return null;
        }

        return [
            'id' => (int) $show['id'],
            'label' => $this->toString($show['formatted'] ?? $show['name'] ?? ''),
        ];
    }

    /**
     * @return array{text: string, tag: string}
     */
    private function readTitle(mixed $value): array
    {
        if (!is_array($value)) {
            return ['text' => $this->toString($value), 'tag' => 'p'];
        }

        return [
            'text' => $this->toString($value['value'] ?? ''),
            'tag' => $this->toString($value['tag'] ?? 'p'),
        ];
    }

    /**
     * Text fields also carry URLs, anchors and numbers: nothing to translate there.
     */
    private function looksLikeReference(string $text): bool
    {
        return '' === $text
            || is_numeric($text)
            || 1 === preg_match('~^(https?:)?//\S+$|^[/#]\S*$|^(mailto|tel):\S+$~i', $text);
    }
}
